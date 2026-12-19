<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Models\Approval;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;

final class ApprovalService
{
    public function __construct(private readonly IdentityAudit $audit) {}

    public function consume(
        User $requester,
        int $approvalId,
        PermissionCode $permission,
        ?int $locationId,
        ?int $registerId,
        ?int $amountMinor,
    ): Approval {
        $approval = Approval::query()->with('permission')->lockForUpdate()->findOrFail($approvalId);

        if (! $this->matches($approval, $requester, $permission, $locationId, $registerId, $amountMinor)) {
            throw new BusinessRuleException('The selected approval does not authorize this exact action.', 'approval_mismatch');
        }

        $approval->forceFill(['status' => 'consumed', 'consumed_at' => now()])->save();
        $this->audit->record($requester->id, 'approval_consumed', $requester->id, [
            'approval_id' => $approval->id,
            'permission' => $permission->value,
        ]);

        return $approval;
    }

    /** Validates an approval for a preview (such as a live POS quote) without consuming it. */
    public function check(
        User $requester,
        int $approvalId,
        PermissionCode $permission,
        ?int $locationId,
        ?int $registerId,
        ?int $amountMinor,
    ): bool {
        $approval = Approval::query()->with('permission')->find($approvalId);

        return $approval !== null && $this->matches($approval, $requester, $permission, $locationId, $registerId, $amountMinor);
    }

    private function matches(Approval $approval, User $requester, PermissionCode $permission, ?int $locationId, ?int $registerId, ?int $amountMinor): bool
    {
        return $approval->requester_id === $requester->id
            && $approval->permission?->code === $permission->value
            && $approval->status === 'approved'
            && $approval->consumed_at === null
            && ($approval->expires_at === null || $approval->expires_at->isFuture())
            && ($approval->location_id === null || $approval->location_id === $locationId)
            && ($approval->register_id === null || $approval->register_id === $registerId)
            && ($approval->amount_minor === null || $approval->amount_minor === $amountMinor);
    }
}
