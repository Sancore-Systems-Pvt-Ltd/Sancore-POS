<?php

namespace App\Organization;

use App\Shared\Support\AuditRedactor;
use Illuminate\Support\Facades\DB;

final class SetupAudit
{
    public static function record(int $actor, string $action, string $subject, int $id, array $details = []): void
    {
        DB::table('setup_audit_events')->insert([
            'actor_id' => $actor,
            'action' => $action,
            'subject_type' => $subject,
            'subject_id' => $id,
            'details' => AuditRedactor::encode($details),
            'created_at' => now(),
        ]);
    }
}
