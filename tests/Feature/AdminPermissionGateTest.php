<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminPermissionGateTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_members_can_use_their_own_gates_without_inheriting_admin_permissions(): void
    {
        $permission = $this->createAdminPermission('system.role.view');
        $admin = User::factory()->create();
        $admin->givePermissionTo($permission);
        $member = Member::factory()->make(['id' => $admin->id]);
        Gate::define('member.profile', static fn (Member $user): bool => $user->is($member));

        $this->assertTrue($member->can('member.profile'));
        $this->assertFalse($member->can('system.role.view'));
        $this->assertTrue($admin->can('system.role.view'));
    }

    public function test_disabled_admin_permissions_do_not_veto_a_member_gate_with_the_same_name(): void
    {
        $this->createAdminPermission('view-profile', ['is_active' => false]);
        $admin = $this->createSuperAdmin('admin@example.com');
        Gate::define('view-profile', static fn (): bool => true);

        $this->assertFalse($admin->can('view-profile'));
        $this->assertTrue(Member::factory()->make()->can('view-profile'));
    }
}
