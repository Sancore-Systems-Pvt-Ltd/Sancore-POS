<?php

namespace App\Http\Controllers\Identity;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Models\Approval;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Identity\Services\IdentityAudit;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ApprovalController
{
    private const APPROVABLE = [
        PermissionCode::PricesOverride->value,
        PermissionCode::DiscountsApply->value,
        PermissionCode::CreditSalesPost->value,
        PermissionCode::RefundsProcess->value,
        PermissionCode::CashMovementsManage->value,
        PermissionCode::CreditsPost->value,
        PermissionCode::InventoryAdjustmentsPost->value,
        PermissionCode::ProtectedDataExport->value,
    ];

    public function index(Request $request): View
    {
        $canDecide = $request->user()->can(PermissionCode::ApprovalsDecide->value);
        $query = Approval::query()->with(['requester:id,name,email', 'approver:id,name,email', 'permission']);

        if (! $canDecide) {
            $query->where('requester_id', $request->user()->id);
        }

        return view('identity.approvals', [
            'approvals' => $query->latest('id')->limit(100)->get(),
            'registers' => DB::table('registers')->where('active', true)->orderBy('name')->get(),
            'permissions' => DB::table('permissions')->whereIn('code', self::APPROVABLE)->orderBy('name')->get(),
            'canRequest' => $request->user()->can(PermissionCode::ApprovalsRequest->value),
            'canDecide' => $canDecide,
        ]);
    }

    public function store(
        Request $request,
        IdentityAudit $audit,
        AuthorizationService $authorization,
    ): RedirectResponse {
        $data = $request->validate([
            'permission' => ['required', Rule::in(self::APPROVABLE)],
            'register_id' => [
                'nullable',
                Rule::requiredIf($request->input('permission') === PermissionCode::PricesOverride->value),
                'integer',
                'exists:registers,id',
            ],
            'amount_minor' => [
                'nullable',
                Rule::requiredIf($request->input('permission') === PermissionCode::PricesOverride->value),
                'integer',
                'between:0,1000000000000000',
            ],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $permission = DB::table('permissions')->where('code', $data['permission'])->first();
        abort_if($permission === null, 404);
        $register = isset($data['register_id']) ? DB::table('registers')->find($data['register_id']) : null;
        if ($data['permission'] === PermissionCode::PricesOverride->value) {
            abort_unless($register !== null && $authorization->allows(
                $request->user(),
                PermissionCode::SetupSalesPost,
                (int) $register->location_id,
                (int) $register->id,
            ), 403);
        }

        $approval = Approval::query()->create([
            'requester_id' => $request->user()->id,
            'permission_id' => $permission->id,
            'location_id' => $register?->location_id,
            'register_id' => $register?->id,
            'amount_minor' => $data['amount_minor'] ?? null,
            'status' => 'pending',
            'reason' => $data['reason'],
            'requested_at' => now(),
        ]);

        $audit->record($request->user()->id, 'approval_requested', $request->user()->id, [
            'approval_id' => $approval->id,
            'permission' => $permission->code,
        ]);

        return back()->with('status', 'Approval requested.');
    }

    public function decide(
        Request $request,
        int $approval,
        IdentityAudit $audit,
    ): RedirectResponse {
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])]]);

        DB::transaction(function () use ($request, $approval, $data, $audit): void {
            $record = Approval::query()->lockForUpdate()->findOrFail($approval);
            if ($record->status !== 'pending') {
                throw new BusinessRuleException('This approval request has already been decided.');
            }
            if ($record->requester_id === $request->user()->id) {
                throw new BusinessRuleException('A requester cannot approve their own exception.');
            }

            $record->forceFill([
                'status' => $data['decision'],
                'approver_id' => $request->user()->id,
                'decided_at' => now(),
                'expires_at' => $data['decision'] === 'approved' ? now()->addMinutes(30) : null,
            ])->save();

            $audit->record($request->user()->id, 'approval_'.$data['decision'], $record->requester_id, [
                'approval_id' => $record->id,
            ]);
        }, 3);

        return back()->with('status', 'Approval request updated.');
    }
}
