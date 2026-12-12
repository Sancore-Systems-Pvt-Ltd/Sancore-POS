<?php

namespace App\Http\Controllers\Data;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class DataManagementController extends Controller
{
    private const PORTABLE_DATASETS = [
        'items' => 'Items master',
        'variants' => 'Item variants',
        'customers' => 'Customers',
        'suppliers' => 'Suppliers',
        'invoices' => 'Sales invoices',
        'invoice-lines' => 'Sales invoice lines',
        'customer-payments' => 'Customer payments',
        'supplier-bills' => 'Supplier bills',
        'supplier-payments' => 'Supplier payments',
        'receipts' => 'Goods receipts',
        'stock-movements' => 'Stock movements',
        'receivable-entries' => 'Customer receivable entries',
        'receivable-allocations' => 'Customer receivable allocations',
        'payable-entries' => 'Supplier payable entries',
        'payable-allocations' => 'Supplier payable allocations',
        'audit' => 'Operations audit events',
        'import-batches' => 'Import batches',
        'import-rows' => 'Import batch rows',
    ];

    public function __invoke(Request $request): View
    {
        $canManage = $request->user()->can('manage-organization');
        $canExport = $request->user()->can('protected_data.export');
        abort_unless($canManage || $canExport, 403);

        $batches = $canManage
            ? DB::table('data_import_batches as batch')
                ->leftJoin('users as actor', 'actor.id', '=', 'batch.created_by')
                ->orderByDesc('batch.id')
                ->limit(25)
                ->get(['batch.*', 'actor.name as actor_name'])
            : collect();

        $verifications = $canManage
            ? DB::table('data_recovery_verifications')->orderByDesc('id')->limit(20)->get()
            : collect();

        return view('data.index', [
            'canManage' => $canManage,
            'canExport' => $canExport,
            'datasets' => self::PORTABLE_DATASETS,
            'batches' => $batches,
            'verifications' => $verifications,
        ]);
    }
}
