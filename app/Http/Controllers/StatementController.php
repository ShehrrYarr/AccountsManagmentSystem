<?php

namespace App\Http\Controllers;

use App\Services\StatementService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Printable / PDF statements (same data as the on-screen statements).
 */
class StatementController extends Controller
{
    public function __construct(private StatementService $statements) {}

    public function print(Request $request, string $kind, int $id)
    {
        return view('ams.statements.print', $this->data($request, $kind, $id) + ['forPdf' => false]);
    }

    public function pdf(Request $request, string $kind, int $id)
    {
        $data = $this->data($request, $kind, $id);
        $pdf = Pdf::loadView('ams.statements.print', $data + ['forPdf' => true])->setPaper('a4', 'landscape');

        return $pdf->download(Str::slug($data['title'].' '.$data['name']).'-'.now()->format('Ymd').'.pdf');
    }

    /** The statement as a CSV file for Excel: opening, every line, closing. */
    public function csv(Request $request, string $kind, int $id)
    {
        $s = $this->data($request, $kind, $id);
        $money = fn ($v) => $v === null ? '' : \App\Support\Money::of($v);

        $lines = [
            [$s['title'].' — '.$s['name']],
            array_filter([$s['company']?->name, 'Period: '.($s['from'] ? $s['from']->format('Y-m-d') : 'Beginning').' to '.$s['to']->format('Y-m-d')]),
            [],
            array_values(array_filter(['Date', 'Type', 'Particulars', $s['showCompany'] ? 'Company' : null, 'Reference', 'Notes',
                $s['labels']['debit'], $s['labels']['credit'], $s['labels']['balance']], fn ($v) => $v !== null)),
            array_values(array_filter(['', '', 'Opening balance', $s['showCompany'] ? '' : null, '', '', '', '', $money($s['opening'])], fn ($v) => $v !== null)),
        ];
        foreach ($s['rows'] as $r) {
            $lines[] = array_values(array_filter([$r['date']->format('Y-m-d'), $r['type']->label(), $r['description'], $s['showCompany'] ? (string) $r['company'] : null,
                (string) $r['reference'], (string) $r['notes'], $money($r['debit']), $money($r['credit']), $money($r['balance'])], fn ($v) => $v !== null));
        }
        $lines[] = array_values(array_filter(['', '', 'Closing balance', $s['showCompany'] ? '' : null, '', '', $money($s['totals']['debit']), $money($s['totals']['credit']), $money($s['closing'])], fn ($v) => $v !== null));

        return \App\Support\Csv::download($lines, Str::slug($s['title'].' '.$s['name']).'-'.now()->format('Ymd').'.csv');
    }

    private function data(Request $request, string $kind, int $id): array
    {
        abort_unless(StatementService::canView($request->user(), $kind, $id), 403);

        $validated = $request->validate([
            'company' => ['nullable', 'integer', 'min:0'], // 0: no company (the cash pot)
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $company = isset($validated['company']) ? (int) $validated['company'] : null;
        abort_if($company && ! \App\Models\Company::withTrashed()->whereKey($company)->exists(), 404);

        return $this->statements->build($kind, $id, $company, $validated['from'] ?? null, $validated['to'] ?? null)
            + ['query' => array_filter($validated, fn ($v) => $v !== null && $v !== '')];
    }
}
