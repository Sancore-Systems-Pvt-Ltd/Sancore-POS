<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SalesReportController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization, OperationsAudit $audit): StreamedResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $locations = DB::table('locations')->pluck('id')->filter(
            fn ($id): bool => $authorization->allows($request->user(), 'reports.view', (int) $id)
        )->values()->all();

        $audit->record($request->user()->id, 'REP', 'sales_report_exported', 'report', 0, [
            'from' => $filters['from'], 'to' => $filters['to'], 'location_ids' => $locations,
        ]);

        return response()->streamDownload(function () use ($filters, $locations): void {
            $out = fopen('php://output', 'wb');
            fputcsv($out, ['Invoice ID', 'Invoice date', 'Status', 'Total minor units']);
            DB::table('sales_invoices')
                ->whereIn('location_id', $locations)
                ->whereBetween('invoice_date', [$filters['from'], $filters['to']])
                ->where('status', 'posted')
                ->orderBy('id')
                ->select(['id', 'invoice_date', 'status', 'total_minor'])
                ->chunk(500, function ($invoices) use ($out): void {
                    foreach ($invoices as $invoice) {
                        fputcsv($out, [(int) $invoice->id, $invoice->invoice_date, $invoice->status, (int) $invoice->total_minor]);
                    }
                });
            fclose($out);
        }, 'sales-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
