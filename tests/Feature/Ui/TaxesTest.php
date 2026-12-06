<?php

namespace Tests\Feature\Ui;

use App\Enums\TransactionType;
use App\Exceptions\BusinessRuleException;
use App\Models\Cheque;
use App\Models\Tax;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Balances;
use App\Services\ChequeService;
use App\Services\DealService;
use App\Services\DepartmentPortal;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\StatementService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * Taxes paid to the govt on govt cheques: added after the deposit (the Tax button on the cheque
 * list), each a % of the cheque. They are taken from the cheque: out of its bank and charged to
 * the department, on the deposit date. Supplier bank payments still carry taxes (in rupees, the
 * company's cost); department payments carry none.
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
        $this->a = Tax::create(['name' => 'Tax A', 'rate' => '10']);
        $this->b = Tax::create(['name' => 'Tax B', 'rate' => '5']);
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

    public function test_taxes_taken_from_a_cheque_in_the_popup(): void
    {
        $cheque = $this->cheque(['amount' => '1000', 'cheque_number' => '555001']);
        $bankBefore = (string) $this->bank->fresh()->current_balance;
        $deptBefore = Balances::departmentBalance($this->dept->id, $this->company->id);

        Volt::test('cheques.list')->assertSee('Taxes');

        // Picking a tax fills its default % and the amount; the summary shows what was received.
        Volt::test('cheques.taxes')->dispatch('cheque-taxes', id: $cheque->id)
            ->assertSee('Taxes on cheque #555001')
            ->set('taxes.0.tax_id', $this->a->id)->assertSet('taxes.0.rate', '10')->assertSet('taxes.0.amount', '100.00')
            ->call('addRow')->set('taxes.1.tax_id', $this->b->id)->assertSet('taxes.1.amount', '50.00')
            ->assertSee('Rs. 850.00')
            ->call('save')->assertHasNoErrors()->assertDispatched('transaction-updated');

        // 150 left the bank; the department was credited 1,000 then charged 150 (net 850).
        $this->assertSame(Money::sub($bankBefore, '150'), (string) $this->bank->fresh()->current_balance);
        $this->assertSame(Money::add($deptBefore, '150'), Balances::departmentBalance($this->dept->id, $this->company->id));
        $this->assertSame('150.00', $cheque->fresh()->taxTotal());
        $this->assertSame('850.00', $cheque->fresh()->netReceived());

        // Counted on the Taxes page, but not as a company cost (it is in the department's balance).
        $this->assertSame('100.00', Balances::taxes()->get($this->a->id)->paid);
        $this->assertSame('0.00', Balances::profit($this->company->id)['taxes']);

        // Bank statement: the cheque in, then each tax out, on the deposit date.
        $rows = collect(app(StatementService::class)->build('account', $this->bank->id)['rows']);
        $this->assertSame([null, '100.00', '50.00'], $rows->slice(-3)->pluck('credit')->values()->all());
        $this->assertSame('1000.00', $rows->slice(-3)->first()['debit']);
        $this->assertStringStartsWith('Tax A 10% on: Govt cheque #555001', $rows->slice(-2)->first()['description']);
        $this->assertSame(2, Transaction::posted()->where('type', TransactionType::Tax->value)->whereDate('date', $cheque->date)->count());

        // Department ledger: the cheque (credit 1,000) and the two taxes (debits).
        $dept = collect(app(StatementService::class)->build('balance-sheet', $this->dept->id)['rows'])->slice(-3)->values();
        $this->assertSame(['1000.00', null, null], $dept->pluck('credit')->all());
        $this->assertSame([null, '100.00', '50.00'], $dept->pluck('debit')->all());

        // The department's own login names them "Tax on cheque", without bank or company names.
        $portal = app(DepartmentPortal::class)->ledger($this->dept);
        $taxRows = collect($portal['rows'])->where('kind', 'tax')->values();
        $this->assertCount(2, $taxRows);
        $this->assertSame('Tax A 10% on govt cheque #555001', $taxRows[0]['particulars']);
        $this->assertSame('150.00', $portal['totals']['taxes']);

        // Reopening the popup shows the saved taxes; emptying it gives the bank the 150 back.
        Volt::test('cheques.taxes')->dispatch('cheque-taxes', id: $cheque->id)
            ->assertSet('taxes', [
                ['tax_id' => $this->a->id, 'rate' => '10', 'amount' => '100.00'],
                ['tax_id' => $this->b->id, 'rate' => '5', 'amount' => '50.00'],
            ])
            ->call('removeRow', 1)->call('removeRow', 0)->call('save')->assertHasNoErrors();
        $this->assertSame($bankBefore, (string) $this->bank->fresh()->current_balance);
        $this->assertSame(0, Transaction::posted()->where('type', TransactionType::Tax->value)->count());
    }

    public function test_the_percent_and_the_amount_follow_each_other(): void
    {
        $cheque = $this->cheque(['amount' => '2000']);

        Volt::test('cheques.taxes')->dispatch('cheque-taxes', id: $cheque->id)
            ->set('taxes.0.tax_id', $this->a->id)->assertSet('taxes.0.amount', '200.00')
            ->set('taxes.0.rate', '4.5')->assertSet('taxes.0.amount', '90.00')
            ->set('taxes.0.amount', '30')->assertSet('taxes.0.rate', '1.5')
            ->call('save')->assertHasNoErrors();

        $this->assertSame('30.00', $cheque->fresh()->taxTotal());
        $this->assertSame('1.50', $cheque->fresh()->taxes->first()->rate);
    }

    public function test_editing_the_cheque_amount_works_the_taxes_out_again(): void
    {
        $cheque = $this->cheque(['amount' => '1000']);
        app(ChequeService::class)->saveTaxes($cheque, [['tax_id' => $this->a->id, 'rate' => '10']]);
        $this->assertSame('100.00', $cheque->fresh()->taxTotal());

        app(ChequeService::class)->save($cheque->fresh(), ['amount' => '3000']);
        $this->assertSame('300.00', $cheque->fresh()->taxTotal());
        $this->assertSame('300.00', Balances::taxes()->get($this->a->id)->paid);

        // Deleting the cheque takes its taxes off the books too; the used tax is turned off, not deleted.
        app(ChequeService::class)->delete($cheque->fresh());
        $this->assertSame(0, Transaction::posted()->where('type', TransactionType::Tax->value)->count());
        Volt::test('taxes.manage')->call('delete', $this->a->id);
        $this->assertFalse($this->a->fresh()->is_active);
    }

    public function test_cheque_taxes_are_checked(): void
    {
        $cheque = $this->cheque(['amount' => '1000', 'bank_charges' => '100']);
        $service = app(ChequeService::class);

        $fails = function (array $lines, string $message) use ($service, $cheque) {
            try {
                $service->saveTaxes($cheque, $lines);
                $this->fail('Expected: '.$message);
            } catch (BusinessRuleException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        };

        $fails([['tax_id' => $this->a->id, 'amount' => '900']], 'must be less than what the cheque left in the bank');
        $fails([['tax_id' => $this->a->id, 'rate' => '10'], ['tax_id' => $this->a->id, 'rate' => '5']], 'listed twice');
        $fails([['tax_id' => $this->a->id, 'rate' => '0']], 'more than 0');
        $fails([['rate' => '5']], 'Choose the tax');
        $this->b->update(['is_active' => false]);
        $fails([['tax_id' => $this->b->id, 'rate' => '5']], 'turned off');

        // A cheque amount too small for its taxes can't be saved.
        $service->saveTaxes($cheque, [['tax_id' => $this->a->id, 'amount' => '500']]);
        $this->expectException(BusinessRuleException::class);
        $service->save($cheque->fresh(), ['amount' => '550']);
    }

    public function test_an_agent_adds_taxes_to_their_own_cheques_without_approval(): void
    {
        $agent = User::factory()->create();
        $mine = $this->cheque(['amount' => '1000']);
        $mine->update(['created_by' => $agent->id]);
        $other = $this->cheque(['amount' => '1000']);
        $this->actingAs($agent);

        Volt::test('cheques.taxes')->dispatch('cheque-taxes', id: $mine->id)
            ->set('taxes.0.tax_id', $this->b->id)->call('save')->assertHasNoErrors();
        $this->assertSame('50.00', $mine->fresh()->taxTotal());

        // Not someone else's cheque, and only the admin adds tax names.
        Volt::test('cheques.taxes')->dispatch('cheque-taxes', id: $other->id)->assertNotFound();
        Volt::test('cheques.taxes')->set('newTax', 'Agent tax')->call('addTax')->assertForbidden();
    }

    public function test_the_admin_adds_a_tax_with_its_default_percent_in_the_popup(): void
    {
        $cheque = $this->cheque(['amount' => '1000']);

        Volt::test('cheques.taxes')->dispatch('cheque-taxes', id: $cheque->id)
            ->set('addingTax', true)->set('newTax', 'Income tax')->set('newRate', '4.5')->call('addTax')->assertHasNoErrors()
            ->assertSet('taxes.0.rate', '4.5')->assertSet('taxes.0.amount', '45.00')
            ->call('save')->assertHasNoErrors();

        $income = Tax::where('name', 'Income tax')->firstOrFail();
        $this->assertSame('4.50', $income->rate);

        Volt::test('taxes.manage')->assertSee('Income tax')->assertSee('4.5%')->assertSee('Rs. 45.00');
        Volt::test('taxes.payments', ['taxId' => $income->id])->assertSee('Govt cheque #'.$cheque->cheque_number)->assertSee('Rs. 45.00');

        // The Taxes page edits the default %.
        Volt::test('taxes.manage')->call('edit', $income->id)->assertSet('rate', '4.5')->set('rate', '6')->call('save')->assertHasNoErrors();
        $this->assertSame('6.00', $income->fresh()->rate);
    }

    public function test_reports_show_the_cheque_taxes(): void
    {
        $cheque = $this->cheque(['amount' => '1000']);
        app(ChequeService::class)->saveTaxes($cheque, [['tax_id' => $this->a->id, 'rate' => '10']]);

        $cheques = app(ReportService::class)->build('cheques', $this->admin, null, null, null);
        $all = collect($cheques['sections'])->firstWhere('title', 'All cheques');
        $this->assertContains('taxes', array_column($all['columns'], 'key'));
        $this->assertSame('900.00', collect($all['rows'])->firstWhere('number', $cheque->cheque_number)['net']);

        $sheet = app(ReportService::class)->build('balance-sheet', $this->admin, null, null, null);
        $row = collect($sheet['sections'][0]['rows'])->firstWhere('name', $this->dept->name);
        $this->assertSame('100.00', $row['taxes']);
        $this->assertSame('0.00', $row['other']);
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
