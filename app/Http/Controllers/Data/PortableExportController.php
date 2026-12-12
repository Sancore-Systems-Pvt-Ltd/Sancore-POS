<?php

namespace App\Http\Controllers\Data;

use App\Http\Controllers\Controller;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    public function __invoke(Request $request, string $dataset, OperationsAudit $audit): StreamedResponse
    {
        abort_unless(isset(self::TABLES[$dataset]), 404);
        $table = self::TABLES[$dataset];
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
