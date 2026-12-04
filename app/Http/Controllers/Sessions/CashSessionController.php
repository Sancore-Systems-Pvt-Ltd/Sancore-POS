<?php

namespace App\Http\Controllers\Sessions;

use App\Domain\Sessions\Actions\CashSessionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CashSessionController extends Controller
{
    public function index(): View
    {
        return view('sessions.index', ['sessions' => DB::table('cash_sessions')->latest('id')->limit(100)->get()]);
    }

    public function open(Request $request, CashSessionService $sessions): JsonResponse
    {
        $data = $request->validate(['register_id' => ['required', 'integer', 'exists:registers,id'], 'opening_cash_minor' => ['required', 'integer', 'min:0']]);

        return response()->json(['data' => ['cash_session_id' => $sessions->open($request->user(), $data['register_id'], $data['opening_cash_minor'])]], 201);
    }

    public function movement(Request $request, int $session, CashSessionService $sessions): JsonResponse
    {
        $data = $request->validate([
            'direction' => ['required', 'in:in,out'], 'category' => ['required', 'string', 'max:32'],
            'amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:160'], 'approval_id' => ['nullable', 'integer', 'exists:approvals,id'],
        ]);
        $id = $sessions->recordMovement($request->user(), $session, $data['direction'], $data['category'], $data['amount_minor'], $data['reason'], $data['reference'] ?? null, $data['approval_id'] ?? null);

        return response()->json(['data' => ['cash_movement_id' => $id]], 201);
    }

    public function count(Request $request, int $session, CashSessionService $sessions): JsonResponse
    {
        $data = $request->validate(['actual_cash_minor' => ['required', 'integer', 'min:0'], 'variance_reason' => ['nullable', 'string', 'max:1000']]);

        return response()->json(['data' => $sessions->count($request->user(), $session, $data['actual_cash_minor'], $data['variance_reason'] ?? null)]);
    }

    public function close(Request $request, int $session, CashSessionService $sessions): JsonResponse
    {
        $sessions->close($request->user(), $session);

        return response()->json(['message' => 'Cash session closed.']);
    }

    public function reconcile(Request $request, int $session, CashSessionService $sessions): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']]);
        $sessions->reconcile($request->user(), $session, $data['note']);

        return response()->json(['message' => 'Cash session reconciled.']);
    }
}
