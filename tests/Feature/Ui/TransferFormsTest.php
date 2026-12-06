<?php

namespace Tests\Feature\Ui;

use App\Models\Account;
use App\Models\Company;
use App\Models\Transfer;
use App\Models\User;
use App\Services\Balances;
use App\Services\MasterDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\BuildsLedgerFixtures;
use Tests\TestCase;

/**
 * Transfer Forms: a batch page for each kind of transfer (Cash & Bank, Between Companies, Advance
 * to Agent, Return from Agent). The white card stays, the blue card clears, "Save all" saves the
 * table together or not at all.
 */
class TransferFormsTest extends TestCase
{
    use BuildsLedgerFixtures, RefreshDatabase;

    private User $agent;

    private Account $agentCash;

    private Account $agentBank;

    private Company $other;

    private Account $otherBank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedger();
        $this->fundBank('100000');
        $this->other = $this->makeCompany('Al-Majeed Enterprises');
        $this->otherBank = $this->makeBank($this->other, 'UBL Current');

        $master = app(MasterDataService::class);
        $this->agent = User::factory()->create(['name' => 'Bilal Ahmed']);
        $this->agentCash = $master->ensureAgentCash($this->agent, $this->admin);
        $this->agentBank = $master->saveAccount(null, ['agent_id' => $this->agent->id, 'type' => 'bank', 'name' => 'Meezan Savings', 'bank_name' => 'Meezan Bank'], $this->admin);
    }

    public function test_pages_render_for_the_admin_only(): void
    {
        foreach (['/transfers/cash-bank' => 'Cash &amp; Bank', '/transfers/between-companies' => 'Between Companies',
            '/transfers/advance-to-agent' => 'Advance to Agent', '/transfers/return-from-agent' => 'Return from Agent'] as $url => $title) {
            $this->get($url)->assertOk()->assertSee($title, false)->assertSee('Add to table')->assertSee('Transfer Forms');
        }

        $this->actingAs($this->agent);
        $this->get('/transfers/cash-bank')->assertForbidden();
        $this->get('/cheques')->assertDontSee('Transfer Forms');
    }

    public function test_cash_and_bank_batch_keeps_the_source_and_saves_together(): void
    {
        $second = $this->makeBank($this->company, 'MCB Current');

        $page = Volt::test('transfers.batch', ['mode' => 'own'])
            ->set('from_account_id', $this->bank->id)
            ->set('to_account_id', $this->cash->id)->set('amount', '30000')->set('reference', 'ATM-1')
            ->call('addRow')->assertHasNoErrors()
            ->assertSet('from_account_id', $this->bank->id)->assertSet('to_account_id', null)->assertSet('amount', '')
            ->set('to_account_id', $second->id)->set('amount', '50000')->call('addRow')->assertHasNoErrors()
            ->assertCount('rows', 2)->assertSee('after the table')
            // More than is left after the table: refused at once.
            ->set('to_account_id', $this->cash->id)->set('amount', '30000')->call('addRow')->assertHasErrors(['amount'])
            // Another company's bank belongs on Between Companies.
            ->set('to_account_id', $this->otherBank->id)->set('amount', '10')->call('addRow')->assertHasErrors(['to_account_id']);

        $this->assertSame(0, Transfer::count(), 'nothing saved before Save all');
        $page->call('saveAll')->assertHasNoErrors()->assertCount('rows', 0)->assertSet('from_account_id', $this->bank->id);

        $this->assertSame(2, Transfer::count());
        $this->assertMoney('20000.00', $this->bank);
        $this->assertMoney('50000.00', $second);
    }

    public function test_between_companies(): void
    {
        Volt::test('transfers.batch', ['mode' => 'intercompany'])
            ->set('from_company_id', $this->company->id)->assertSet('from_account_id', $this->bank->id) // its only bank
            ->set('to_company_id', $this->other->id)->assertSet('to_account_id', $this->otherBank->id)
            ->set('amount', '15000')->call('addRow')->assertHasNoErrors()
            ->assertSet('to_company_id', null)->assertSet('from_company_id', $this->company->id)
            ->set('to_company_id', $this->other->id)->assertSee('After the table Al-Majeed Enterprises owes Al-Noor Traders')
            ->set('to_company_id', null)
            ->call('saveAll')->assertHasNoErrors();

        $this->assertSame('15000.00', Balances::owedBetween($this->company->id, $this->other->id));
    }

    public function test_advances_and_returns_with_a_different_agent_account_per_row(): void
    {
        Volt::test('transfers.batch', ['mode' => 'advance'])
            ->set('from_company_id', $this->company->id)->set('from_account_id', $this->bank->id)
            ->set('to_account_id', $this->agentCash->id)->set('amount', '4000')->call('addRow')->assertHasNoErrors()
            ->set('to_account_id', $this->agentBank->id)->set('amount', '6000')->call('addRow')->assertHasNoErrors()
            ->set('to_account_id', $this->agentCash->id)->assertSeeHtml('After the table: <strong>Rs. 10,000.00</strong>')->set('to_account_id', null)
            ->call('saveAll')->assertHasNoErrors();
        $this->assertSame('10000.00', Balances::agentOwed($this->agent->id, $this->company->id));

        $page = Volt::test('transfers.batch', ['mode' => 'return', 'company' => $this->company->id, 'account' => $this->bank->id])
            ->assertSet('from_company_id', $this->company->id)->assertSet('to_account_id', $this->bank->id)
            ->set('from_account_id', $this->agentCash->id)->set('amount', '3000')->call('addRow')->assertHasNoErrors()
            ->assertSet('to_account_id', $this->bank->id)->assertSet('from_account_id', null)
            // The cash held 4,000: 3,000 is in the table, so 2,000 more is short.
            ->set('from_account_id', $this->agentCash->id)->set('amount', '2000')->call('addRow')->assertHasErrors(['amount'])
            ->set('from_account_id', $this->agentBank->id)->set('amount', '6000')->call('addRow')->assertHasNoErrors();

        // Editing a row brings the white card back afterwards.
        $page->call('editRow', 0)->assertSet('from_account_id', $this->agentCash->id)->set('amount', '4000')->call('addRow')->assertHasNoErrors()
            ->assertSet('to_account_id', $this->bank->id)
            ->call('saveAll')->assertHasNoErrors();

        $this->assertSame('0.00', Balances::agentOwed($this->agent->id, $this->company->id));
        $this->assertMoney('100000.00', $this->bank);
    }

    public function test_save_all_is_all_or_nothing(): void
    {
        $page = Volt::test('transfers.batch', ['mode' => 'own'])
            ->set('from_account_id', $this->bank->id)
            ->set('to_account_id', $this->cash->id)->set('amount', '1000')->call('addRow')->assertHasNoErrors();

        // Money leaves the bank elsewhere before the table is saved.
        app(\App\Services\TransferService::class)->save(null, ['from_account_id' => $this->bank->id, 'to_account_id' => $this->cash->id, 'amount' => '99500', 'date' => now()->toDateString()]);

        $page->call('saveAll')->assertCount('rows', 1);
        $this->assertSame(1, Transfer::count());
    }
}
