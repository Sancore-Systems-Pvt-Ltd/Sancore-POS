<?php

namespace App\Domain\Catalogue\Services;

use App\Shared\Support\AuditRedactor;
use Illuminate\Support\Facades\DB;

final class CatalogueAudit
{
    public function record(
        ?int $actorId,
        string $action,
        string $subjectType,
        int $subjectId,
        array $details = [],
    ): void {
        DB::table('catalogue_audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'details' => AuditRedactor::encode($details),
            'created_at' => now(),
        ]);
    }
}
