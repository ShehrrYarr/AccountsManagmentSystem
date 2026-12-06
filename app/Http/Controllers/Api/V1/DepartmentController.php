<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\DepartmentPortalController;
use App\Models\Department;
use App\Services\DepartmentPortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A department login's own home screen and ledger (read only), across all companies together and
 * without the admin's company names. Only department logins may call these.
 */
class DepartmentController extends ApiController
{
    public function __construct(private DepartmentPortal $portal) {}

    /** GET department: totals, this month and the latest 10 entries. */
    public function dashboard(Request $request): JsonResponse
    {
        $d = $this->portal->dashboard($this->department($request));

        return response()->json(['data' => [
            'department' => self::departmentData($d['department']),
            'remaining' => $d['remaining'],
            'cheques' => $d['cheques'],
            'payments' => $d['payments'],
            'taxes' => $d['taxes'],
            'counts' => $d['counts'],
            'this_month' => $d['month'],
            'last_entry_date' => $d['lastEntry']?->toDateString(),
            'latest' => array_map(self::row(...), $d['latest']),
        ]]);
    }

    /** GET department/ledger?from=&to= */
    public function ledger(Request $request): JsonResponse
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $l = $this->portal->ledger($this->department($request), $request->query('from'), $request->query('to'));

        return response()->json(['data' => [
            'department' => self::departmentData($l['department']),
            'from' => $l['from']?->toDateString(),
            'to' => $l['to']->toDateString(),
            'opening' => $l['opening'],
            'cheques' => $l['totals']['cheques'],
            'payments' => $l['totals']['payments'],
            'taxes' => $l['totals']['taxes'],
            'counts' => $l['counts'],
            'closing' => $l['closing'],
            'rows' => array_map(self::row(...), $l['rows']),
        ]]);
    }

    /** GET department/ledger/pdf?from=&to= */
    public function ledgerPdf(Request $request)
    {
        return DepartmentPortalController::render($this->portal, $request, $this->department($request), 'pdf');
    }

    private function department(Request $request): Department
    {
        $user = $request->user();
        abort_unless($user?->isDepartment() && $user->department, 403, 'Only a department login can do this.');

        return $user->department;
    }

    private static function departmentData(Department $d): array
    {
        return ['id' => $d->id, 'name' => $d->name, 'code' => $d->code, 'city' => $d->city];
    }

    private static function row(array $r): array
    {
        return [
            'id' => $r['id'],
            'date' => $r['date']->toDateString(),
            'kind' => $r['kind'],
            'type' => $r['type'],
            'particulars' => $r['particulars'],
            'cheque_number' => $r['cheque_number'],
            'issuing_branch' => $r['issuing_branch'],
            'cheque_date' => $r['cheque_date']?->toDateString(),
            'account' => $r['account'],
            'reference' => $r['reference'],
            'notes' => $r['notes'],
            'cheque' => $r['cheque'],
            'payment' => $r['payment'],
            'remaining' => $r['remaining'],
        ];
    }
}
