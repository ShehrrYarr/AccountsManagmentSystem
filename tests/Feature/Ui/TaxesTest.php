<?php

namespace Tests\Feature\Ui;

use App\Enums\TransactionType;
use App\Exceptions\BusinessRuleException;
use App\Models\Cheque;
use App\Models\ChequeTax;
use App\Models\Tax;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Balances;
use App\Services\DealService;
use App\Services\MasterDataService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\StatementService;
use App\Services\TransferService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Volt\Volt;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * Govt cheques carry their bill's figures, typed in the Govt Cheques table: rate amount, GST,
 * total (rate + GST) and one column per tax (+ Tax adds one). A record only: no balances change.
 * The admin and agents (on their own cheques) type them directly. Supplier bank payments still
 * carry taxes (the company's cost); department payments carry none. Pay Tax is gone.
 */
class TaxesTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase;

    private Tax $a;

    private Tax $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedger();
        $this->fundBank('1500000');
        app(DealService::class)->saveOpening(null, ['account_id' => $this->cash->id, 'amount' => '40000', 'date' => now()->subMonth()->toDateString()]);
        $this->a = Tax::create(['name' => 'Tax A', 'is_active' => true, 'on_cheques' => true]);
        $this->b = Tax::create(['name' => 'Tax B', 'is_active' => true, 'on_cheques' => true]);
    }

    protected function tearDown(): void
    {
        foreach (Transaction::posted()->with('entries')->get() as $t) {
            foreach ($t->entries->groupBy(fn ($e) => (string) $e->company_id) as $lines) {
                $this->assertSame(0, Money::cmp($lines->sum('debit'), $lines->sum('credit')), "transaction {$t->id} unbalanced");
            }
        }
        parent::tearDown();
    }

    private function expectsBusinessRule(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail('Expected: '.$message);
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function balances(): array
    {
        return [Balances::departmentBalance($this->dept->id), (string) $this->bank->fresh()->current_balance, Transaction::count(), \App\Models\JournalLedgerEntry::count()];
    }

    public function test_bill_figures_are_saved_and_change_no_balances(): void
    {
        $c = $this->cheque(['amount' => '108000']);
        $before = $this->balances();
        $this->get('/cheques')->assertOk()->assertSeeInOrder(['Date', 'Department', 'Company', 'Cheque #', 'Rate amount', 'GST', 'Total', 'Tax A', 'Tax B', 'Cheque amount', 'Balance'])->assertSee('Al-Noor Traders')->assertSee('Rate amount')->assertSee('GST')->assertSee('Tax A')->assertSee('Tax B')->assertSee('Add a tax column');

        Volt::test('cheques.list')
            ->call('setFigure', $c->id, 'rate_amount', '100,000')
            ->call('setFigure', $c->id, 'gst', '18000')
            ->call('setTax', $c->id, $this->a->id, '5000')
            ->call('setTax', $c->id, $this->b->id, '500.5')
            ->assertHasNoErrors()
            ->assertSee('118,000.00')
            ->assertSee('5,000.00')
            ->assertSee('500.50');

        $c->refresh();
        $this->assertSame('100000.00', $c->rate_amount);
        $this->assertSame('18000.00', $c->gst);
        $this->assertSame('118000.00', $c->billTotal());
        $this->assertSame('108000.00', $c->amount, 'the cheque amount is separate');
        $this->assertSame(['5000.00', '500.50'], ChequeTax::orderBy('tax_id')->pluck('amount')->all());
        $this->assertSame($before, $this->balances(), 'a record only: nothing posted');

        // Balance = cheque amount − total + all the taxes: 108,000 − 118,000 + 5,500.50.
        $this->assertSame('-4499.50', $c->billBalance());
        Volt::test('cheques.list')->assertSeeInOrder(['118,000.00', '5,000.00', '500.50', '108,000.00', '-4,499.50']);
        // Totals: the setup cheque of 1,500,000 (nothing filled) adds its full amount.
        $this->assertSame('1495500.50', Volt::test('cheques.list')->get('billTotals')['balance'] ?? null);

        // Changing and clearing.
        Volt::test('cheques.list')
            ->call('setTax', $c->id, $this->a->id, '4500')
            ->call('setTax', $c->id, $this->b->id, '')
            ->call('setFigure', $c->id, 'gst', '');
        $this->assertSame(['4500.00'], ChequeTax::pluck('amount')->all());
        $this->assertNull($c->fresh()->gst);
        $this->assertSame('100000.00', $c->fresh()->billTotal());
        $this->assertSame('12500.00', $c->fresh()->billBalance(), '108,000 − 100,000 + 4,500');

        // With nothing filled in, the balance is the cheque amount.
        $this->assertSame('100000.00', $this->cheque()->billBalance());
    }

    public function test_bad_amounts_are_refused(): void
    {
        $c = $this->cheque();

        Volt::test('cheques.list')->call('setFigure', $c->id, 'rate_amount', 'abc')->assertHasErrors();
        Volt::test('cheques.list')->call('setFigure', $c->id, 'gst', '-5')->assertHasErrors();
        Volt::test('cheques.list')->call('setFigure', $c->id, 'amount', '1')->assertHasErrors();
        Volt::test('cheques.list')->call('setTax', $c->id, $this->a->id, '1.234')->assertHasErrors();
        $this->assertNull($c->fresh()->rate_amount);
        $this->assertSame('100000.00', $c->fresh()->amount);
        $this->assertSame(0, ChequeTax::count());

        // A tax that is turned off has no column and can't be added to a cheque.
        $this->a->update(['is_active' => false]);
        Volt::test('cheques.list')->assertDontSee('Tax A')->assertSee('Tax B')
            ->call('setTax', $c->id, $this->a->id, '10')->assertHasErrors();
    }

    public function test_plus_tax_picks_a_column_from_the_taxes_list(): void
    {
        $c = $this->cheque();
        $stamp = Tax::create(['name' => 'Stamp Duty', 'is_active' => true]);       // in the Taxes list, not a column yet
        $off = Tax::create(['name' => 'Old Levy', 'is_active' => false]);

        // "+ Tax" lists the taxes that aren't columns yet (turned-off ones are left out).
        Volt::test('cheques.list')->assertSeeInOrder(['Tax A', 'Tax B', 'Cheque amount', 'Stamp Duty'])->assertDontSee('Old Levy');
        $this->expectsBusinessRule(fn () => app(\App\Services\ChequeBillService::class)->setTax($c, $stamp, '10', $this->admin), 'not a column');

        Volt::test('cheques.list')->call('addTaxColumn', $stamp->id)->assertHasNoErrors()
            ->assertSeeInOrder(['Stamp Duty', 'Tax A', 'Tax B', 'Cheque amount'])
            ->assertSee('Every tax in the Taxes list is already a column');
        $this->assertTrue($stamp->fresh()->on_cheques);
        Volt::test('cheques.list')->call('addTaxColumn', $stamp->id)->assertHasErrors();  // already one
        Volt::test('cheques.list')->call('addTaxColumn', $off->id)->assertHasErrors();    // turned off
        $this->assertFalse($off->fresh()->on_cheques);

        // × only while no cheque has an amount in it.
        app(\App\Services\ChequeBillService::class)->setTax($c, $stamp->refresh(), '10', $this->admin);
        Volt::test('cheques.list')->call('removeTaxColumn', $stamp->id)->assertHasErrors();
        $this->assertTrue($stamp->fresh()->on_cheques);
        app(\App\Services\ChequeBillService::class)->setTax($c, $stamp, '', $this->admin);
        Volt::test('cheques.list')->call('removeTaxColumn', $stamp->id)->assertHasNoErrors()
            ->assertDontSee('Remove the Stamp Duty column');
        $this->assertFalse($stamp->fresh()->on_cheques);
        $this->assertNotNull($stamp->fresh(), 'still in the Taxes list');

        // A tax never used is deleted; one used on a cheque can only be turned off.
        Volt::test('taxes.manage')->call('delete', $this->b->id);
        $this->assertNull($this->b->fresh());
        app(\App\Services\ChequeBillService::class)->setTax($c, $this->a, '10', $this->admin);
        Volt::test('taxes.manage')->call('delete', $this->a->id);
        $this->assertFalse($this->a->fresh()->is_active);
    }

    public function test_agents_type_on_their_own_cheques_only(): void
    {
        $agent = User::factory()->create(['name' => 'Bilal Ahmed']);
        $mine = $this->cheque();
        $mine->forceFill(['created_by' => $agent->id])->saveQuietly();
        $other = $this->cheque();
        $this->actingAs($agent);

        Volt::test('cheques.list')->assertSee('Add a tax column')
            ->call('setFigure', $mine->id, 'rate_amount', '900')->assertHasNoErrors()
            ->call('setTax', $mine->id, $this->a->id, '45')->assertHasNoErrors();
        $this->assertSame('900.00', $mine->fresh()->rate_amount);
        $this->assertSame('45.00', ChequeTax::firstOrFail()->amount);

        // Agents add and remove tax columns too (shared with everyone).
        $levy = Tax::create(['name' => 'Agent Levy', 'is_active' => true]);
        Volt::test('cheques.list')->assertSee('Agent Levy')->call('addTaxColumn', $levy->id)->assertHasNoErrors();
        $this->assertTrue($levy->fresh()->on_cheques);
        Volt::test('cheques.list')->call('removeTaxColumn', $this->a->id)->assertHasErrors(); // the agent's 45 is in it
        Volt::test('cheques.list')->assertSee('Ask the admin to add a tax name')->call('removeTaxColumn', $levy->id)->assertHasNoErrors();
        Volt::test('cheques.list')->call('setFigure', $other->id, 'rate_amount', '1')->assertNotFound();
        $this->assertNull($other->fresh()->rate_amount, "not the admin's cheque");
    }

    public function test_the_row_popup_holds_every_other_detail(): void
    {
        $c = $this->cheque(['deposit_reference' => 'SLIP-77', 'bank_charges' => '250', 'notes' => 'Quarter bill']);

        Volt::test('cheques.list')
            ->assertSee('Cheque #'.$c->cheque_number)->assertSee('Al-Noor Traders')->assertSee('HBL')
            ->assertSee('SLIP-77')->assertSee('Quarter bill')->assertSee('Net into bank')->assertSee('99,750.00')
            ->assertSee('Received by')->assertSee('Delete');
    }

    public function test_pay_tax_and_department_logins_are_gone(): void
    {
        $this->assertFalse(Schema::hasTable('tax_payments'));
        $this->assertFalse(Schema::hasColumn('users', 'department_id'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('tax-payments.create'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('department.ledger'));
        $this->assertArrayNotHasKey('tax-payments', ReportService::REPORTS);
        $this->get('/tax-payments/pay')->assertNotFound();
        $this->get('/dashboard')->assertOk()->assertDontSee('Pay Tax')->assertDontSee('Tax Payments');
        $this->assertNull(\App\Enums\UserRole::tryFrom('department'));
    }

    public function test_department_payments_carry_no_taxes(): void
    {
        Volt::test('payments.create', ['asPage' => true])
            ->set('method', 'bank_transfer')->set('company_id', $this->company->id)->assertDontSee('+ New tax');

        $p = app(PaymentService::class)->savePayment(null, ['method' => 'bank_transfer', 'company_id' => $this->company->id, 'account_id' => $this->bank->id,
            'department_id' => $this->dept->id, 'amount' => '500', 'date' => now()->toDateString(), 'taxes' => [['tax_id' => $this->a->id, 'amount' => '50']]]);
        $this->assertCount(0, $p->fresh()->taxes);
        $this->assertSame(0, Transaction::posted()->where('type', TransactionType::Tax->value)->count());
    }

    public function test_a_supplier_bank_payment_with_a_tax(): void
    {
        $this->pay(['method' => 'goods', 'supplier_id' => $this->supplier->id, 'on_credit' => true, 'account_id' => null, 'amount' => '30000', 'item_description' => 'Desks']);

        Volt::test('supplier-payments.create', ['asPage' => true])
            ->set('method', 'bank_transfer')->set('company_id', $this->company->id)
            ->set('amount', '10000')->call('addTaxRow')->set('taxes.0.tax_id', $this->a->id)->set('taxes.0.amount', '150')
            ->call('addRow')->assertHasNoErrors()->call('saveAll')->assertHasNoErrors();

        $this->assertSame('20000.00', Balances::supplierOwed($this->supplier->id), 'the supplier got the full 10,000');
        $this->assertMoney('1489850.00', $this->bank);
        $this->assertSame('150.00', Balances::profit($this->company->id)['taxes'], 'a supplier payment tax is the company cost');

        // Cash supplier payments have no tax fields.
        Volt::test('supplier-payments.create', ['asPage' => true])->assertSet('method', 'cash')->assertDontSee('+ New tax');
    }
}
