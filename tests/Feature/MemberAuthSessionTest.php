<?php

namespace Tests\Feature;

use App\Actions\Admin\ManageMember;
use App\Models\Member;
use App\Models\MemberAuthSession;
use App\Models\MemberTokenRefresh;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPOpenSourceSaver\JWTAuth\JWT;
use PHPOpenSourceSaver\JWTAuth\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class MemberAuthSessionTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('refreshIssuedAtProvider')]
    public function test_login_issues_a_session_and_refresh_preserves_its_sid(bool $refreshIssuedAt): void
    {
        config(['jwt.refresh_iat' => $refreshIssuedAt]);
        $this->freezeTime();
        $member = Member::factory()->create();
        $token = $this->login($member);
        $claims = $this->claims($token);
        $session = MemberAuthSession::query()->sole();
        $this->assertSame($session->id, $claims['sid']);
        $this->assertSame($member->id, $session->member_id);
        $this->travel(10)->minutes();
        $response = $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($token))->assertOk();
        $refreshed = $response->json('data.access_token');
        $replacement = $this->claims($refreshed);
        $issuedAt = $refreshIssuedAt ? now()->timestamp : $claims['iat'];
        $this->assertSame($claims['sid'], $replacement['sid']);
        $this->assertSame($issuedAt, $replacement['iat']);
        $this->assertSame($issuedAt + 60 * (int) config('jwt.refresh_ttl'), $session->refresh()->expires_at->timestamp);
        $response->assertJsonPath('data.expires_in', $replacement['exp'] - now()->timestamp);
        $this->assertSame(1, MemberAuthSession::query()->count());
        $this->getJson(ApiRouting::path('/auth/me'), $this->headers($refreshed))->assertOk();
    }

    public static function refreshIssuedAtProvider(): array
    {
        return ['fixed lifetime' => [false], 'sliding lifetime' => [true]];
    }

    public function test_logout_revokes_only_the_current_session_including_its_replacement(): void
    {
        $member = Member::factory()->create();
        $first = $this->login($member);
        $second = $this->login($member);
        $replacement = $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($first))->assertOk()->json('data.access_token');
        $this->postJson(ApiRouting::path('/auth/logout'), headers: $this->headers($replacement))->assertOk();
        $this->getJson(ApiRouting::path('/auth/me'), $this->headers($replacement))->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($replacement))->assertUnauthorized();
        $this->getJson(ApiRouting::path('/auth/me'), $this->headers($second))->assertOk();
        $this->assertNotNull(MemberAuthSession::query()->findOrFail($this->claims($first, false)['sid'])->revoked_at);
    }

    public function test_logout_all_invalidates_all_active_sessions(): void
    {
        $member = Member::factory()->create();
        $first = $this->login($member);
        $second = $this->login($member);
        $this->deleteJson(ApiRouting::path('/auth/sessions'), headers: $this->headers($first))->assertOk();
        foreach ([$first, $second] as $token) {
            $this->getJson(ApiRouting::path('/auth/me'), $this->headers($token))->assertUnauthorized();
            $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($token))->assertUnauthorized();
        }
        $this->assertSame(2, $member->refresh()->auth_version);
        $this->assertSame(0, MemberAuthSession::query()->whereNull('revoked_at')->count());
        $audit = Activity::query()->where('event', 'member_sessions_invalidated')->sole();
        $this->assertSame($member->id, $audit->subject_id);
        $this->assertSame($member->id, $audit->causer_id);
        $this->assertSame('member', $audit->properties['guard']);
    }

    #[DataProvider('unavailableSessionProvider')]
    public function test_unavailable_sessions_cannot_access_or_refresh(string $state): void
    {
        $this->freezeTime();
        $member = Member::factory()->create();
        $token = $this->login($member);
        $session = MemberAuthSession::query()->sole();
        $session->forceFill(match ($state) {
            'revoked' => ['revoked_at' => now()],
            'expired' => ['expires_at' => now()->subSecond()],
            'foreign' => ['member_id' => Member::factory()->create()->id],
            'stale version' => ['auth_version' => $member->auth_version + 1],
        })->save();
        $this->getJson(ApiRouting::path('/auth/me'), $this->headers($token))->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($token))->assertUnauthorized();
    }

    public static function unavailableSessionProvider(): array
    {
        return [['revoked'], ['expired'], ['foreign'], ['stale version']];
    }

    public function test_tokens_without_sid_return_401_without_creating_a_session_or_changing_credentials(): void
    {
        $member = Member::factory()->create();
        $token = Auth::guard('member')->login($member);
        $headers = $this->headers($token);
        $this->assertArrayNotHasKey('sid', $this->claims($token));

        $this->getJson(ApiRouting::path('/auth/me'), $headers)->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/refresh'), headers: $headers)->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/logout'), headers: $headers)->assertUnauthorized();
        $this->deleteJson(ApiRouting::path('/auth/sessions'), headers: $headers)->assertUnauthorized();
        $this->putJson(ApiRouting::path('/auth/password'), [
            'current_password' => 'password', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password',
        ], $headers)->assertUnauthorized();

        $this->assertDatabaseCount(MemberAuthSession::class, 0);
        $this->assertDatabaseCount(MemberTokenRefresh::class, 0);
        $this->assertSame($member->auth_version, $member->fresh()->auth_version);
    }

    #[DataProvider('malformedSidProvider')]
    public function test_malformed_or_unknown_sid_returns_401_without_creating_a_session(mixed $sid): void
    {
        $member = Member::factory()->create();
        $token = Auth::guard('member')->claims(['sid' => $sid])->login($member);
        $this->getJson(ApiRouting::path('/auth/me'), $this->headers($token))->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($token))->assertUnauthorized();
        $this->assertDatabaseCount(MemberAuthSession::class, 0);
        $this->assertDatabaseCount(MemberTokenRefresh::class, 0);
    }

    public static function malformedSidProvider(): array
    {
        return [['invalid'], [null], [123], [''], ['c0acb758-06db-4aba-a491-07af143f04ef']];
    }

    public function test_admin_invalidation_rejects_a_member_session_token(): void
    {
        $member = Member::factory()->create();
        $token = $this->login($member);
        app(ManageMember::class)->invalidateSessions($member, User::factory()->create());
        $this->getJson(ApiRouting::path('/auth/me'), $this->headers($token))->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($token))->assertUnauthorized();
    }

    public function test_password_change_invalidates_every_session(): void
    {
        $member = Member::factory()->create();
        $first = $this->login($member);
        $second = $this->login($member);
        $this->putJson(ApiRouting::path('/auth/password'), [
            'current_password' => 'password', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password',
        ], $this->headers($first))->assertOk();
        foreach ([$first, $second] as $token) {
            $this->getJson(ApiRouting::path('/auth/me'), $this->headers($token))->assertUnauthorized();
            $this->postJson(ApiRouting::path('/auth/refresh'), headers: $this->headers($token))->assertUnauthorized();
        }
    }

    public function test_admin_tokens_do_not_require_a_member_session(): void
    {
        $token = Auth::guard('admin')->login(User::factory()->create());
        $this->getJson(ApiRouting::path('/admin/auth/me'), $this->headers($token))->assertOk();
        $this->assertSame(0, MemberAuthSession::query()->count());
    }

    public function test_pruning_removes_inactive_sessions_and_keeps_active_sessions(): void
    {
        $this->freezeTime();
        $active = MemberAuthSession::factory()->create();
        $revoked = MemberAuthSession::factory()->create(['revoked_at' => now()]);
        $expired = MemberAuthSession::factory()->create(['expires_at' => now()->subSecond()]);
        $this->artisan('model:prune', ['--model' => [MemberAuthSession::class]])->assertSuccessful();
        $this->assertModelExists($active);
        $this->assertModelMissing($revoked);
        $this->assertModelMissing($expired);
    }

    private function login(Member $member): string
    {
        return $this->postJson(ApiRouting::path('/auth/login'), [
            'account' => $member->email, 'password' => 'password',
        ])->assertOk()->json('data.access_token');
    }

    private function claims(string $token, bool $checkBlacklist = true): array
    {
        return app(JWT::class)->manager()->decode(new Token($token), $checkBlacklist)->toArray();
    }

    private function headers(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }
}
