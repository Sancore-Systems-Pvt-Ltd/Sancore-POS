<?php

namespace App\Http\Controllers\Sessions;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Sessions\Actions\CashSessionService;
use App\Http\Controllers\Concerns\HandlesOperations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class CashSessionController extends Controller
{
    use HandlesOperations;

    public function index(Request $request, AuthorizationService $authorization): View
    {
        $user = $request->user();
        $supervisor = $this->supervises($request, $authorization);
        $sessions = DB::table('cash_sessions as session')
            ->join('registers as register', 'register.id', '=', 'session.register_id')
            ->join('users as cashier', 'cashier.id', '=', 'session.cashier_id')
            ->when(! $supervisor, fn ($query) => $query->where('session.cashier_id', $user->id))
            ->when($request->filled('status'), fn ($query) => $query->where('session.status', $request->string('status')))
            ->orderByDesc('session.id')->limit(100)
            ->get(['session.*', 'register.name as register_name', 'cashier.name as cashier_name']);
        $assigned = DB::table('registers')->where('active', true)
            ->when(! $authorization->allows($user, PermissionCode::SessionsReconcile), fn ($query) => $query
                ->whereIn('id', DB::table('register_staff')->where('user_id', $user->id)->pluck('register_id')))
            ->whereNotIn('id', DB::table('cash_sessions')->whereNotNull('active_register_key')->pluck('register_id'))
            ->orderBy('name')->get();

        return view('sessions.index', [
            'sessions' => $sessions,
            'openRegisters' => $assigned,
            'mine' => $sessions->first(fn ($session) => $session->status === 'open' && (int) $session->cashier_id === $user->id),
            'supervisor' => $supervisor,
            'canOpen' => $authorization->allows($user, PermissionCode::SessionsOpen),
        ]);
    }

    public function show(Request $request, int $session, CashSessionService $sessions, AuthorizationService $authorization): View
    {
        $record = $this->visibleSession($request, $session, $authorization);
        $user = $request->user();
        $movements = DB::table('cash_movements as movement')->join('users as operator', 'operator.id', '=', 'movement.operator_id')
            ->leftJoin('cash_sessions as related', 'related.id', '=', 'movement.related_session_id')
            ->where('movement.cash_session_id', $session)->orderBy('movement.id')
            ->get(['movement.*', 'operator.name as operator_name']);
        $approvals = DB::table('approvals as approval')->join('permissions as permission', 'permission.id', '=', 'approval.permission_id')
            ->where('approval.requester_id', $user->id)->where('permission.code', PermissionCode::CashMovementsManage->value)
            ->where('approval.status', 'approved')->whereNull('approval.consumed_at')
            ->where(fn ($query) => $query->whereNull('approval.expires_at')->orWhere('approval.expires_at', '>', now()))
            ->get(['approval.id', 'approval.amount_minor', 'approval.reason']);

        return view('sessions.show', [
            'session' => $record,
            'summary' => $record->status === 'open' ? $sessions->summary($session) : (json_decode((string) $record->closing_summary, true) ?: $sessions->summary($session)),
            'movements' => $movements,
            'counts' => DB::table('cash_session_counts as count')->join('users as counter', 'counter.id', '=', 'count.counted_by')
                ->where('count.cash_session_id', $session)->orderBy('count.id')->get(['count.*', 'counter.name as counter_name']),
            'categories' => CashSessionService::CATEGORIES,
            'labels' => CashSessionService::CATEGORY_LABELS,
            'approvals' => $approvals,
            'threshold' => $sessions->varianceThreshold(),
            'approvalThreshold' => (int) (DB::table('business_settings')->where('id', 1)->value('approval_threshold_minor') ?? 0),
            'isCashier' => (int) $record->cashier_id === $user->id,
            'canManageCash' => $authorization->allows($user, PermissionCode::CashMovementsManage),
            'canReconcile' => $authorization->allows($user, PermissionCode::SessionsReconcile) && (int) $record->cashier_id !== $user->id,
            'canClose' => $authorization->allows($user, PermissionCode::SessionsClose) || $authorization->allows($user, PermissionCode::SessionsReconcile),
            'staff' => DB::table('users')->where('active', true)->where('id', '!=', $record->cashier_id)->orderBy('name')->get(['id', 'name']),
            'audit' => DB::table('operations_audit_events as event')->leftJoin('users as actor', 'actor.id', '=', 'event.actor_id')
                ->where('event.subject_type', 'cash_session')->where('event.subject_id', $session)->orderBy('event.id')
                ->get(['event.*', 'actor.name as actor_name']),
        ]);
    }

    public function report(Request $request, int $session, CashSessionService $sessions, AuthorizationService $authorization): View
    {
        $record = $this->visibleSession($request, $session, $authorization);

        return view('sessions.report', [
            'session' => $record,
            'summary' => json_decode((string) $record->closing_summary, true) ?: $sessions->summary($session),
            'counts' => DB::table('cash_session_counts as count')->join('users as counter', 'counter.id', '=', 'count.counted_by')
                ->where('count.cash_session_id', $session)->orderBy('count.id')->get(['count.*', 'counter.name as counter_name']),
            'labels' => CashSessionService::CATEGORY_LABELS + array_merge(...array_values(CashSessionService::CATEGORIES)),
        ]);
    }

    public function open(Request $request, CashSessionService $sessions): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['opening_cash' => 'opening_cash_minor']);
        $data = $request->validate([
            'register_id' => ['required', 'integer', 'exists:registers,id'],
            'opening_cash_minor' => ['required', 'integer', 'min:0'],
        ], [], ['opening_cash_minor' => 'counted opening cash']);

        return $this->operate($request, fn () => $sessions->open($request->user(), $data['register_id'], $data['opening_cash_minor']),
            'Register session opened with the counted opening cash.', fn (int $id) => ['cash_session_id' => $id],
            fn (int $id) => route('sessions.show', $id), 201);
    }

    public function movement(Request $request, int $session, CashSessionService $sessions): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['amount' => 'amount_minor']);
        $data = $request->validate([
            'direction' => ['required', 'in:in,out'],
            'category' => ['required', 'string', Rule::in(array_keys(CashSessionService::CATEGORIES[$request->input('direction')] ?? []))],
            'amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:160'], 'approval_id' => ['nullable', 'integer', 'exists:approvals,id'],
        ], [], ['amount_minor' => 'amount']);

        return $this->operate($request, fn () => $sessions->recordMovement(
            $request->user(), $session, $data['direction'], $data['category'], $data['amount_minor'],
            $data['reason'], $data['reference'] ?? null, $data['approval_id'] ?? null,
        ), 'Cash movement recorded.', fn (int $id) => ['cash_movement_id' => $id], null, 201);
    }

    public function count(Request $request, int $session, CashSessionService $sessions): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['actual_cash' => 'actual_cash_minor']);
        $data = $request->validate([
            'actual_cash_minor' => ['required', 'integer', 'min:0'], 'variance_reason' => ['nullable', 'string', 'max:1000'],
        ], [], ['actual_cash_minor' => 'counted cash']);

        return $this->operate($request, fn () => $sessions->count($request->user(), $session, $data['actual_cash_minor'], $data['variance_reason'] ?? null),
            'Drawer count recorded. Review the variance, then close the session.', fn (array $result) => $result);
    }

    public function close(Request $request, int $session, CashSessionService $sessions): JsonResponse|RedirectResponse
    {
        return $this->operate($request, fn () => $sessions->close($request->user(), $session), 'Cash session closed.');
    }

    public function reconcile(Request $request, int $session, CashSessionService $sessions): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['reviewed_cash' => 'reviewed_cash_minor']);
        $data = $request->validate([
            'note' => ['required', 'string', 'max:1000'], 'reviewed_cash_minor' => ['nullable', 'integer', 'min:0'],
            'handover_to' => ['nullable', 'integer', 'exists:users,id'], 'handover_reference' => ['nullable', 'string', 'max:160'],
            'variance_accepted' => ['sometimes', 'boolean'],
        ], [], ['reviewed_cash_minor' => 'reviewer count']);

        return $this->operate($request, fn () => $sessions->reconcile(
            $request->user(), $session, $data['note'], $data['reviewed_cash_minor'] ?? null,
            $data['handover_to'] ?? null, $data['handover_reference'] ?? null, (bool) ($data['variance_accepted'] ?? false),
        ), 'Cash session reconciled and custody recorded.');
    }

    private function supervises(Request $request, AuthorizationService $authorization): bool
    {
        return $authorization->allows($request->user(), PermissionCode::SessionsReconcile)
            || $authorization->allows($request->user(), PermissionCode::AuditView);
    }

    private function visibleSession(Request $request, int $session, AuthorizationService $authorization): object
    {
        $record = DB::table('cash_sessions as session')
            ->join('registers as register', 'register.id', '=', 'session.register_id')
            ->join('users as cashier', 'cashier.id', '=', 'session.cashier_id')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'session.reconciled_by')
            ->leftJoin('users as custodian', 'custodian.id', '=', 'session.handover_to')
            ->where('session.id', $session)
            ->first(['session.*', 'register.name as register_name', 'cashier.name as cashier_name',
                'reviewer.name as reviewer_name', 'custodian.name as custodian_name']);
        abort_if($record === null, 404);
        abort_unless((int) $record->cashier_id === $request->user()->id || $this->supervises($request, $authorization), 403);

        return $record;
    }
}
