<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\AuthSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SessionService
{
    public const SESSION_KEY = 'identity_auth_session_id';

    public function start(User $user, Request $request): AuthSession
    {
        $session = AuthSession::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes((int) config('session.lifetime', 120)),
        ]);

        $request->session()->put(self::SESSION_KEY, $session->id);

        return $session;
    }

    public function current(Request $request): ?AuthSession
    {
        $id = $request->session()->get(self::SESSION_KEY);

        return is_string($id) ? AuthSession::query()->find($id) : null;
    }

    public function touch(Request $request): bool
    {
        $session = $this->current($request);
        if ($session === null || $session->revoked_at !== null || $session->expires_at->isPast()) {
            return false;
        }

        $idleMinutes = $this->idleTimeoutMinutes();
        if ($session->last_activity_at !== null && $session->last_activity_at->copy()->addMinutes($idleMinutes)->isPast()) {
            $session->forceFill(['revoked_at' => now()])->save();

            return false;
        }

        $session->forceFill(['last_activity_at' => now()])->save();

        return true;
    }

    public function idleTimeoutMinutes(): int
    {
        $configured = DB::table('business_settings')->where('id', 1)->value('idle_timeout_minutes');

        return max(1, (int) ($configured ?? 15));
    }

    public function revokeCurrent(Request $request, ?int $actorId = null): void
    {
        $session = $this->current($request);
        if ($session !== null && $session->revoked_at === null) {
            $session->forceFill(['revoked_at' => now(), 'revoked_by' => $actorId])->save();
        }
    }

    public function revokeAll(User|int $user, ?int $actorId = null): int
    {
        $userId = $user instanceof User ? $user->id : $user;

        return DB::table('auth_sessions')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_by' => $actorId, 'updated_at' => now()]);
    }
}
