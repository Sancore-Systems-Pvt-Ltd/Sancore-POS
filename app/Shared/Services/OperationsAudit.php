<?php

namespace App\Shared\Services;

use Illuminate\Support\Facades\DB;

final class OperationsAudit
{
    public function record(?int $actorId, string $module, string $action, string $subjectType, int $subjectId, array $details = []): void
    {
        DB::table('operations_audit_events')->insert([
            'actor_id' => $actorId,
            'module' => $module,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
