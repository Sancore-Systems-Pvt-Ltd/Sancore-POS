<?php

namespace App\Http\Controllers\Data;

use App\Http\Controllers\Controller;
use App\Jobs\ExportReportJob;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PortableExportController extends Controller
{
    private const TABLES = [
        'items' => 'items', 'variants' => 'item_variants', 'customers' => 'customers', 'suppliers' => 'suppliers',
        'invoices' => 'sales_invoices', 'invoice-lines' => 'sales_invoice_lines',
        'customer-payments' => 'customer_payments', 'supplier-bills' => 'supplier_bills',
        'supplier-payments' => 'supplier_payments', 'receipts' => 'goods_receipts',
        'stock-movements' => 'stock_movements', 'receivable-entries' => 'customer_receivable_entries',
        'receivable-allocations' => 'customer_receivable_allocations',
        'payable-entries' => 'supplier_payable_entries', 'payable-allocations' => 'supplier_payable_allocations',
        'audit' => 'operations_audit_events',
        'import-batches' => 'data_import_batches', 'import-rows' => 'data_import_rows',
    ];

    public static function tableFor(string $dataset): string
    {
        abort_unless(isset(self::TABLES[$dataset]), 404);

        return self::TABLES[$dataset];
    }

    public function __invoke(Request $request, string $dataset, OperationsAudit $audit): StreamedResponse|JsonResponse|RedirectResponse
    {
        $table = self::tableFor($dataset);
        if ($request->boolean('async')) {
            $id = (string) Str::uuid();
            DB::table('async_exports')->insert([
                'id' => $id, 'user_id' => $request->user()->id, 'kind' => 'portable', 'name' => $dataset,
                'filters' => null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record($request->user()->id, 'DAT', 'portable_export_requested', 'export', 0, ['dataset' => $dataset]);
            ExportReportJob::dispatch($id)->onQueue('exports');

            return $request->expectsJson()
                ? response()->json(['id' => $id, 'status' => 'pending', 'status_url' => route('exports.show', $id)], 202)
                : redirect()->route('notifications.index');
        }
        $columns = Schema::getColumnListing($table);
        $audit->record($request->user()->id, 'DAT', 'portable_exported', 'export', 0, ['dataset' => $dataset]);

        return response()->streamDownload(function () use ($table, $columns): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, $columns);
            DB::table($table)->orderBy('id')->chunk(500, function ($rows) use ($output, $columns): void {
                foreach ($rows as $row) {
                    $values = [];
                    foreach ($columns as $column) {
                        $value = $row->{$column};
                        $values[] = is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
                    }
                    fputcsv($output, $values);
                }
            });
            fclose($output);
        }, $dataset.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
