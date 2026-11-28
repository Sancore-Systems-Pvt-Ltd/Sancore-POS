<?php

namespace App\Organization\Http;

use App\Models\User;
use App\Organization\AllocateDocumentNumber;
use App\Organization\SetupAudit;
use App\Organization\SetupPosting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SetupPostingController
{
    public function role(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'enabled' => ['required', 'boolean'],
            'role' => ['sometimes', 'required', 'in:cashier,store_manager'],
        ]);
        $roleName = $data['role'] ?? 'cashier';
        abort_if($roleName === 'store_manager' && ! $request->user()->can('administer-organization'), 403);

        DB::transaction(function () use ($request, $data, $roleName) {
            $user = User::query()->lockForUpdate()->findOrFail($data['user_id']);
            $role = DB::table($roleName === 'cashier' ? 'cashier_roles' : 'store_manager_roles')->where('user_id', $user->id);
            $actor = $request->user()->id;
            if ($data['enabled']) {
                if ($role->exists()) {
                    return;
                }

                $role->insert(['user_id' => $user->id] + ($roleName === 'cashier'
                    ? ['assigned_by' => $actor, 'assigned_at' => now()]
                    : []));
            } elseif ($role->delete() === 0) {
                return;
            }

            SetupAudit::record($actor, $data['enabled'] ? 'granted' : 'revoked', 'staff_role', $user->id, ['role' => $roleName]);
        }, 3);

        return redirect()->route('organization.show', [], 303)->withFragment('setup-readiness')
            ->with('status', 'Staff role updated.');
    }

    public function opening(Request $request, SetupPosting $posting): RedirectResponse
    {
        if (is_string($request->input('sku'))) {
            $request->merge(['sku' => strtoupper($request->input('sku'))]);
        }

        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'sku' => ['required', 'string', 'regex:/\A[A-Z0-9-]{1,32}\z/'],
            'name' => ['required', 'string', 'max:100'],
            'quantity' => ['required', 'integer', 'between:1,1000000'],
            'unit_cost_minor' => ['required', 'integer', 'between:0,1000000000'],
            'selling_price_minor' => ['sometimes', 'required', 'integer', 'between:1,1000000000'],
        ]);
        $posting->openStock($request->user(), $data);

        return redirect()->route('setup-sales.show', [], 303)->with('status', 'Opening stock posted.');
    }

    public function price(Request $request, int $stock): RedirectResponse
    {
        $data = $request->validate(['selling_price_minor' => ['required', 'integer', 'between:1,1000000000']]);
        DB::transaction(function () use ($request, $stock, $data) {
            $item = DB::table('opening_stock')->where('id', $stock);
            $previous = $item->lockForUpdate()->first(['selling_price_minor']);
            abort_if($previous === null, 404);
            $item->update($data);
            SetupAudit::record($request->user()->id, 'price_updated', 'opening_stock', $stock, [
                'previous_minor' => $previous->selling_price_minor,
                'new_minor' => (int) $data['selling_price_minor'],
            ]);
        }, 3);

        return redirect()->route('setup-sales.show', [], 303)->withFragment('sample-sale')
            ->with('status', 'Selling price saved.');
    }

    public function show(Request $request): View
    {
        $admin = $request->user()->can('manage-organization');
        $registers = DB::table('registers')
            ->join('locations', 'locations.id', '=', 'registers.location_id')
            ->where('locations.active', true)->where('registers.active', true)
            ->select('registers.*', 'locations.name as location_name');
        if (! $admin) {
            $registers->join('register_staff', 'register_staff.register_id', '=', 'registers.id')
                ->where('register_staff.user_id', $request->user()->id);
        }
        $registers = $registers->orderBy('registers.name')->get();

        return view('organization.setup-sales', [
            'admin' => $admin,
            'registers' => $registers,
            'locations' => $admin ? DB::table('locations')->where('active', true)->orderBy('name')->get() : collect(),
            'stock' => DB::table('opening_stock')->whereIn('location_id', $registers->pluck('location_id'))
                ->where('available_quantity', '>', 0)->orderBy('sku')
                ->get(['id', 'location_id', 'sku', 'name', 'available_quantity', 'selling_price_minor']),
            'tenders' => DB::table('tenders')->where('active', true)->orderBy('name')->get(),
            'requestId' => (string) Str::uuid(),
            'sales' => $admin ? DB::table('setup_sales')->latest('id')->limit(20)->get(['id', 'document_number']) : collect(),
        ]);
    }

    public function store(Request $request, SetupPosting $posting, AllocateDocumentNumber $allocate): RedirectResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'register_id' => ['required', 'integer'],
            'opening_stock_id' => ['required', 'integer'],
            'tender_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'between:1,1000000'],
            'unit_price_minor' => ['sometimes', 'required', 'integer', 'between:1,1000000000'],
            'override_price' => ['sometimes', 'boolean'],
            'amount_minor' => ['sometimes', 'required', 'integer', 'between:1,1000000000000000'],
        ]);
        if ($request->boolean('override_price')) {
            $request->validate(['unit_price_minor' => ['required', 'integer', 'between:1,1000000000']]);
        }
        $sale = $posting->postSale($request->user(), $data, $allocate);

        return redirect()->route('setup-sales.receipt', $sale, 303);
    }

    public function receipt(Request $request, int $sale): View
    {
        $document = DB::table('setup_sales')->find($sale);
        abort_if($document === null, 404);
        $user = $request->user();
        abort_unless($user->can('manage-organization') || (
            (int) $document->posted_by === $user->id
            && DB::table('register_staff')->where('user_id', $user->id)
                ->where('register_id', $document->register_id)->exists()
        ), 403);

        return view('organization.sample-sale-receipt', [
            'sale' => $document,
            'payment' => DB::table('setup_sale_payments')->where('sale_id', $sale)->first(),
            'movement' => DB::table('setup_sale_stock_movements')->where('sale_id', $sale)->first(['quantity_delta']),
            'reconciled' => SetupPosting::reconciledSales()->where('sale.id', $sale)->exists(),
        ]);
    }
}
