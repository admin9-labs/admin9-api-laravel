<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\Member;
use App\Models\MemberAuthSession;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginConsistencyTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('accountChanges')]
    public function test_login_returns_401_if_credentials_no_longer_match_the_original_active_account(string $guard, string $change): void
    {
        $account = $guard === 'admin' ? User::factory()->create() : Member::factory()->create();
        $identifier = $change === 'mobile' ? $account->mobile : $account->email;
        $changed = false;
        $account::retrieved(function (User|Member $candidate) use ($account, $change, $identifier, &$changed): void {
            if ($changed || ! $candidate->is($account)) {
                return;
            }
            $changed = true;

            $changes = match ($change) {
                'disabled' => ['is_active' => false],
                'password' => ['password' => 'changed-password'],
                'mobile' => ['mobile' => '18900000000', 'auth_version' => 2],
                'email', 'reassigned' => ['email' => 'changed@example.com', 'auth_version' => 2],
            };
            $account->forceFill($changes)->save();
            if ($change === 'reassigned') {
                $account::factory()->create(['email' => $identifier]);
            }
        });

        $response = $this->postJson($guard === 'admin' ? ApiRouting::adminPath('/auth/login') : ApiRouting::path('/auth/login'), [
            $guard === 'admin' ? 'email' : 'account' => $identifier,
            'password' => 'password',
        ]);

        $response->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid credentials')
            ->assertJsonMissingPath('data.access_token');
        $this->assertTrue($changed);
        $this->assertNull($account->refresh()->last_login_at);
        $this->assertDatabaseCount(MemberAuthSession::class, 0);
        $this->assertDatabaseMissing(LoginLog::class, ['guard' => $guard, 'event' => 'login', 'successful' => true]);
        $this->assertDatabaseHas(LoginLog::class, [
            'guard' => $guard, 'account' => $identifier, 'event' => 'login', 'successful' => false,
        ]);
    }

    public static function accountChanges(): array
    {
        return [
            'member changed email' => ['member', 'email'],
            'member changed mobile' => ['member', 'mobile'],
            'member email reassigned' => ['member', 'reassigned'],
            'member disabled' => ['member', 'disabled'],
            'member changed password' => ['member', 'password'],
            'admin changed email' => ['admin', 'email'],
            'admin email reassigned' => ['admin', 'reassigned'],
            'admin disabled' => ['admin', 'disabled'],
            'admin changed password' => ['admin', 'password'],
        ];
    }
}
