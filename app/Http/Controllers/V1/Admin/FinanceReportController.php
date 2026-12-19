<?php

namespace App\Http\Controllers\V1\Admin;

use App\Ext\Finance\FinanceReport;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Finance reports (area: finance): JSON + CSV download. */
class FinanceReportController extends Controller
{
    public function fetch(Request $request)
    {
        return response(['data' => $this->report($request)]);
    }

    public function export(Request $request)
    {
        $report = $this->report($request);
        $filename = 'finance-report-' . $report['start_date'] . '-' . $report['end_date'] . '-' . $report['group'] . '.csv';
        return response(FinanceReport::toCsv($report), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function report(Request $request): array
    {
        $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'group' => 'nullable|in:day,month',
        ]);
        $end = $request->input('end_date') ?: date('Y-m-d');
        $start = $request->input('start_date') ?: date('Y-m-d', strtotime($end . ' -29 day'));
        try {
            return FinanceReport::build($start, $end, $request->input('group') ?: 'day');
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }
}
