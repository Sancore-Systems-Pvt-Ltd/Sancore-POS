<?php

namespace App\Http\Controllers\Valuation;

use App\Domain\Costing\Services\FifoCosting;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class ValuationController extends Controller
{
    public function index(FifoCosting $costing): View
    {
        $locations = DB::table('locations')->where('active', true)->get()->map(function ($location) use ($costing) {
            $location->inventory_value_minor = $costing->inventoryValue((int) $location->id);

            return $location;
        });

        return view('valuation.index', compact('locations'));
    }

    public function adjust(Request $request, int $layer, FifoCosting $costing): JsonResponse
    {
        $data = $request->validate(['final_unit_cost_minor' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'max:1000']]);
        $id = $costing->adjustProvisionalCost($request->user(), $layer, $data['final_unit_cost_minor'], $data['reason']);

        return response()->json(['data' => ['valuation_adjustment_id' => $id]], 201);
    }
}
