<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileDirectory;
use App\Models\Member;
use App\Models\MemberAuthSession;
use App\Models\MemberTokenRefresh;
use App\Models\Permission;
use App\Support\ApiRouting;
use Database\Seeders\AdminRbacSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class IntegratedFeatureMigrationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    public function test_file_update_permission_is_seeded_once_with_the_menu_and_role_grants(): void
    {
        $this->assertDatabaseMissing('permissions', ['name' => 'system.file.update']);
        $this->seed(AdminRbacSeeder::class);
        $this->seed(AdminRbacSeeder::class);

        $permission = Permission::query()->where('name', 'system.file.update')->sole();
        $this->assertSame('system.files.update', $permission->menus()->sole()->code);
        $this->assertTrue(Role::findByName('system-admin', 'admin')->hasPermissionTo($permission));
    }

    public function test_reseeding_preserves_custom_file_grants_and_revocations(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $permission = Permission::query()->where('name', 'system.file.update')->sole();
        $permission->update(['display_name' => 'Custom move permission']);
        $customRole = Role::findOrCreate('custom-files', 'admin');
        $customRole->givePermissionTo($permission);
        $systemRole = Role::findByName('system-admin', 'admin');
        $systemRole->revokePermissionTo($permission);

        $this->seed(AdminRbacSeeder::class);

        $this->assertSame('Custom move permission', $permission->refresh()->display_name);
        $this->assertTrue($customRole->refresh()->hasPermissionTo($permission));
        $this->assertFalse($systemRole->refresh()->hasPermissionTo($permission));
    }

    public function test_fresh_install_supports_unassigned_and_grouped_files_and_rolls_back_in_dependency_order(): void
    {
        $file = File::factory()->create();
        $this->assertNull($file->refresh()->directory_id);
        $directory = FileDirectory::factory()->create();
        $file->directory()->associate($directory)->save();
        $this->assertTrue($file->refresh()->directory->is($directory));

        $this->artisan('migrate:rollback', ['--force' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('files'));
        $this->assertFalse(Schema::hasTable('file_directories'));
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertDatabaseCount('file_directories', 0);
    }

    public function test_session_schema_upgrade_preserves_members_and_requires_a_new_login_for_tokens_without_sid(): void
    {
        $member = Member::factory()->create();
        $legacy = Auth::guard('member')->login($member);
        $sessions = require database_path('migrations/2026_10_02_075246_create_member_auth_sessions_table.php');
        $refreshes = require database_path('migrations/2026_10_02_081636_create_member_token_refreshes_table.php');

        $refreshes->down();
        $sessions->down();
        $this->assertModelExists($member);
        $sessions->up();
        $refreshes->up();

        $this->getJson(ApiRouting::path('/auth/me'), ['Authorization' => 'Bearer '.$legacy])->assertUnauthorized();
        $this->postJson(ApiRouting::path('/auth/refresh'), headers: ['Authorization' => 'Bearer '.$legacy])->assertUnauthorized();
        $this->assertDatabaseCount(MemberAuthSession::class, 0);
        $this->assertDatabaseCount(MemberTokenRefresh::class, 0);
        $this->postJson(ApiRouting::path('/auth/login'), ['account' => $member->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.member.id', $member->id);
        $this->assertSame($member->id, MemberAuthSession::query()->sole()->member_id);
    }
}
