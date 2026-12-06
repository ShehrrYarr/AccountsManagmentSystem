<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Services\DepartmentPortal;
use App\Support\Csv;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * A department login's ledger as a printable page, a PDF or an Excel (CSV) file. Same lines as the
 * screen, and never the admin's company names. The department is always the signed-in login's own.
 */
class DepartmentPortalController extends Controller
{
    public function __construct(private DepartmentPortal $portal) {}

    public function export(Request $request, string $format)
    {
        $department = $request->user()->department;
        abort_unless($request->user()->isDepartment() && $department, 403);

        return self::render($this->portal, $request, $department, $format);
    }

    /** Shared with the API (ledger PDF): print | pdf | csv. */
    public static function render(DepartmentPortal $portal, Request $request, Department $department, string $format)
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $l = $portal->ledger($department, $validated['from'] ?? null, $validated['to'] ?? null);
        $file = Str::slug($department->name.' ledger').'-'.now()->format('Ymd');

        return match ($format) {
            'print' => view('ams.department.print', $l + ['forPdf' => false, 'query' => array_filter($validated)]),
            'pdf' => Pdf::loadView('ams.department.print', $l + ['forPdf' => true, 'query' => []])->setPaper('a4', 'landscape')->download($file.'.pdf'),
            'csv' => Csv::download(self::lines($l), $file.'.csv'),
        };
    }

    /** @return list<list<string>> */
    private static function lines(array $l): array
    {
        $money = fn ($v) => $v === null ? '' : Money::of($v);
        $lines = [
            ['Department Ledger — '.$l['department']->name],
            ['Period: '.($l['from'] ? $l['from']->format('Y-m-d') : 'Beginning').' to '.$l['to']->format('Y-m-d')],
            [],
            ['Date', 'Type', 'Particulars', 'Cheque No.', 'Issuing branch', 'Cheque date', 'Bank / cash', 'Reference', 'Notes', 'Cheques', 'Payments', 'Remaining'],
            ['', '', 'Opening balance', '', '', '', '', '', '', '', '', $money($l['opening'])],
        ];
        foreach ($l['rows'] as $r) {
            $lines[] = [$r['date']->format('Y-m-d'), $r['type'], $r['particulars'], (string) $r['cheque_number'], (string) $r['issuing_branch'],
                $r['cheque_date']?->format('Y-m-d') ?? '', (string) $r['account'], (string) $r['reference'], (string) $r['notes'],
                $money($r['cheque']), $money($r['payment']), $money($r['remaining'])];
        }
        $lines[] = ['', '', 'Closing balance', '', '', '', '', '', '', $money($l['totals']['cheque']), $money($l['totals']['payment']), $money($l['closing'])];

        return $lines;
    }
}
