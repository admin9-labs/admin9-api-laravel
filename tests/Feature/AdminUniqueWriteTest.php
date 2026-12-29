<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Menu;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminUniqueWriteTest extends TestCase
{
    use InteractsWithAdminRbac, LazilyRefreshDatabase;

    #[DataProvider('writes')]
    public function test_key_taken_after_validation_returns_the_same_422_as_an_existing_duplicate(
        string $method,
        string $resource,
        string $field,
        string $value,
    ): void {
        $token = $this->managerTokenFor(['system.'.$resource.($method === 'POST' ? '.create' : '.update')]);
        $target = match ($resource) {
            'user' => User::factory()->create(),
            'menu' => Menu::factory()->directory()->create(),
            'role' => Role::findOrCreate('original', 'admin'),
            'permission' => $this->createPermission('original.action'),
        };
        $payload = [$field => $value];
        if ($method === 'POST') {
            $payload += match ($resource) {
                'user' => ['name' => 'Concurrent', 'password' => 'test-password'],
                'menu' => ['name' => 'Concurrent', 'type' => Menu::TYPE_DIRECTORY],
                default => [],
            };
        }
        if ($target instanceof Menu || $target instanceof Role) {
            $original = $this->createPermission('original.grant');
            $target->permissions()->attach($original);
            $payload['permission_ids'] = [$this->createPermission('replacement.grant')->id];
        }
        $url = $method === 'POST'
            ? route("admin.{$resource}s.store")
            : route("admin.{$resource}s.update", $target);
        $before = $target->refresh()->getAttributes();
        $auditCount = Activity::query()->count();

        $winner = $target->replicate()->fill([$field => $value]);
        DB::listen(static function (QueryExecuted $query) use ($winner, $value): void {
            if (! $winner->exists && str_contains($query->sql, 'count(*)') && in_array($value, $query->bindings, true)) {
                $winner->saveQuietly();
            }
        });

        $race = $this->withToken($token)->json($method, $url, $payload);
        $this->assertModelExists($winner);
        $race->assertUnprocessable()->assertJsonValidationErrors($field);
        $duplicate = $this->json($method, $url, $payload)->assertUnprocessable();
        $this->assertSame($duplicate->json('errors'), $race->json('errors'));
        $this->assertSame(1, $target->newQuery()->where($field, $value)->count());
        $this->assertSame($before, $target->refresh()->getAttributes());
        $this->assertSame($auditCount, Activity::query()->count());
        if (isset($original)) {
            $this->assertSame([$original->id], $target->permissions()->allRelatedIds()->all());
            $this->assertFalse($winner->permissions()->exists());
        }
    }

    public static function writes(): iterable
    {
        foreach (['POST', 'PATCH'] as $method) {
            yield "{$method} users" => [$method, 'user', 'email', 'concurrent@example.com'];
            yield "{$method} menus" => [$method, 'menu', 'code', 'concurrent.menu'];
            yield "{$method} roles" => [$method, 'role', 'name', 'concurrent-role'];
            yield "{$method} permissions" => [$method, 'permission', 'name', 'concurrent.action'];
        }
    }

    public function test_an_unrelated_menu_key_collision_is_reported_as_500(): void
    {
        $token = $this->managerTokenFor(['system.menu.create']);
        Menu::factory()->directory()->create(['seed_key' => 'original']);
        Menu::creating(static function (Menu $menu): void {
            $menu->seed_key = 'original';
        });
        Exceptions::fake();

        $this->withToken($token)->postJson(route('admin.menus.store'), [
            'name' => 'Concurrent', 'type' => Menu::TYPE_DIRECTORY, 'code' => 'unused.code',
        ])->assertInternalServerError();

        Exceptions::assertReported(UniqueConstraintViolationException::class);
        $this->assertDatabaseMissing('menus', ['code' => 'unused.code']);
    }

    #[TestWith([Member::class, 'available@example.com'])]
    #[TestWith([User::class, 'other@example.com'])]
    public function test_unrelated_email_collision_during_audit_rolls_back_and_returns_500(string $model, string $email): void
    {
        $token = $this->managerTokenFor(['system.user.create']);
        $model::factory()->create(['email' => $email]);
        $auditCount = Activity::query()->count();
        Activity::creating(static function () use ($model, $email): void {
            $model::factory()->create(['email' => $email]);
        });
        Exceptions::fake();

        $this->withToken($token)->postJson(route('admin.users.store'), [
            'name' => 'Concurrent', 'email' => 'available@example.com', 'password' => 'test-password',
        ])->assertInternalServerError();

        Exceptions::assertReported(UniqueConstraintViolationException::class);
        $this->assertDatabaseMissing('users', ['email' => 'available@example.com']);
        $this->assertSame($auditCount, Activity::query()->count());
    }

    #[TestWith(['POST', 'available@example.com'])]
    #[TestWith(['PATCH', 'available@example.com'])]
    #[TestWith(['POST', 'other@example.com'])]
    #[TestWith(['PATCH', 'other@example.com'])]
    public function test_audit_collisions_after_a_successful_user_write_roll_back_and_return_500(
        string $method,
        string $conflictingEmail,
    ): void {
        $token = $this->managerTokenFor(['system.user.create', 'system.user.update']);
        $target = User::factory()->create();
        User::factory()->create(['email' => 'other@example.com']);
        $before = $target->refresh()->getAttributes();
        $auditCount = Activity::query()->count();
        Activity::creating(static function () use ($conflictingEmail): void {
            User::factory()->create(['name' => 'available@example.com', 'email' => $conflictingEmail]);
        });
        Exceptions::fake();

        $this->withToken($token);
        $response = $method === 'POST'
            ? $this->postJson(route('admin.users.store'), [
                'name' => 'Concurrent', 'email' => 'available@example.com', 'password' => 'test-password',
            ])
            : $this->patchJson(route('admin.users.update', $target), ['email' => 'available@example.com']);

        $response->assertInternalServerError();
        Exceptions::assertReported(UniqueConstraintViolationException::class);
        $this->assertDatabaseMissing('users', ['email' => 'available@example.com']);
        $this->assertSame($before, $target->refresh()->getAttributes());
        $this->assertSame($auditCount, Activity::query()->count());
    }
}
