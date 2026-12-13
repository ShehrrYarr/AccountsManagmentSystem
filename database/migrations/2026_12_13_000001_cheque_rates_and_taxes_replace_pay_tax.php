<?php

use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Services\LedgerService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Govt cheques get the bill's figures, typed in the Govt Cheques table: the rate amount, the GST
 * (Total = rate + GST) and any number of taxes, one amount per tax name. They are a record only:
 * no balance or ledger changes, and the cheque amount stays as entered.
 *
 * This replaces the Pay Tax page: its tax payments (none on the live server when removed) are
 * voided so their banks and departments get the money back, then removed with their history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cheques', function (Blueprint $table) {
            $table->decimal('rate_amount', 15, 2)->nullable()->after('amount');
            $table->decimal('gst', 15, 2)->nullable()->after('rate_amount');
        });

        Schema::create('cheque_taxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cheque_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tax_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->timestamps();
            $table->unique(['cheque_id', 'tax_id']);
        });

        // Pay Tax goes away: undo what its entries did to the balances, then forget them.
        $ledger = app(LedgerService::class);
        $ledger->batch(function () use ($ledger) {
            Transaction::query()
                ->where('source_type', 'tax_payment')
                ->where('status', TransactionStatus::Posted)
                ->with('entries')
                ->orderByDesc('id')
                ->get()
                ->each(fn (Transaction $t) => $ledger->void($t));
        });
        DB::table('transactions')->where('source_type', 'tax_payment')->delete(); // their lines go with them
        DB::table('audit_logs')->whereIn('auditable_type', ['tax_payment', 'App\\Models\\TaxPayment'])->delete();

        Schema::dropIfExists('tax_payment_change_requests');
        Schema::dropIfExists('tax_payments');
    }

    public function down(): void
    {
        // The Pay Tax tables are not brought back (that page no longer exists).
        Schema::dropIfExists('cheque_taxes');
        Schema::table('cheques', fn (Blueprint $table) => $table->dropColumn(['rate_amount', 'gst']));
    }
};
