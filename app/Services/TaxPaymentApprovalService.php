<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\TaxPayment;
use App\Models\TaxPaymentChangeRequest;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Agents save their tax payments straight away, but can't change a saved one themselves: an edit
 * or delete becomes a request that the admin approves (then it is applied through
 * TaxPaymentService) or rejects. One open request per tax payment.
 */
class TaxPaymentApprovalService
{
    public function __construct(private TaxPaymentService $payments) {}

    /** Ask to change a tax payment. $data holds the form values; only real differences are kept. */
    public function requestEdit(TaxPayment $payment, array $data, User $agent, ?string $reason = null): TaxPaymentChangeRequest
    {
        $this->assertMayRequest($payment, $agent);
        $this->payments->check($data, $payment, $agent);

        $changes = [];
        foreach (array_keys(TaxPaymentChangeRequest::FIELDS) as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $new = $this->normalise($field, $data[$field]);
            if ($new !== $this->normalise($field, $payment->getRawOriginal($field))) {
                $changes[$field] = $new;
            }
        }

        if ($changes === []) {
            throw new BusinessRuleException('Nothing was changed.');
        }

        return TaxPaymentChangeRequest::create([
            'tax_payment_id' => $payment->id, 'requested_by' => $agent->id, 'action' => 'edit',
            'changes' => $changes, 'reason' => $reason, 'status' => TaxPaymentChangeRequest::PENDING,
        ]);
    }

    public function requestDelete(TaxPayment $payment, User $agent, ?string $reason = null): TaxPaymentChangeRequest
    {
        $this->assertMayRequest($payment, $agent);

        return TaxPaymentChangeRequest::create([
            'tax_payment_id' => $payment->id, 'requested_by' => $agent->id, 'action' => 'delete',
            'reason' => $reason, 'status' => TaxPaymentChangeRequest::PENDING,
        ]);
    }

    /** Apply the request. If the change no longer passes the rules, it stays pending with the reason. */
    public function approve(TaxPaymentChangeRequest $request, User $admin, ?string $note = null): void
    {
        $this->assertDecidable($request, $admin);

        DB::transaction(function () use ($request, $admin, $note) {
            $payment = $request->taxPayment;
            if (! $payment || $payment->trashed()) {
                throw new BusinessRuleException('This tax payment no longer exists.');
            }

            if ($request->isDelete()) {
                $this->payments->delete($payment);
            } else {
                $this->payments->save($payment, $request->changes, $admin);
            }

            $request->update(['status' => TaxPaymentChangeRequest::APPROVED, 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note]);
        });
    }

    public function reject(TaxPaymentChangeRequest $request, User $admin, ?string $note = null): void
    {
        $this->assertDecidable($request, $admin);
        $request->update(['status' => TaxPaymentChangeRequest::REJECTED, 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note]);
    }

    /** The agent withdraws their own pending request. */
    public function cancel(TaxPaymentChangeRequest $request, User $agent): void
    {
        if (! $request->isPending() || $request->requested_by !== $agent->id) {
            throw new BusinessRuleException('Only your own pending request can be withdrawn.');
        }
        $request->delete();
    }

    private function assertMayRequest(TaxPayment $payment, User $agent): void
    {
        if ($payment->created_by !== $agent->id) {
            throw new BusinessRuleException('You can only ask to change tax payments you made.');
        }
        if ($payment->pendingRequest()->exists()) {
            throw new BusinessRuleException('A change to this tax payment is already waiting for the admin.');
        }
    }

    private function assertDecidable(TaxPaymentChangeRequest $request, User $admin): void
    {
        if (! $admin->isAdmin()) {
            throw new BusinessRuleException('Only the admin can approve or reject changes.');
        }
        if (! $request->isPending()) {
            throw new BusinessRuleException('This request was already '.$request->status.'.');
        }
    }

    private function normalise(string $field, mixed $value): mixed
    {
        return match ($field) {
            'amount' => Money::of($value),
            'company_id', 'account_id', 'department_id', 'cheque_id', 'tax_id' => $value === null || $value === '' ? null : (int) $value,
            'date' => $value ? substr((string) $value, 0, 10) : null,
            default => filled($value) ? trim((string) $value) : null,
        };
    }
}
