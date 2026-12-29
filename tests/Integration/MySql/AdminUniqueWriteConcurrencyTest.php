<?php

namespace Tests\Integration\MySql;

use App\Models\Menu;
use App\Models\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\Support\MySqlConcurrencyDatabaseGuard;
use Tests\Support\RunsConcurrentMySqlRequests;
use Tests\TestCase;

#[Group('mysql-concurrency')]
class AdminUniqueWriteConcurrencyTest extends TestCase
{
    use InteractsWithAdminRbac, RunsConcurrentMySqlRequests;

    protected function setUp(): void
    {
        parent::setUp();

        MySqlConcurrencyDatabaseGuard::assertSafe();
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    #[TestWith(['user', 'email', ['email' => 'concurrent@example.com', 'name' => 'Concurrent', 'password' => 'test-password']])]
    #[TestWith(['menu', 'code', ['code' => 'concurrent.menu', 'name' => 'Concurrent', 'type' => Menu::TYPE_DIRECTORY]])]
    #[TestWith(['role', 'name', ['name' => 'concurrent-role']])]
    #[TestWith(['permission', 'name', ['name' => 'concurrent.action']])]
    public function test_concurrent_creation_and_update_return_422_when_another_transaction_claims_the_key(
        string $resource,
        string $field,
        array $create,
    ): void {
        $token = $this->managerTokenFor(["system.{$resource}.create", "system.{$resource}.update"]);
        $target = match ($resource) {
            'user' => User::factory()->create(),
            'menu' => Menu::factory()->directory()->create(),
            'role' => Role::findOrCreate('original', 'admin'),
            'permission' => $this->createPermission('original.action'),
        };
        $path = "/admin/{$resource}s";
        $value = $create[$field];
        $payload = [$field => $value];
        if ($target instanceof Menu || $target instanceof Role) {
            $original = $this->createPermission('original.grant');
            $target->permissions()->attach($original);
            $payload['permission_ids'] = [$this->createPermission('replacement.grant')->id];
            $create['permission_ids'] = $payload['permission_ids'];
        }
        $before = $target->refresh()->getAttributes();
        $auditCount = Activity::query()->count();

        // The uncommitted key is invisible to both validation queries. Release it only after both workers block.
        $winner = $target->replicate()->fill([$field => $value]);
        $results = $this->raceRequests($target, [
            ['method' => 'POST', 'path' => $path, 'payload' => $create, 'token' => $token],
            ['method' => 'PATCH', 'path' => $path.'/'.$target->id, 'payload' => $payload, 'token' => $token],
        ], fn () => $winner->saveQuietly());

        foreach ($results as $result) {
            $this->assertSame(422, $result['status']);
            $this->assertSame([$field => [__('validation.unique', ['attribute' => $field])]], $result['body']['errors']);
        }
        $this->assertModelExists($winner);
        $this->assertSame(1, $target->newQuery()->where($field, $value)->count());
        $this->assertSame($before, $target->refresh()->getAttributes());
        $this->assertSame($auditCount, Activity::query()->count());
        if (isset($original)) {
            $this->assertSame([$original->id], $target->permissions()->allRelatedIds()->all());
            $this->assertFalse($winner->permissions()->exists());
        }
    }
}
