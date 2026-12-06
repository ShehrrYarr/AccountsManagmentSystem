<?php

namespace Tests\Feature\Ui;

use App\Models\User;
use App\Services\ChequeService;
use App\Services\PaymentService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * Reports: Balance Sheet, Govt Cheques, Department Payments, Supplier Payments, Bank Statements,
 * on screen and as print / PDF / Excel; agents only see their own cheques and payments.
 */
class ReportsTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedger();
        // Before the period: a cheque of 100,000 and 30,000 paid. In the period: a cheque of 50,000 and 20,000 paid.
        $this->fundBank('100000', ['date' => '2026-01-10', 'cheque_date' => '2026-01-05']);
        $this->pay(['amount' => '30000', 'date' => '2026-01-20']);
        $this->fundBank('50000', ['date' => '2026-03-05', 'cheque_date' => '2026-03-01', 'bank_charges' => '100']);
        $this->pay(['amount' => '20000', 'date' => '2026-03-10']);
    }

    private function report(string $report, ?string $from = null, ?string $to = null, ?int $company = null): array
    {
        return app(ReportService::class)->build($report, $this->admin, $company, $from, $to);
    }

    public function test_balance_sheet_counts_remaining_as_cheques_minus_payments(): void
    {
        $row = $this->report('balance-sheet', '2026-03-01', '2026-03-31')['sections'][0]['rows'][0];
        $this->assertSame('Health Dept', $row['name']);
        $this->assertSame('70000.00', $row['opening']);
        $this->assertSame('50000.00', $row['cheques']);
        $this->assertSame('20000.00', $row['payments']);
        $this->assertSame('100000.00', $row['remaining']);
        $this->assertStringContainsString('/reports/balance-sheet/'.$this->dept->id.'?', $row['_link']);

        $all = $this->report('balance-sheet')['sections'][0]['rows'][0];
        $this->assertSame('150000.00', $all['cheques']);
        $this->assertSame('100000.00', $all['remaining']);

        // The department's own page: every entry with a running "remaining".
        $this->get($row['_link'])->assertOk()->assertSee('Department Balance Sheet')->assertSee('Remaining')->assertSee('Rs. 100,000.00');
    }

    public function test_cheques_payments_suppliers_and_banks(): void
    {
        $cheques = $this->report('cheques', '2026-03-01');
        $this->assertSame('50000.00', $cheques['stats'][0]['value']);
        $this->assertSame('49900.00', $cheques['stats'][2]['value']);
        $this->assertCount(1, $cheques['sections'][2]['rows']);

        $payments = $this->report('department-payments');
        $this->assertSame('50000.00', $payments['stats'][0]['value']);
        $this->assertSame('Health Dept', $payments['sections'][0]['rows'][0]['name']);

        app(PaymentService::class)->savePayment(null, ['company_id' => $this->company->id, 'department_id' => $this->dept->id, 'method' => 'goods',
            'supplier_id' => $this->supplier->id, 'on_credit' => true, 'amount' => '8000', 'item_description' => 'Paper', 'date' => '2026-03-12']);
        app(PaymentService::class)->saveSupplierPayment(null, ['supplier_id' => $this->supplier->id, 'company_id' => $this->company->id,
            'account_id' => $this->bank->id, 'amount' => '5000', 'date' => '2026-03-15']);
        $suppliers = $this->report('supplier-payments');
        $this->assertSame(['8000.00', '5000.00', '3000.00'], [$suppliers['sections'][0]['rows'][0]['bought'], $suppliers['sections'][0]['rows'][0]['paid'], $suppliers['sections'][0]['rows'][0]['owed']]);
        $this->assertCount(1, $suppliers['sections'][1]['rows']);

        $banks = collect($this->report('bank-statements', '2026-03-01')['sections'][0]['rows'])->firstWhere('name', 'HBL Current');
        $this->assertSame('70000.00', $banks['opening']);
        $this->assertSame('49900.00', $banks['in']);
        $this->assertSame('25000.00', $banks['out']);
        $this->assertSame('94900.00', $banks['closing']);
        $this->get($banks['_link'])->assertOk()->assertSee('Bank Statement');
    }

    public function test_pages_and_exports(): void
    {
        foreach (['balance-sheet' => 'Balance Sheet', 'cheques' => 'Govt Cheques Report', 'department-payments' => 'Department Payments Report',
            'supplier-payments' => 'Supplier Payments Report', 'bank-statements' => 'Bank Statements'] as $key => $title) {
            $this->get("/reports/$key?from=2026-01-01")->assertOk()->assertSee($title)->assertSee('Reports');
            $this->get("/reports/$key/print?from=2026-01-01")->assertOk()->assertSee($title);
            $csv = $this->get("/reports/$key/csv?company={$this->company->id}")->assertOk()->streamedContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF".'"'.$title.'"', $csv);
        }
        $this->assertStringContainsString('"Health Dept",2,50000.00', $this->get('/reports/department-payments/csv')->streamedContent());
        $this->get("/statements/balance-sheet/{$this->dept->id}/csv")->assertOk();
        // One PDF is enough here (dompdf is heavy for the test process).
        $this->get('/reports/cheques/pdf?from=2026-01-01')->assertOk()->assertHeader('content-type', 'application/pdf');

        Volt::test('reports.show', ['report' => 'balance-sheet'])->call('preset', 'year')->assertSee('Health Dept')
            ->set('company', (string) $this->company->id)->assertSee('Al-Noor Traders');
    }

    public function test_agents_see_their_own_cheques_and_payments_only(): void
    {
        $agent = User::factory()->create();
        app(ChequeService::class)->save(null, ['company_id' => $this->company->id, 'department_id' => $this->dept->id, 'cheque_number' => '777', 'issuing_branch' => '1',
            'amount' => '1234', 'cheque_date' => '2026-03-01', 'date' => '2026-03-02', 'deposit_account_id' => $this->bank->id, 'bank_charges' => 0], $agent);
        $this->actingAs($agent);

        $this->get('/reports/cheques')->assertOk()->assertSee('My Govt Cheques Report')->assertSee('Rs. 1,234.00')->assertDontSee('Rs. 150,000.00');
        $this->get('/reports/department-payments')->assertOk();
        $this->get('/reports/cheques/csv')->assertOk();
        foreach (['/reports/balance-sheet', '/reports/supplier-payments', '/reports/bank-statements', '/reports/balance-sheet/pdf', "/reports/balance-sheet/{$this->dept->id}"] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->get('/cheques')->assertSee('Govt Cheques Report')->assertDontSee('Balance Sheet');
    }
}
