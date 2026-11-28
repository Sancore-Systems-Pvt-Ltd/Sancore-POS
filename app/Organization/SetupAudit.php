<?php

namespace App\Organization;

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
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
