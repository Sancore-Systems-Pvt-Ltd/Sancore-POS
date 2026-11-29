<?php

namespace App\Domain\Identity\Services;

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
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
