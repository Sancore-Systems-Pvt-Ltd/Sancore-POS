<?php

namespace App\Http\Controllers\Data;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OpeningDueTemplateController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        $party = $request->validate(['party' => ['required', 'in:customer,supplier,stock,parties,items']])['party'];

        return response()->streamDownload(function () use ($party): void {
            $output = fopen('php://output', 'wb');
            $columns = match ($party) {
                'stock' => ['location_id', 'item_variant_id', 'quantity', 'unit_cost_minor'],
                'parties' => ['account_number', 'display_name', 'type'],
                'items' => ['sku', 'name', 'type', 'category_id', 'unit_id', 'sales_price_minor', 'purchase_price_minor', 'tracking_mode'],
                default => [$party.'_id', 'amount_minor', 'effective_date', 'currency'],
            };
            fputcsv($output, $columns);
            fclose($output);
        }, $party.'-opening-dues-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
