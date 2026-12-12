<?php

namespace App\Domain\Identity\Services;

use App\Shared\Support\AuditRedactor;
use Illuminate\Support\Facades\DB;

final class IdentityAudit
{
    public function record(
        ?int $actorId,
        string $action,
        ?int $subjectUserId = null,
        array $details = [],
    ): void {
        DB::table('identity_audit_events')->insert([
            'actor_id' => $actorId,
            'subject_user_id' => $subjectUserId,
            'action' => $action,
            'details' => AuditRedactor::encode($details),
            'created_at' => now(),
        ]);
    }
}
