<?php

namespace Tests\Feature;

use App\Actions\Admin\ManageMember;
use App\Models\Member;
use App\Models\User;
use App\Support\ApiRouting;
use App\Support\Audit\SecurityActivityRecorder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminMemberManagementTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    private const PERMISSIONS = [
        'system.member.view',
        'system.member.create',
        'system.member.update',
        'system.member.status',
        'system.member.reset-password',
        'system.member.invalidate-sessions',
    ];

    public function test_admin_can_create_list_filter_search_and_view_members(): void
    {
        $headers = $this->authorizationHeader($this->managerTokenFor(self::PERMISSIONS));

        $created = $this->postJson(ApiRouting::path('/admin/members'), [
            'name' => 'Managed Member',
            'email' => ' managed@example.com ',
            'mobile' => '',
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.name', 'Managed Member')
            ->assertJsonPath('data.email', 'managed@example.com')
            ->assertJsonPath('data.mobile', null)
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.auth_version')
            ->assertHeader('X-Request-Id');

        $memberId = $created->json('data.id');
        $createdActivity = Activity::query()
            ->where('event', 'member_created')
            ->where('subject_id', $memberId)
            ->firstOrFail();
        $this->assertStringNotContainsString('member-password', $createdActivity->properties->toJson());
        Member::factory()->inactive()->create(['name' => 'Other Member']);

        $this->getJson(ApiRouting::path('/admin/members?keyword=Managed&is_active=1&page_size=1'), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $memberId)
            ->assertJsonPath('meta.page_size', 1)
            ->assertJsonPath('meta.total', 1);

        $this->getJson(ApiRouting::path('/admin/members/').$memberId, $headers)
            ->assertOk()
            ->assertJsonStructure(['data' => [
                'id', 'name', 'email', 'mobile', 'is_active', 'last_login_at', 'last_login_ip', 'created_at', 'updated_at',
            ]])
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.auth_version');
    }

    #[DataProvider('storedMemberNames')]
    public function test_both_apis_normalize_missing_member_names_without_rewriting_the_stored_name(?string $name, ?string $expected): void
    {
        $member = Member::factory()->create(['name' => $name]);
        $headers = $this->authorizationHeader($this->managerTokenFor(self::PERMISSIONS));
        $path = ApiRouting::path('/admin/members/').$member->id;

        $this->getJson($path, $headers)->assertOk()
            ->assertJsonStructure(['data' => ['name']])
            ->assertJsonPath('data.name', $expected);
        $this->patchJson($path, ['mobile' => '13812345678'], $headers)->assertOk()
            ->assertJsonPath('data.name', $expected);
        $this->assertSame($name, $member->refresh()->name);

        $token = $this->memberTokenFor($member, 'password');
        $this->getJson(ApiRouting::path('/auth/me'), $this->authorizationHeader($token))->assertOk()
            ->assertJsonStructure(['data' => ['member' => ['name']]])
            ->assertJsonPath('data.member.name', $expected);
    }

    public static function storedMemberNames(): array
    {
        return ['missing' => [null, null], 'empty' => ['', null], 'zero' => ['0', '0']];
    }

    public function test_member_search_treats_sql_wildcards_literally_and_keeps_the_active_filter_grouped(): void
    {
        $matching = Member::factory()->inactive()->create(['name' => 'literal%_\\member']);
        Member::factory()->create(['name' => $matching->name]);
        Member::factory()->inactive()->create(['name' => 'ordinary member']);
        $headers = $this->authorizationHeader($this->managerTokenFor(['system.member.view']));

        foreach (['%', '_', '\\'] as $search) {
            $this->getJson(ApiRouting::adminPath('/members').'?'.http_build_query([
                'keyword' => $search,
                'is_active' => 'false',
            ]), $headers)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $matching->id);
        }
    }

    public function test_member_search_rejects_values_that_the_native_resolver_normalizes_to_empty(): void
    {
        $member = Member::factory()->create(['name' => 'Ada searchable']);
        $headers = $this->authorizationHeader($this->managerTokenFor(['system.member.view']));

        foreach (["\x01", "\x01\u{200D}\x02", ['invalid']] as $search) {
            $this->getJson(ApiRouting::adminPath('/members').'?'.http_build_query(['keyword' => $search]), $headers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('keyword')
                ->assertHeader('X-Request-Id');
        }

        $this->getJson(ApiRouting::adminPath('/members').'?'.http_build_query(['keyword' => "A\u{200D}da"]), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $member->id);

        foreach (['', "\u{200D}"] as $search) {
            $this->getJson(ApiRouting::adminPath('/members').'?'.http_build_query(['keyword' => $search]), $headers)->assertOk();
        }
    }

    public function test_member_timestamps_preserve_their_format_and_null_values(): void
    {
        $headers = $this->authorizationHeader($this->managerTokenFor(['system.member.view']));

        foreach ([
            ['2026-01-02 03:04:05', '2026-02-03 04:05:06'],
            [null, null],
            ['2026-01-02 03:04:05', null],
            [null, '2026-02-03 04:05:06'],
        ] as [$createdAt, $updatedAt]) {
            $member = Member::withoutTimestamps(fn (): Member => Member::factory()->create([
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ]));

            $this->getJson(ApiRouting::adminPath('/members/').$member->id, $headers)
                ->assertOk()
                ->assertJsonStructure(['data' => ['created_at', 'updated_at']])
                ->assertJsonPath('data.created_at', $createdAt)
                ->assertJsonPath('data.updated_at', $updatedAt);
        }
    }

    public function test_member_list_accepts_boolean_query_strings_without_broadening_validation(): void
    {
        $activeMember = Member::factory()->create(['is_active' => true]);
        $inactiveMember = Member::factory()->inactive()->create();
        $headers = $this->authorizationHeader($this->managerTokenFor(['system.member.view']));

        $this->getJson(ApiRouting::path('/admin/members?is_active=true'), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeMember->id);

        $this->getJson(ApiRouting::path('/admin/members?is_active=false'), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inactiveMember->id);

        $this->getJson(ApiRouting::path('/admin/members?is_active=yes'), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');
    }

    public function test_created_international_email_identities_can_log_in_and_cannot_be_used_as_mobile(): void
    {
        $headers = $this->authorizationHeader($this->managerTokenFor(['system.member.create']));

        foreach (['member@例子.中国', '用户@example.com'] as $email) {
            $this->postJson(ApiRouting::path('/admin/members'), [
                'name' => 'International Member',
                'email' => $email,
                'password' => 'member-password',
                'password_confirmation' => 'member-password',
            ], $headers)->assertOk();

            $this->postJson(ApiRouting::path('/auth/login'), [
                'account' => $email,
                'password' => 'member-password',
            ])->assertOk()->assertJsonPath('data.member.email', $email);

            $this->postJson(ApiRouting::path('/admin/members'), [
                'name' => 'Invalid Mobile',
                'mobile' => 'mobile-'.$email,
                'password' => 'member-password',
                'password_confirmation' => 'member-password',
            ], $headers)->assertUnprocessable()->assertJsonValidationErrors('mobile');
        }
    }

    public function test_member_identity_fields_follow_laravel_whitespace_and_empty_string_normalization(): void
    {
        $headers = $this->authorizationHeader($this->managerTokenFor(self::PERMISSIONS));
        $created = $this->postJson(route('admin.members.store'), [
            'name' => ' Alice ',
            'email' => ' alice@example.com ',
            'mobile' => '  ',
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
        ], $headers)->assertOk()->assertJsonPath('data.email', 'alice@example.com')->assertJsonPath('data.mobile', null);

        $this->patchJson(route('admin.members.update', $created->json('data.id')), [
            'email' => ' ',
            'mobile' => ' 13800000001 ',
        ], $headers)->assertOk()->assertJsonPath('data.mobile', '13800000001')->assertJsonPath('data.email', null);
    }

    public function test_member_create_and_update_require_unique_retained_identity(): void
    {
        $existing = Member::factory()->create([
            'email' => 'existing@example.com',
            'mobile' => '13800000001',
        ]);
        $headers = $this->authorizationHeader($this->managerTokenFor(self::PERMISSIONS));

        $this->postJson(ApiRouting::path('/admin/members'), [
            'email' => 'nameless@example.com',
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseMissing(Member::class, ['email' => 'nameless@example.com']);

        $this->postJson(ApiRouting::path('/admin/members'), [
            'name' => 'Missing Identity',
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson(ApiRouting::path('/admin/members'), [
            'name' => 'Blank Identity',
            'email' => '   ',
            'mobile' => "\t",
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson(ApiRouting::path('/admin/members'), [
            'name' => 'Duplicate Identity',
            'email' => $existing->email,
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->patchJson(ApiRouting::path('/admin/members/').$existing->id, [
            'email' => '',
            'mobile' => '',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors(['email', 'mobile']);

        $this->patchJson(ApiRouting::path('/admin/members/').$existing->id, [
            'is_active' => false,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('is_active');

        $this->patchJson(ApiRouting::path('/admin/members/').$existing->id, [
            'name' => '',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_member_identifiers_reject_email_shaped_mobile_and_cross_column_conflicts(): void
    {
        $existing = Member::factory()->create([
            'email' => 'legacy-account',
            'mobile' => 'legacy-mobile@example.com',
        ]);
        $member = Member::factory()->create([
            'email' => 'member@example.com',
            'mobile' => '13800000001',
        ]);
        $headers = $this->authorizationHeader($this->managerTokenFor(self::PERMISSIONS));
        $password = [
            'password' => 'member-password',
            'password_confirmation' => 'member-password',
        ];

        $emailShapedMobile = $this->postJson(ApiRouting::path('/admin/members'), [
            'name' => 'Email Shaped Mobile',
            'mobile' => 'mobile@example.com',
            ...$password,
        ], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mobile')
            ->assertHeader('X-Request-Id');
        $this->assertSame($emailShapedMobile->json('request_id'), $emailShapedMobile->headers->get('X-Request-Id'));

        $this->postJson(ApiRouting::path('/admin/members'), [
            'name' => 'Cross Column Email',
            'email' => $existing->mobile,
            ...$password,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson(ApiRouting::path('/admin/members'), [
            'name' => 'Cross Column Mobile',
            'mobile' => $existing->email,
            ...$password,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('mobile');

        $this->patchJson(ApiRouting::path('/admin/members/').$member->id, [
            'mobile' => 'updated@example.com',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('mobile');

        $this->patchJson(ApiRouting::path('/admin/members/').$member->id, [
            'email' => $existing->mobile,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->patchJson(ApiRouting::path('/admin/members/').$member->id, [
            'mobile' => $existing->email,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('mobile');

        $this->patchJson(ApiRouting::path('/admin/members/').$member->id, [
            'email' => $member->email,
            'mobile' => $member->mobile,
        ], $headers)->assertOk();
        $this->assertSame(1, $member->refresh()->auth_version);
    }

    public function test_security_operations_invalidate_access_and_refresh_tokens_and_status_is_idempotent(): void
    {
        $member = Member::factory()->create(['email' => 'lifecycle@example.com', 'mobile' => null]);
        $adminHeaders = $this->authorizationHeader($this->managerTokenFor(self::PERMISSIONS));

        $memberToken = $this->memberTokenFor($member, 'password');
        $this->patchJson(ApiRouting::path('/admin/members/').$member->id, ['name' => 'Name Only'], $adminHeaders)->assertOk();
        $this->assertSame(1, $member->refresh()->auth_version);
        $this->getJson(ApiRouting::path('/auth/me'), $this->authorizationHeader($memberToken))->assertOk();

        $this->patchJson(ApiRouting::path('/admin/members/').$member->id, ['email' => 'changed@example.com'], $adminHeaders)->assertOk();
        $this->assertSame(2, $member->refresh()->auth_version);
        $this->assertOldMemberTokenIsInvalid($memberToken);

        $memberToken = $this->memberTokenFor($member, 'password');
        $this->putJson(ApiRouting::path('/admin/members/').$member->id.'/status', ['is_active' => false], $adminHeaders)->assertOk()
            ->assertJsonPath('data.id', $member->id)
            ->assertJsonMissingPath('data.member')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.auth_version')
            ->assertJsonPath('data.is_active', false);
        $this->assertSame(3, $member->refresh()->auth_version);
        $this->assertOldMemberTokenIsInvalid($memberToken);
        $this->postJson(ApiRouting::path('/auth/login'), ['account' => $member->email, 'password' => 'password'])->assertUnauthorized();

        $this->putJson(ApiRouting::path('/admin/members/').$member->id.'/status', ['is_active' => true], $adminHeaders)->assertOk();
        $this->assertSame(4, $member->refresh()->auth_version);
        $this->putJson(ApiRouting::path('/admin/members/').$member->id.'/status', ['is_active' => true], $adminHeaders)->assertOk();
        $this->assertSame(4, $member->refresh()->auth_version);
        $this->assertOldMemberTokenIsInvalid($memberToken);

        $memberToken = $this->memberTokenFor($member, 'password');
        $this->putJson(ApiRouting::path('/admin/members/').$member->id.'/password', [
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ], $adminHeaders)->assertOk()
            ->assertJsonPath('data.id', $member->id)
            ->assertJsonMissingPath('data.member')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.auth_version')
            ->assertJsonPath('message', 'password reset');
        $this->assertSame(5, $member->refresh()->auth_version);
        $this->assertTrue(Hash::check('replacement-password', $member->password));
        $this->assertOldMemberTokenIsInvalid($memberToken);
        $this->postJson(ApiRouting::path('/auth/login'), ['account' => $member->email, 'password' => 'password'])->assertUnauthorized();

        $memberToken = $this->memberTokenFor($member, 'replacement-password');
        $this->post(ApiRouting::path('/admin/members/').$member->id.'/invalidate-sessions', [], $adminHeaders)->assertOk()
            ->assertJsonPath('data.id', $member->id)
            ->assertJsonMissingPath('data.member')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.auth_version')
            ->assertJsonPath('message', 'sessions invalidated');
        $this->assertSame(6, $member->refresh()->auth_version);
        $this->assertOldMemberTokenIsInvalid($memberToken);

        $events = Activity::query()
            ->where('subject_type', $member->getMorphClass())
            ->where('subject_id', $member->id)
            ->pluck('event');

        foreach (['member_updated', 'member_status_updated', 'member_password_reset', 'member_sessions_invalidated'] as $event) {
            $this->assertContains($event, $events);
        }

        Activity::query()
            ->where('subject_type', $member->getMorphClass())
            ->where('subject_id', $member->id)
            ->each(function (Activity $activity) use ($member): void {
                $json = $activity->properties->toJson();
                $this->assertStringNotContainsString('replacement-password', $json);
                $this->assertStringNotContainsString($member->password, $json);
            });
    }

    public function test_locked_update_rechecks_identity_against_the_latest_member_state(): void
    {
        $member = Member::factory()->create([
            'email' => 'concurrent@example.com',
            'mobile' => '13800000001',
        ]);
        $staleMember = Member::query()->findOrFail($member->id);
        $actor = User::factory()->create();
        $manageMember = $this->app->make(ManageMember::class);

        $manageMember->update($member, ['email' => null], $actor);

        try {
            $manageMember->update($staleMember, ['mobile' => null], $actor);
            $this->fail('The locked update must reject removal of the final member identity.');
        } catch (ValidationException $exception) {
            $this->assertSame([
                'email' => ['An email address or mobile number is required.'],
                'mobile' => ['An email address or mobile number is required.'],
            ], $exception->errors());
        }

        $member->refresh();
        $this->assertNull($member->email);
        $this->assertSame('13800000001', $member->mobile);
        $this->assertSame(2, $member->auth_version);
    }

    public function test_database_identity_conflicts_are_translated_to_field_validation_errors(): void
    {
        $existing = Member::factory()->create();
        $member = Member::factory()->create();
        $actor = User::factory()->create();
        $manageMember = $this->app->make(ManageMember::class);

        try {
            $manageMember->create([
                'name' => 'Duplicate Email',
                'email' => $existing->email,
                'password' => 'member-password',
            ], $actor);
            $this->fail('Duplicate email should be translated to a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        try {
            $manageMember->update($member, ['mobile' => $existing->mobile], $actor);
            $this->fail('Duplicate mobile should be translated to a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mobile', $exception->errors());
        }
    }

    public function test_member_creation_and_status_changes_roll_back_when_audit_fails(): void
    {
        $member = Member::factory()->create();
        $actor = User::factory()->create();
        $this->mock(SecurityActivityRecorder::class)
            ->shouldReceive('record')
            ->twice()
            ->andThrow(new RuntimeException('Audit storage unavailable'));
        $manageMember = $this->app->make(ManageMember::class);

        try {
            $manageMember->create([
                'name' => 'Rolled Back Member',
                'email' => 'audit-rollback@example.com',
                'password' => 'member-password',
            ], $actor);
            $this->fail('An audit failure must abort member creation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable', $exception->getMessage());
        }

        $this->assertDatabaseMissing('members', ['email' => 'audit-rollback@example.com']);

        try {
            $manageMember->updateStatus($member, false, $actor);
            $this->fail('An audit failure must abort the member status change.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable', $exception->getMessage());
        }

        $this->assertTrue($member->refresh()->is_active);
        $this->assertSame(1, $member->auth_version);
    }

    public function test_each_member_operation_requires_its_exact_permission_and_destroy_is_absent(): void
    {
        $member = Member::factory()->create();
        $user = User::factory()->create();
        $headers = $this->authorizationHeader($this->adminTokenFor($user));
        $cases = [
            ['GET', ApiRouting::path('/admin/members'), [], 'system.member.create'],
            ['POST', ApiRouting::path('/admin/members'), [], 'system.member.view'],
            ['GET', ApiRouting::path('/admin/members/').$member->id, [], 'system.member.create'],
            ['PATCH', ApiRouting::path('/admin/members/').$member->id, [], 'system.member.status'],
            ['PUT', ApiRouting::path('/admin/members/').$member->id.'/status', [], 'system.member.update'],
            ['PUT', ApiRouting::path('/admin/members/').$member->id.'/password', [], 'system.member.status'],
            ['POST', ApiRouting::path('/admin/members/').$member->id.'/invalidate-sessions', [], 'system.member.reset-password'],
        ];

        foreach ($cases as [$method, $uri, $payload, $wrongPermission]) {
            $user->syncPermissions([$this->createPermission($wrongPermission)]);
            $this->json($method, $uri, $payload, $headers)->assertForbidden();
        }

        $this->assertNull(Route::getRoutes()->getByName('admin.members.destroy'));
    }

    public function test_invalidate_sessions_distinguishes_query_parameters_from_raw_request_bodies(): void
    {
        $headers = $this->authorizationHeader($this->managerTokenFor(['system.member.invalidate-sessions']));
        $withoutBody = Member::factory()->create();
        $withQuery = Member::factory()->create();

        $this->post(ApiRouting::path('/admin/members/').$withoutBody->id.'/invalidate-sessions', [], $headers)
            ->assertOk();
        $this->post(ApiRouting::path('/admin/members/').$withQuery->id.'/invalidate-sessions?reason=audit', [], $headers)
            ->assertOk();

        foreach (['{}', '[]'] as $body) {
            $member = Member::factory()->create();
            $server = $this->transformHeadersToServerVars(array_merge($headers, [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ]));
            $response = $this->call(
                'POST',
                ApiRouting::path('/admin/members/').$member->id.'/invalidate-sessions',
                server: $server,
                content: $body,
            )->assertUnprocessable()->assertJsonValidationErrors('body')->assertHeader('X-Request-Id');

            $this->assertSame($response->json('request_id'), $response->headers->get('X-Request-Id'));
            $this->assertSame(1, $member->refresh()->auth_version);
        }
    }

    /**
     * @return array{Authorization: string}
     */
    private function authorizationHeader(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function memberTokenFor(Member $member, string $password): string
    {
        static $loginSequence = 1;
        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '10.10.0.'.$loginSequence++,
        ])->postJson(ApiRouting::path('/auth/login'), [
            'account' => $member->email ?? $member->mobile,
            'password' => $password,
        ])->assertOk();
        $token = $response->json('data.access_token');
        $this->assertIsString($token);

        return $token;
    }

    private function assertOldMemberTokenIsInvalid(string $token): void
    {
        $headers = $this->authorizationHeader($token);
        $this->getJson(ApiRouting::path('/auth/me'), $headers)->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/refresh'), headers: $headers)->assertUnauthorized();
    }
}
