<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\POS\Actions\PosService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * FR-ADM-01: A4 tax invoice for any posted sales invoice (counter or sales order). Rendering and printing
 * never post stock or money (BR-10); the receipt template remains the 80 mm counter document.
 */
final class InvoiceDocumentController extends Controller
{
    public function show(Request $request, int $invoice, PosService $pos, AuthorizationService $authorization): View
    {
        $record = DB::table('sales_invoices')->where('id', $invoice)->first(['id', 'location_id', 'customer_id', 'sales_order_id']);
        abort_if($record === null, 404);
        abort_unless($authorization->allows($request->user(), 'sales.view', (int) $record->location_id), 403);

        $data = $pos->receipt($invoice);
        $customer = $record->customer_id === null ? null : DB::table('customers as customer')
            ->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->where('customer.id', $record->customer_id)->first(['customer.account_number', 'party.id as party_id', 'party.display_name', 'party.legal_name']);
        $billing = $customer === null ? null : DB::table('party_addresses')->where('party_id', $customer->party_id)->where('active', true)
            ->orderByRaw("CASE WHEN type = 'billing' THEN 0 ELSE 1 END")->orderByDesc('primary')->first();

        return view('sales.invoices.show', $data + [
            'business' => DB::table('business_settings')->where('id', 1)->first(),
            'location' => DB::table('locations')->where('id', $record->location_id)->first(),
            'order' => $record->sales_order_id === null ? null : DB::table('sales_orders')->where('id', $record->sales_order_id)->first(['id', 'number', 'customer_reference']),
            'customer' => $customer, 'billing' => $billing,
            'paid_minor' => collect($data['settlements'])->sum('amount_minor') + $data['tenders']->sum(fn ($tender) => (int) $tender->received_minor),
        ]);
    }
}
