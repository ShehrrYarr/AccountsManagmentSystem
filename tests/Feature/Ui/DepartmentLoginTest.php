<?php

namespace Tests\Feature\Ui;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Services\DirectoryService;
use App\Services\PaymentService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * Department logins: the admin gives a department one login; it sees only that department's
 * ledger (cheques − payments = remaining) across all companies, without company names, and can
 * print / download it. Everything else in AMS (website and API) is closed to it.
 */
class DepartmentLoginTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase;

    private Company $other;

    private Account $otherBank;

    private Department $otherDept;

    private User $login;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedger();
        $this->other = $this->makeCompany('Al-Majeed Enterprises');
        // Accounts are often named after their company: the department must still not see it.
        $this->otherBank = app(\App\Services\MasterDataService::class)->saveAccount(null, ['company_id' => $this->other->id, 'type' => 'bank',
            'name' => 'Al-Majeed Enterprises UBL', 'bank_name' => 'UBL', 'account_number' => '0011-2233-4455', 'is_active' => true]);
        $this->otherDept = $this->makeDepartment('Police Dept');

        // Health Dept: two cheques through two companies, a bank transfer and goods; Police Dept: one cheque.
        $this->cheque(['amount' => '100000', 'cheque_number' => '555111', 'issuing_branch' => 'Mall Road', 'notes' => 'March release (Al-Noor Traders)', 'date' => '2026-03-02', 'cheque_date' => '2026-03-01']);
        $this->cheque(['company_id' => $this->other->id, 'deposit_account_id' => $this->otherBank->id, 'amount' => '40000', 'cheque_number' => '555222', 'date' => '2026-03-05', 'cheque_date' => '2026-03-04']);
        $this->pay(['amount' => '30000', 'reference' => 'IBFT-77', 'date' => '2026-03-10']);
        app(PaymentService::class)->savePayment(null, ['company_id' => $this->company->id, 'department_id' => $this->dept->id, 'method' => 'goods',
            'supplier_id' => $this->supplier->id, 'on_credit' => true, 'amount' => '8000', 'item_description' => 'A4 paper', 'date' => '2026-03-12']);
        $this->cheque(['department_id' => $this->otherDept->id, 'amount' => '999000', 'cheque_number' => '777999', 'date' => '2026-03-03', 'cheque_date' => '2026-03-01']);

        $this->login = app(DirectoryService::class)->saveUser(null, ['name' => 'Health Office', 'email' => 'health@dept.test', 'role' => 'department',
            'department_id' => $this->dept->id, 'is_active' => true, 'password' => 'secret-pass-1'], $this->admin);
    }

    public function test_the_admin_gives_each_department_one_login(): void
    {
        $this->assertTrue($this->login->isDepartment());
        $this->assertSame($this->dept->id, $this->login->department_id);
        $this->get('/users')->assertOk()->assertSee('New Department Login')->assertSee('Health Office');

        // A second login for Health Dept is refused; Police Dept gets its own.
        Volt::test('users.manage')->call('create', 'department')->assertSet('role', 'department')
            ->set('name', 'Second')->set('email', 'second@dept.test')->set('password', 'secret-pass-2')->set('password_confirmation', 'secret-pass-2')
            ->call('save')->assertHasErrors(['department_id'])
            ->set('department_id', $this->dept->id)->call('save')->assertHasErrors(['department_id'])
            ->set('department_id', $this->otherDept->id)->call('save')->assertHasNoErrors();
        $this->assertSame($this->otherDept->id, User::where('email', 'second@dept.test')->value('department_id'));

        // Health Dept already has a login, so it isn't offered again.
        $options = collect(Volt::test('users.manage')->call('create', 'department')->get('departmentOptions'))->pluck('value');
        $this->assertNotContains($this->dept->id, $options);

        // The role can't switch between a department login and an admin / agent.
        $this->expectException(BusinessRuleException::class);
        app(DirectoryService::class)->saveUser($this->login, ['role' => 'agent'], $this->admin);
    }

    public function test_it_sees_its_own_ledger_without_company_names(): void
    {
        $this->actingAs($this->login);
        $this->get('/')->assertRedirect(route('department.dashboard'));

        // Remaining = 140,000 cheques − 38,000 payments: the same as the admin's Balance Sheet.
        $this->get('/department')->assertOk()->assertSee('Health Dept')->assertSee('Rs. 102,000.00')->assertSee('Rs. 140,000.00')->assertSee('Rs. 38,000.00')
            ->assertSee('Ledger')->assertDontSee('Al-Noor Traders')->assertDontSee('Al-Majeed Enterprises')->assertDontSee('Police Dept')->assertDontSee('Govt Cheques');
        $sheet = collect(app(ReportService::class)->build('balance-sheet', $this->admin, null, null, null)['sections'][0]['rows'])->firstWhere('name', 'Health Dept');
        $this->assertSame('102000.00', $sheet['remaining']);

        $this->get('/department/ledger')->assertOk()
            ->assertSee('555111')->assertSee('Mall Road')->assertSee('01 Mar 2026')->assertSee('March release') // cheque details and notes
            ->assertSee('HBL')->assertSee('UBL ··4455')->assertSee('IBFT-77')->assertSee('A4 paper')
            ->assertDontSee('Al-Noor Traders')->assertDontSee('Al-Majeed Enterprises')->assertDontSee('Office Mart')->assertDontSee('777999');

        Volt::test('department.ledger')->set('from', '2026-03-06')->set('to', '2026-03-31')
            ->assertSee('Rs. 140,000.00')->assertSee('IBFT-77')->assertDontSee('555222');
    }

    public function test_it_prints_and_downloads_its_ledger(): void
    {
        $this->actingAs($this->login);
        $this->get('/department/ledger/print?from=2026-03-01')->assertOk()->assertSee('Department Ledger')->assertSee('555111')->assertDontSee('Al-Noor Traders');

        $csv = $this->get('/department/ledger/csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('555111', $csv);
        $this->assertStringContainsString('102000.00', $csv);
        $this->assertStringNotContainsString('Al-Noor', $csv);
        $this->assertStringNotContainsString('777999', $csv);

        $this->get('/department/ledger/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_everything_else_is_closed_to_it(): void
    {
        $cheque = \App\Models\Cheque::first();
        $this->actingAs($this->login);
        foreach (['/cheques', '/cheques/deposit', '/payments', '/payments/pay', '/my-accounts', '/my-ledger', '/dashboard', '/reports/cheques',
            '/reports/department-payments', '/reports/cheques/csv', "/statements/balance-sheet/{$this->dept->id}/print", "/files/cheque/{$cheque->id}",
            "/departments/{$this->dept->id}", '/users'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->get('/profile')->assertOk()->assertSee('Health Dept');

        // The admin and agents have no department area.
        $this->actingAs($this->admin)->get('/department')->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/department/ledger')->assertForbidden();

        // Deactivated: signed out.
        $this->login->update(['is_active' => false]);
        $this->actingAs($this->login->fresh())->get('/department')->assertRedirect(route('login'));
    }

    public function test_the_app_api(): void
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['email' => 'health@dept.test', 'password' => 'secret-pass-1', 'device_name' => 'Office phone'])
            ->assertCreated()->assertJsonPath('user.role', 'department')->assertJsonPath('user.department.name', 'Health Dept')->json('token');

        $this->withToken($token)->getJson('/api/v1/department')->assertOk()
            ->assertJsonPath('data.remaining', '102000.00')->assertJsonPath('data.cheques', '140000.00')->assertJsonPath('data.counts.cheques', 2);
        $ledger = $this->withToken($token)->getJson('/api/v1/department/ledger?from=2026-03-01')->assertOk()->json('data');
        $this->assertCount(4, $ledger['rows']);
        $this->assertSame(['555111', 'Mall Road', 'HBL', 'March release'], [$ledger['rows'][0]['cheque_number'], $ledger['rows'][0]['issuing_branch'], $ledger['rows'][0]['account'], $ledger['rows'][0]['notes']]);
        $this->assertSame('UBL ··4455', $ledger['rows'][1]['account']);
        $this->assertStringNotContainsString('Al-Noor', json_encode($ledger));
        $this->withToken($token)->get('/api/v1/department/ledger/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');

        foreach (['cheques', 'payments', 'lookups', 'dashboard', 'transfers', 'statements/balance-sheet/'.$this->dept->id] as $path) {
            $this->withToken($token)->getJson('/api/v1/'.$path)->assertForbidden();
        }
        $this->withToken($token)->postJson('/api/v1/cheques', [])->assertForbidden();

        // The admin can't use the department endpoints, and creates department logins through the API too.
        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/department')->assertForbidden();
        $this->postJson('/api/v1/users', ['name' => 'Police', 'email' => 'police@dept.test', 'role' => 'department', 'department_id' => $this->otherDept->id,
            'password' => 'secret-pass-3', 'password_confirmation' => 'secret-pass-3'])->assertCreated()->assertJsonPath('data.department.name', 'Police Dept');
        $this->postJson('/api/v1/users', ['name' => 'Police 2', 'email' => 'police2@dept.test', 'role' => 'department', 'department_id' => $this->otherDept->id,
            'password' => 'secret-pass-3', 'password_confirmation' => 'secret-pass-3'])->assertUnprocessable()->assertJsonValidationErrors('department_id');
    }
}
