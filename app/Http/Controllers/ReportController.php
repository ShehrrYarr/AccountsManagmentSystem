<?php

namespace App\Http\Controllers;

use App\Services\ReportService;
use App\Support\Csv;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Print, PDF and Excel (CSV) of a report, with the same filters as on screen (?company=&from=&to=).
 */
class ReportController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function export(Request $request, string $report, string $format)
    {
        abort_unless(ReportService::canView($request->user(), $report), 403);

        $v = $request->validate([
            'company' => ['nullable', 'integer', 'min:0'], // 0: no company (the cash pot)
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $company = isset($v['company']) ? (int) $v['company'] : null;
        abort_if($company && ! \App\Models\Company::withTrashed()->whereKey($company)->exists(), 404);

        $data = $this->reports->build($report, $request->user(), $company, $v['from'] ?? null, $v['to'] ?? null)
            + ['query' => ReportService::query($company, $v['from'] ?? null, $v['to'] ?? null)];
        $file = Str::slug($data['title'].($data['company'] ? ' '.$data['company'] : '')).'-'.now()->format('Ymd');

        return match ($format) {
            'print' => view('ams.reports.print', $data + ['forPdf' => false]),
            'pdf' => Pdf::loadView('ams.reports.print', $data + ['forPdf' => true])->setPaper('a4', 'landscape')->download($file.'.pdf'),
            'csv' => Csv::download($this->lines($data), $file.'.csv'),
        };
    }

    /** Every table of the report one after another, money as plain numbers. */
    private function lines(array $data): array
    {
        $lines = [
            [$data['title']],
            [($data['company'] ?? 'All companies').' · '.($data['from'] ? $data['from']->format('Y-m-d') : 'Beginning').' to '.$data['to']->format('Y-m-d')],
        ];
        foreach ($data['sections'] as $section) {
            $lines[] = [];
            $lines[] = [$section['title']];
            $lines[] = array_column($section['columns'], 'label');
            foreach ($section['rows'] as $row) {
                $lines[] = array_map(fn ($c) => ReportService::cell($row[$c['key']] ?? null, $c['type'] ?? null, true), $section['columns']);
            }
            if ($section['totals'] && $section['rows']) {
                $lines[] = array_map(fn ($c) => ReportService::cell($section['totals'][$c['key']] ?? null, ($c['type'] ?? null) === 'date' ? null : ($c['type'] ?? null), true), $section['columns']);
            }
        }

        return $lines;
    }
}
