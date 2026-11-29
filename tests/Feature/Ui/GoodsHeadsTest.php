<?php

namespace Tests\Feature\Ui;

use App\Exceptions\BusinessRuleException;
use App\Models\GoodsHead;
use App\Models\GoodsItem;
use App\Models\Payment;
use App\Models\Unit;
use App\Models\User;
use App\Services\Balances;
use Livewire\Volt\Volt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * Goods heads (Wheat products) with items (Atta, Maida) counted in a unit (KG), picked on goods
 * payments: optional, the item's last price fills in the price, totals per head and item.
 */
class GoodsHeadsTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase;

    private Unit $kg;

    private GoodsHead $wheat;

    private GoodsItem $atta;

    private GoodsItem $maida;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedger();
        $this->fundBank('500000');
        $this->kg = Unit::create(['name' => 'KG']);
        $this->wheat = GoodsHead::create(['name' => 'Wheat products']);
        $this->atta = GoodsItem::create(['goods_head_id' => $this->wheat->id, 'unit_id' => $this->kg->id, 'name' => 'Atta']);
        $this->maida = GoodsItem::create(['goods_head_id' => $this->wheat->id, 'unit_id' => $this->kg->id, 'name' => 'Maida']);
    }

    private function goods(array $overrides = []): Payment
    {
        return $this->pay(array_merge(['method' => 'goods', 'supplier_id' => $this->supplier->id, 'on_credit' => true, 'account_id' => null,
            'amount' => '4000', 'goods_head_id' => $this->wheat->id, 'goods_item_id' => $this->atta->id, 'quantity' => '50', 'unit_price' => '80'], $overrides));
    }

    public function test_a_goods_payment_names_the_head_and_item(): void
    {
        $p = $this->goods();
        $this->assertSame('Wheat products › Atta', $p->goodsLabel());
        $this->assertStringContainsString('Wheat products › Atta (50 KG × Rs. 80.00)', $p->describe());

        // No description needed with a head; still needed without one.
        $this->assertNull($p->item_description);

        // A missing head is taken from the item.
        $this->assertSame($this->wheat->id, $this->goods(['goods_head_id' => null, 'goods_item_id' => $this->maida->id])->goods_head_id);

        // A head alone is fine.
        $this->assertNull($this->goods(['goods_item_id' => null])->goods_item_id);

        // Cash or bank transfers carry none.
        $cash = $this->pay(['method' => 'bank_transfer', 'goods_head_id' => $this->wheat->id, 'goods_item_id' => $this->atta->id]);
        $this->assertNull($cash->goods_head_id);
        $this->assertNull($cash->goods_item_id);
    }

    public function test_wrong_or_turned_off_items_are_refused(): void
    {
        $rice = GoodsHead::create(['name' => 'Rice']);
        try {
            $this->goods(['goods_head_id' => $rice->id]);
            $this->fail('An item of another head was accepted.');
        } catch (BusinessRuleException $e) {
            $this->assertSame('Atta is not an item of Rice.', $e->getMessage());
        }

        $p = $this->goods();
        $this->atta->update(['is_active' => false]);
        $this->expectExceptionMessage('Atta is turned off.');
        try {
            // A saved payment keeps its turned-off item ...
            $this->assertSame($this->atta->id, app(\App\Services\PaymentService::class)->savePayment($p, ['amount' => '4100'])->goods_item_id);
        } finally {
            // ... a new one can't pick it.
            $this->goods();
        }
    }

    public function test_the_pay_department_page_picks_head_and_item_and_fills_the_last_price(): void
    {
        $this->goods(['unit_price' => '75', 'date' => now()->subDays(3)->toDateString()]);
        $this->goods(['unit_price' => '82']);

        Volt::test('payments.create', ['asPage' => true])
            ->set('method', 'goods')->set('company_id', $this->company->id)->set('supplier_id', $this->supplier->id)->set('on_credit', '1')
            ->assertSee('+ New head')
            ->set('goods_head_id', $this->wheat->id)->assertSee('Atta')
            ->set('quantity', '10')->set('goods_item_id', $this->atta->id)
            ->assertSet('unit_price', '82.00')->assertSet('amount', '820.00')->assertSee('Price (per KG)')
            ->call('addRow')->assertHasNoErrors()
            ->assertSet('goods_head_id', $this->wheat->id)->assertSet('goods_item_id', null)
            ->assertSee('Wheat products › Atta')->assertSee('10 KG × Rs. 82.00')
            // A different head drops the item.
            ->set('goods_item_id', $this->maida->id)->set('goods_head_id', GoodsHead::create(['name' => 'Rice'])->id)->assertSet('goods_item_id', null)
            ->set('goods_head_id', $this->wheat->id)
            ->call('saveAll')->assertHasNoErrors()->assertCount('rows', 0);

        $this->assertSame(3, Payment::where('goods_item_id', $this->atta->id)->count());

        // Without a head the description is still needed.
        Volt::test('payments.create', ['asPage' => true])
            ->set('method', 'goods')->set('company_id', $this->company->id)->set('supplier_id', $this->supplier->id)->set('on_credit', '1')
            ->set('amount', '500')->call('addRow')->assertHasErrors(['item_description']);
    }

    public function test_adding_heads_and_items_while_paying_is_for_the_admin(): void
    {
        $page = Volt::test('payments.create', ['asPage' => true])->set('method', 'goods')
            ->set('newHead', 'Pulses')->call('addHead')->assertHasNoErrors();
        $pulses = GoodsHead::where('name', 'Pulses')->firstOrFail();
        $page->assertSet('goods_head_id', $pulses->id)
            ->set('newItem', 'Daal Chana')->call('addItem')->assertHasErrors(['newItemUnit'])
            ->set('newItemUnit', $this->kg->id)->call('addItem')->assertHasNoErrors();
        $page->assertSet('goods_item_id', GoodsItem::where('name', 'Daal Chana')->value('id'));

        $this->actingAs(User::factory()->create());
        Volt::test('payments.create', ['asPage' => true])->set('newHead', 'Agent head')->call('addHead')->assertForbidden();
    }

    public function test_totals_settings_pages_and_payments_filter(): void
    {
        $this->goods();
        $this->goods(['quantity' => '20', 'amount' => '1600']);
        $this->goods(['goods_item_id' => $this->maida->id, 'quantity' => '5', 'unit_price' => '100', 'amount' => '500']);
        $this->goods(['goods_item_id' => null, 'quantity' => null, 'unit_price' => null, 'amount' => '300']);

        $this->assertSame('6400.00', Balances::goods()->get($this->wheat->id)->amount);
        $byItem = Balances::goods(null, null, null, $this->wheat->id);
        $this->assertSame('70.000', $byItem->get($this->atta->id)->quantity);
        $this->assertSame(2, $byItem->get($this->atta->id)->times);
        $this->assertSame('300.00', $byItem->get(0)->amount, 'the head without an item');

        Volt::test('goods.heads')->assertSee('Wheat products')->assertSee('Rs. 6,400.00');
        Volt::test('goods.items', ['headId' => $this->wheat->id])->assertSee('70 KG')->assertSee('Rs. 80.00 / KG')->assertSee('Head only (no item picked)');
        $this->get(route('goods-heads.index', ['tab' => 'units']))->assertOk()->assertSee('KG');
        $this->get(route('goods-heads.show', $this->wheat))->assertOk();

        Volt::test('payments.list')->set('filterHead', $this->wheat->id)->set('filterItem', $this->maida->id)
            ->assertSee('Wheat products › Maida')->assertDontSee('Wheat products › Atta');

        // Used ones are turned off rather than deleted; unused ones are deleted.
        Volt::test('goods.items', ['headId' => $this->wheat->id])->call('delete', $this->atta->id);
        $this->assertFalse($this->atta->fresh()->is_active);
        $spare = GoodsItem::create(['goods_head_id' => $this->wheat->id, 'unit_id' => $this->kg->id, 'name' => 'Suji']);
        Volt::test('goods.items', ['headId' => $this->wheat->id])->call('delete', $spare->id);
        $this->assertNull(GoodsItem::find($spare->id));
        Volt::test('goods.heads')->call('delete', 'unit', $this->kg->id)->call('delete', 'head', $this->wheat->id);
        $this->assertFalse($this->kg->fresh()->is_active);
        $this->assertFalse($this->wheat->fresh()->is_active);
    }
}
