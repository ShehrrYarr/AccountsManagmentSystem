<?php

namespace Tests\Feature\Ui;

use App\Enums\TransactionType;
use App\Exceptions\BusinessRuleException;
use App\Models\Tax;
use App\Models\TaxPayment;
use App\Models\TaxPaymentChangeRequest;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Balances;
use App\Services\DealService;
use App\Services\DepartmentPortal;
use App\Services\MasterDataService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\StatementService;
use App\Services\TaxPaymentApprovalService;
use App\Services\TaxPaymentService;
use App\Services\TransferService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Volt\Volt;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * Govt taxes paid for a department on the Pay Tax page: date, company, bank and department, then
 * per entry the tax, amount, invoice number (unique) and optionally one of the department's
 * cheques. Each leaves the bank and is charged to the department. Agents pay from their own
 * banks; their edits and deletes wait for the admin. Supplier bank payments still carry taxes
 * (the company's cost); department payments carry none.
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
        $this->a = Tax::create(['name' => 'Tax A']);
        $this->b = Tax::create(['name' => 'Tax B']);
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

    private function taxPayment(array $data = [], ?User $by = null): TaxPayment
    {
        return app(TaxPaymentService::class)->save(null, array_merge([
            'date' => now()->toDateString(), 'company_id' => $this->company->id, 'account_id' => $this->bank->id,
            'department_id' => $this->dept->id, 'tax_id' => $this->a->id, 'amount' => '100', 'invoice_number' => 'INV-1',
        ], $data), $by ?? $this->admin);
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

    public function test_pay_tax_page_saves_a_table_of_taxes(): void
    {
        $cheque = $this->cheque(['amount' => '1000', 'cheque_number' => '555001']);
        $bankBefore = (string) $this->bank->fresh()->current_balance;
        $deptBefore = Balances::departmentBalance($this->dept->id, $this->company->id);

        $this->get(route('tax-payments.create'))->assertOk()->assertSee('Pay Tax');

        Volt::test('tax-payments.create', ['asPage' => true])
            ->set('company_id', $this->company->id)->assertSet('account_id', $this->bank->id)
            ->set('department_id', $this->dept->id)
            ->set('tax_id', $this->a->id)->set('amount', '100')->set('invoice_number', 'FBR-001')->set('cheque_id', $cheque->id)
            ->call('addRow')->assertHasNoErrors()->assertSet('amount', '')->assertSet('department_id', $this->dept->id)
            ->set('tax_id', $this->b->id)->set('amount', '50')->set('invoice_number', 'PRA-77')->set('notes', 'Quarter 2')
            ->call('addRow')->assertHasNoErrors()
            ->assertSee('Rs. 150.00')
            ->call('saveAll')->assertHasNoErrors()->assertSet('rows', [])->assertDispatched('transaction-updated');

        // 150 left the bank and was charged to the department.
        $this->assertSame(Money::sub($bankBefore, '150'), (string) $this->bank->fresh()->current_balance);
        $this->assertSame(Money::add($deptBefore, '150'), Balances::departmentBalance($this->dept->id, $this->company->id));
        $this->assertSame(2, Transaction::posted()->where('type', TransactionType::Tax->value)->count());

        // Counted on the Taxes page, but not as a company cost (the department owes it).
        $this->assertSame('100.00', Balances::taxes()->get($this->a->id)->paid);
        $this->assertSame('0.00', Balances::profit($this->company->id)['taxes']);
        Volt::test('taxes.payments', ['taxId' => $this->a->id])->assertSee('invoice #FBR-001')->assertSee('Rs. 100.00');

        // Bank statement: each tax out.
        $rows = collect(app(StatementService::class)->build('account', $this->bank->id)['rows']);
        $this->assertSame(['100.00', '50.00'], $rows->slice(-2)->pluck('credit')->values()->all());
        $this->assertStringStartsWith('Tax A on: invoice #FBR-001', $rows->slice(-2)->first()['description']);

        // Department ledger: the two taxes are debits.
        $dept = collect(app(StatementService::class)->build('balance-sheet', $this->dept->id)['rows'])->slice(-2)->values();
        $this->assertSame(['100.00', '50.00'], $dept->pluck('debit')->all());

        // The department's own login sees "Tax paid" with the invoice, no company names.
        $portal = app(DepartmentPortal::class)->ledger($this->dept);
        $taxRows = collect($portal['rows'])->where('kind', 'tax')->values();
        $this->assertCount(2, $taxRows);
        $this->assertSame('Tax paid', $taxRows[0]['type']);
        $this->assertSame('Tax A — invoice #FBR-001 (govt cheque #555001)', $taxRows[0]['particulars']);
        $this->assertSame('150.00', $portal['totals']['taxes']);
        $this->assertStringNotContainsString($this->company->name, json_encode($taxRows));

        // Balance sheet report: the taxes column.
        $sheet = app(ReportService::class)->build('balance-sheet', $this->admin, null, null, null);
        $this->assertSame('150.00', collect($sheet['sections'][0]['rows'])->firstWhere('name', $this->dept->name)['taxes']);
    }

    public function test_invoice_numbers_cannot_repeat(): void
    {
        $this->taxPayment(['invoice_number' => 'INV-9']);

        // Already saved.
        Volt::test('tax-payments.create', ['asPage' => true])
            ->set('company_id', $this->company->id)->set('department_id', $this->dept->id)
            ->set('tax_id', $this->a->id)->set('amount', '10')->set('invoice_number', 'INV-9')
            ->call('addRow')->assertHasErrors('invoice_number')->assertSet('rows', [])
            // Twice in the table.
            ->set('invoice_number', 'INV-10')->call('addRow')->assertHasNoErrors()
            ->set('tax_id', $this->b->id)->set('amount', '20')->set('invoice_number', 'inv-10')
            ->call('addRow')->assertHasErrors('invoice_number');

        // Required.
        Volt::test('tax-payments.create', ['asPage' => true])
            ->set('company_id', $this->company->id)->set('department_id', $this->dept->id)
            ->set('tax_id', $this->a->id)->set('amount', '10')->call('addRow')->assertHasErrors(['invoice_number' => 'required']);

        // A deleted entry frees its invoice number.
        app(TaxPaymentService::class)->delete(TaxPayment::where('invoice_number', 'INV-9')->firstOrFail());
        $this->taxPayment(['invoice_number' => 'INV-9']);
        $this->assertSame(1, TaxPayment::where('invoice_number', 'INV-9')->count());
    }

    public function test_tax_payments_are_checked(): void
    {
        $other = $this->makeDepartment();
        $otherCheque = $this->cheque(['department_id' => $other->id]);
        $otherCompany = $this->makeCompany('Other Co');

        $this->expectsBusinessRule(fn () => $this->taxPayment(['cheque_id' => $otherCheque->id]), 'cheque of this department');
        $this->expectsBusinessRule(fn () => $this->taxPayment(['amount' => '0']), 'greater than zero');
        $this->expectsBusinessRule(fn () => $this->taxPayment(['tax_id' => null]), 'Choose the tax');
        $this->expectsBusinessRule(fn () => $this->taxPayment(['date' => now()->addDay()->toDateString()]), 'future');
        $this->expectsBusinessRule(fn () => $this->taxPayment(['company_id' => $otherCompany->id]), '');
        $this->b->update(['is_active' => false]);
        $this->expectsBusinessRule(fn () => $this->taxPayment(['tax_id' => $this->b->id]), 'turned off');

        $this->assertSame(0, TaxPayment::count());
    }

    public function test_admin_edits_and_deletes_from_the_report(): void
    {
        $p = $this->taxPayment(['amount' => '300', 'invoice_number' => 'R-1']);
        $bankAfter = (string) $this->bank->fresh()->current_balance;

        $report = app(ReportService::class)->build('tax-payments', $this->admin, null, null, null);
        $all = collect($report['sections'])->firstWhere('title', 'All tax payments');
        $this->assertSame(['id' => $p->id, 'pending' => null], $all['rows'][0]['_actions']);
        $this->assertSame('300.00', $report['stats'][0]['value']);

        $this->get(route('reports.tax-payments'))->assertOk()->assertSee('R-1')->assertSee('tax-payment-edit');
        $this->get(route('reports.export', ['tax-payments', 'csv']))->assertOk();
        $this->get(route('reports.export', ['tax-payments', 'print']))->assertOk()->assertSee('R-1')->assertDontSee('tax-payment-edit');

        Volt::test('tax-payments.create')->dispatch('tax-payment-edit', id: $p->id)
            ->assertSet('amount', '300.00')->set('amount', '250')->call('save')->assertHasNoErrors();
        $this->assertSame('250.00', $p->fresh()->amount);
        $this->assertSame(Money::add($bankAfter, '50'), (string) $this->bank->fresh()->current_balance);

        Volt::test('tax-payments.create')->dispatch('tax-payment-delete', id: $p->id);
        $this->assertSoftDeleted($p);
        $this->assertSame(0, Transaction::posted()->where('type', TransactionType::Tax->value)->count());

        // The used tax is turned off, not deleted; an unused one is deleted.
        Volt::test('taxes.manage')->call('delete', $this->a->id);
        $this->assertFalse($this->a->fresh()->is_active);
        Volt::test('taxes.manage')->call('delete', $this->b->id);
        $this->assertNull($this->b->fresh());
    }

    public function test_an_agent_pays_from_their_own_bank_and_changes_wait_for_the_admin(): void
    {
        $agent = User::factory()->create(['name' => 'Bilal Ahmed']);
        $agentBank = app(MasterDataService::class)->saveAccount(null, ['agent_id' => $agent->id, 'type' => 'bank', 'name' => 'Meezan Savings', 'bank_name' => 'Meezan Bank'], $this->admin);
        app(TransferService::class)->save(null, ['from_account_id' => $this->bank->id, 'to_account_id' => $agentBank->id, 'from_company_id' => $this->company->id, 'amount' => '5000', 'date' => now()->toDateString()]);
        $this->assertSame('5000.00', Balances::agentOwed($agent->id, $this->company->id));
        $this->actingAs($agent);

        Volt::test('tax-payments.create', ['asPage' => true])
            ->assertSet('company_id', $this->company->id)->assertSet('account_id', $agentBank->id)
            ->assertSee('You hold Rs. 5,000.00')
            ->set('department_id', $this->dept->id)->set('tax_id', $this->a->id)->set('amount', '400')->set('invoice_number', 'AG-1')
            ->call('addRow')->assertHasNoErrors()->call('saveAll')->assertHasNoErrors();

        $p = TaxPayment::firstOrFail();
        $this->assertSame($agent->id, $p->created_by);
        $this->assertSame('4600.00', Balances::agentOwed($agent->id, $this->company->id), 'the tax reduces what the agent owes the company');
        $this->assertSame('400.00', Balances::taxes()->get($this->a->id)->paid);

        // Not the company's bank, and only the admin adds tax names.
        $this->expectsBusinessRule(fn () => app(TaxPaymentService::class)->check(['date' => now()->toDateString(), 'company_id' => $this->company->id, 'account_id' => $this->bank->id,
            'department_id' => $this->dept->id, 'tax_id' => $this->a->id, 'amount' => '1', 'invoice_number' => 'X'], null, $agent), 'your bank');
        Volt::test('tax-payments.create', ['asPage' => true])->set('newTax', 'Agent tax')->call('addTax')->assertForbidden();

        // The agent's report shows only their entries; an edit becomes a request.
        $this->get(route('reports.tax-payments'))->assertOk()->assertSee('AG-1');
        Volt::test('tax-payments.create')->dispatch('tax-payment-edit', id: $p->id)
            ->set('amount', '450')->set('changeReason', 'Typo')->call('save')->assertHasNoErrors()->assertDispatched('approval-updated');
        $this->assertSame('400.00', $p->fresh()->amount, 'unchanged until the admin approves');
        $request = TaxPaymentChangeRequest::pending()->firstOrFail();
        $this->assertSame(['amount' => '450.00'], $request->changes);

        // A second request waits for the first.
        Volt::test('tax-payments.create')->dispatch('tax-payment-delete', id: $p->id);
        $this->assertSame(1, TaxPaymentChangeRequest::pending()->count());

        // The admin approves it on the Approvals page.
        $this->actingAs($this->admin);
        $this->assertSame(1, Volt::test('approvals.bell')->get('count'));
        Volt::test('approvals.manage')->assertSee('Tax payment changes waiting for you')->assertSee('Typo')
            ->call('approveTax', $request->id)->assertHasNoErrors();
        $this->assertSame('450.00', $p->fresh()->amount);
        $this->assertSame('4550.00', Balances::agentOwed($agent->id, $this->company->id));
        $this->assertSame(0, Volt::test('approvals.bell')->get('count'));

        // Then the agent asks to delete it; the admin rejects.
        $this->actingAs($agent);
        Volt::test('tax-payments.create')->dispatch('tax-payment-delete', id: $p->id);
        $delete = TaxPaymentChangeRequest::pending()->firstOrFail();
        $this->assertTrue($delete->isDelete());
        $this->actingAs($this->admin);
        Volt::test('approvals.manage')->call('startReject', $delete->id, 'tax')->set('rejectNote', 'Keep it')->call('reject')->assertHasNoErrors();
        $this->assertNotSoftDeleted($p);
        $this->assertSame(TaxPaymentChangeRequest::REJECTED, $delete->fresh()->status);

        // Someone else's entry is out of reach.
        $other = User::factory()->create();
        $this->actingAs($other);
        $this->expectsBusinessRule(fn () => app(TaxPaymentApprovalService::class)->requestDelete($p, $other), 'you made');
        $this->assertSame([], collect(app(ReportService::class)->build('tax-payments', $other)['sections'])->firstWhere('title', 'All tax payments')['rows']);
    }

    public function test_the_cheque_tax_popup_and_percentages_are_gone(): void
    {
        $this->assertFalse(Schema::hasColumn('taxes', 'rate'));
        $this->assertFalse(Schema::hasColumn('payment_taxes', 'rate'));
        $this->cheque();
        Volt::test('cheques.list')->assertDontSee('cheque-taxes');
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
