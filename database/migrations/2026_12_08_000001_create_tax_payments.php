<?php

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Cheque;
use App\Models\Transaction;
use App\Services\LedgerService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Govt taxes paid for a department get their own page (Pay Tax) instead of a popup on cheques:
 * date, company, bank, department, then per entry the tax, amount, invoice number (unique), notes
 * and optionally one of the department's cheques. Each one leaves the bank and is charged to the
 * department:  Dr Department (tax_id) / Cr Bank  (an agent's own bank: Cr Agent).
 *
 * The taxes added on cheques with the earlier popup are removed (their postings voided, so the
 * bank and the department get them back), and taxes no longer carry percentages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_payments', function (Blueprint $table) {
            $table->id();
            $table->date('date')->index();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('account_id')->constrained(); // the company bank, or the agent's own bank
            $table->foreignId('department_id')->constrained();
            $table->foreignId('cheque_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('tax_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('invoice_number')->index(); // unique among entries not deleted (checked in TaxPaymentService)
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        // An agent asking the admin to edit or delete a tax payment they made.
        Schema::create('tax_payment_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->string('action', 10); // edit | delete
            $table->json('changes')->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 10)->default('pending')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
        });

        // Take back the taxes added on cheques: void their postings, then forget them.
        $chequeType = (new Cheque)->getMorphClass();
        $ledger = app(LedgerService::class);
        $ledger->batch(function () use ($ledger, $chequeType) {
            Transaction::query()
                ->where('source_type', $chequeType)
                ->where('type', TransactionType::Tax->value)
                ->where('status', TransactionStatus::Posted)
                ->with('entries')
                ->get()
                ->each(fn (Transaction $t) => $ledger->void($t));
        });
        DB::table('payment_taxes')->where('taxable_type', $chequeType)->delete();

        Schema::table('payment_taxes', fn (Blueprint $table) => $table->dropColumn('rate'));
        Schema::table('taxes', fn (Blueprint $table) => $table->dropColumn('rate'));
    }

    public function down(): void
    {
        Schema::table('taxes', fn (Blueprint $table) => $table->decimal('rate', 5, 2)->nullable()->after('name'));
        Schema::table('payment_taxes', fn (Blueprint $table) => $table->decimal('rate', 5, 2)->nullable()->after('tax_id'));
        Schema::dropIfExists('tax_payment_change_requests');
        Schema::dropIfExists('tax_payments');
    }
};
