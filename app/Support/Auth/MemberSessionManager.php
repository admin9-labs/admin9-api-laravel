<?php

namespace App\Support\Auth;

use App\Models\Member;
use App\Models\MemberAuthSession;
use App\Support\Audit\SecurityActivityRecorder;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Payload;

final class MemberSessionManager
{
    public function __construct(private SecurityActivityRecorder $activityRecorder) {}

    /**
     * @param  array{password: string, email?: string, mobile?: string}  $credentials
     * @return array{token: string, member: Member}|null
     */
    public function login(Member $member, array $credentials): ?array
    {
        return DB::transaction(function () use ($member, $credentials): ?array {
            $member = Member::query()
                ->where(Arr::only($credentials, ['email', 'mobile']))
                ->lockForUpdate()
                ->find($member->getKey());
            $guard = Auth::guard('member');
            if ($member === null || ! $member->is_active || ! $guard->getProvider()->validateCredentials($member, $credentials)) {
                return null;
            }
            $session = MemberAuthSession::query()->forceCreate([
                'member_id' => $member->id,
                'auth_version' => $member->auth_version,
                'expires_at' => now()->addMinutes((int) config('jwt.refresh_ttl')),
            ]);

            return ['token' => $guard->claims(['sid' => $session->id])->login($member), 'member' => $member];
        }, attempts: 3);
    }

    public function sessionId(Payload $payload): string
    {
        $sessionId = $payload->get('sid');
        if (! is_string($sessionId) || ! Str::isUuid($sessionId)) {
            throw new AuthenticationException(guards: ['member']);
        }

        return $sessionId;
    }

    public function validate(Member $member, string $sessionId): void
    {
        if (! $this->activeSession($member, $sessionId)->exists()) {
            throw new AuthenticationException(guards: ['member']);
        }
    }

    /** @return Builder<MemberAuthSession> */
    private function activeSession(Member $member, string $sessionId): Builder
    {
        return MemberAuthSession::query()
            ->whereKey($sessionId)
            ->where('member_id', $member->id)
            ->where('auth_version', $member->auth_version)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now());
    }

    /** @template TResult
     * @param  Closure(Member, MemberAuthSession): TResult  $callback
     * @return TResult
     */
    public function withSession(Member $member, string $sessionId, Closure $callback): mixed
    {
        return DB::transaction(function () use ($member, $sessionId, $callback): mixed {
            $current = Member::query()->lockForUpdate()->findOrFail($member->id);
            if (! $current->is_active || $current->auth_version !== $member->auth_version) {
                throw new AuthenticationException(guards: ['member']);
            }
            $session = $this->activeSession($current, $sessionId)->lockForUpdate()->first();
            if ($session === null || ! $session->expires_at->isFuture()) {
                throw new AuthenticationException(guards: ['member']);
            }

            return $callback($current, $session);
        }, attempts: 3);
    }

    public function refreshed(MemberAuthSession $session): void
    {
        if (config('jwt.refresh_iat')) {
            $session->forceFill(['expires_at' => now()->addMinutes((int) config('jwt.refresh_ttl'))])->save();
        }
    }

    public function logout(Member $member): void
    {
        $guard = Auth::guard('member');
        $this->withSession($member, $this->sessionId($guard->getPayload()), function (Member $member, MemberAuthSession $session): void {
            $session->forceFill(['revoked_at' => now()])->save();
        });
        $guard->logout();
    }

    public function logoutAll(Member $member): void
    {
        DB::transaction(function () use ($member): void {
            $current = Member::query()->lockForUpdate()->findOrFail($member->id);
            $current->increment('auth_version');
            MemberAuthSession::query()->where('member_id', $member->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->activityRecorder->record($current, $current, 'member', 'member_sessions_invalidated');
        }, attempts: 3);
    }
}
