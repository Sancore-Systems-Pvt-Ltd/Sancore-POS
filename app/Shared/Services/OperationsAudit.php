<?php

namespace App\Shared\Services;

use App\Shared\Support\AuditRedactor;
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
            'details' => AuditRedactor::encode($details),
            'created_at' => now(),
        ]);
    }
}
