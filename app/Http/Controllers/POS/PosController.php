<?php

namespace App\Http\Controllers\POS;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\POS\Actions\PosService;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class PosController extends Controller
{
    public function index(Request $request, InventoryLedger $inventory): View
    {
        $registerIds = DB::table('register_staff')->where('user_id', $request->user()->id)->pluck('register_id');
        $registers = DB::table('registers')->whereIn('id', $registerIds)->where('active', true)->orderBy('name')->get();
        $bootstrap = [
            'currency' => DB::table('business_settings')->where('id', 1)->value('currency') ?: 'LKR',
            'registers' => $registers,
            'sessions' => DB::table('cash_sessions')->where('cashier_id', $request->user()->id)->where('status', 'open')->get(),
            'customers' => DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
                ->where('customer.active', true)->where('party.active', true)->orderBy('party.display_name')->get(['customer.id', 'party.display_name']),
            'tenders' => DB::table('tenders')->where('active', true)->where('register_enabled', true)
                ->whereNotNull('payment_account_id')->orderBy('name')->get(),
            'items' => DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.active', true)->where('item.active', true)->where('item.type', 'goods')
                ->orderBy('variant.sku')->get(['variant.id', 'variant.sku', 'variant.tracking_mode', 'variant.sales_price_minor', 'item.name'])
                ->map(function ($item) use ($registers, $inventory) {
                    $item->identifiers = DB::table('item_identifiers')->where('item_variant_id', $item->id)->where('active', true)->pluck('value')->all();
                    $item->availability = $registers->mapWithKeys(fn ($register): array => [
                        $register->id => ExactMath::formatQuantity($inventory->available((int) $register->location_id, (int) $item->id)),
                    ])->all();
                    $item->serials = DB::table('stock_serial_holdings')->where('item_variant_id', $item->id)->where('active', true)
                        ->where('condition', 'sellable')->get(['id', 'location_id', 'serial']);

                    return $item;
                }),
        ];

        return view('pos.index', compact('bootstrap'));
    }

    public function hold(Request $request, PosService $pos): JsonResponse
    {
        $data = $this->cart($request);
        $data['cart_key'] = $request->input('cart_key');

        return response()->json(['data' => ['cart_id' => $pos->hold($request->user(), $data)]], 201);
    }

    public function recall(Request $request, int $cart, PosService $pos): JsonResponse
    {
        return response()->json(['data' => $pos->recall($request->user(), $cart)]);
    }

    public function complete(Request $request, PosService $pos, AuthorizationService $authorization): JsonResponse
    {
        $data = $this->cart($request) + $request->validate([
            'request_key' => ['required', 'uuid'], 'cash_session_id' => ['required', 'integer', 'exists:cash_sessions,id'],
            'held_cart_id' => ['sometimes', 'nullable', 'integer', 'exists:held_carts,id'],
            'credit_minor' => ['sometimes', 'integer', 'min:0'], 'tenders' => ['sometimes', 'array', 'max:8'],
            'tenders.*.tender_id' => ['required', 'integer', 'exists:tenders,id'],
            'tenders.*.amount_minor' => ['required', 'integer', 'min:1'],
            'tenders.*.tendered_minor' => ['sometimes', 'integer', 'min:1'],
            'tenders.*.external_reference' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);
        $data['allow_override'] = $authorization->allows($request->user(), PermissionCode::PricesOverride);
        $data['allow_discount'] = $authorization->allows($request->user(), PermissionCode::DiscountsApply);
        $data['allow_charge'] = $authorization->allows($request->user(), PermissionCode::ChargesApply);

        return response()->json(['data' => $pos->complete($request->user(), $data)]);
    }

    public function receipt(Request $request, int $invoice, PosService $pos): View|JsonResponse
    {
        $receipt = $pos->receipt($invoice);
        if ($request->expectsJson()) {
            return response()->json(['data' => $receipt]);
        }

        return view('pos.receipt', $receipt);
    }

    private function cart(Request $request): array
    {
        return $request->validate([
            'register_id' => ['required', 'integer', 'exists:registers,id'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6'],
            'lines.*.serial_holding_ids' => ['sometimes', 'array'],
            'lines.*.serial_holding_ids.*' => ['integer', 'distinct', 'exists:stock_serial_holdings,id'],
            'lines.*.override_unit_price_minor' => ['sometimes', 'integer', 'min:0'],
            'lines.*.line_discount' => ['sometimes', 'array'],
            'document_discount' => ['sometimes', 'nullable', 'array'],
        ]);
    }
}
