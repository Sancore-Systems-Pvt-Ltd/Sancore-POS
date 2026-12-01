<?php

namespace App\Domain\Catalogue\Services;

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
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
