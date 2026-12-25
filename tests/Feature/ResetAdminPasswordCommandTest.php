<?php

namespace Tests\Feature;

use App\Console\Commands\ResetAdminPassword;
use App\Models\User;
use App\Support\ApiRouting;
use App\Support\Audit\SecurityActivityRecorder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class ResetAdminPasswordCommandTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_super_administrator_can_recover_access_and_old_tokens_are_rejected(): void
    {
        $other = User::factory()->create();
        $admin = $this->createSuperAdmin('admin@example.com');
        $headers = ['Authorization' => 'Bearer '.$this->adminTokenFor($admin)];
        $this->useTerminal();

        $this->artisan('admin:reset-password', ['email' => $admin->email])
            ->expectsQuestion('New password', 'recovered-password')
            ->expectsQuestion('Confirm new password', 'recovered-password')
            ->assertSuccessful();

        $this->getJson(ApiRouting::path('/admin/auth/me'), $headers)->assertUnauthorized();
        $this->postJson(ApiRouting::path('/admin/auth/refresh'), headers: $headers)->assertUnauthorized();
        $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => $admin->email,
            'password' => 'recovered-password',
        ])->assertOk();

        $this->assertSame(2, $admin->refresh()->auth_version);
        $this->assertSame(1, $other->refresh()->auth_version);
        $this->assertTrue(Hash::check('password', $other->password));
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'security',
            'event' => 'password_reset',
            'subject_id' => $admin->id,
            'subject_type' => $admin->getMorphClass(),
            'properties->command' => 'admin:reset-password',
        ]);
    }

    public function test_audit_failure_rolls_back_the_password_and_authentication_version(): void
    {
        $admin = User::factory()->create();
        $originalHash = $admin->password;
        $this->useTerminal();
        $this->mock(SecurityActivityRecorder::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(new RuntimeException('Audit storage unavailable'));

        try {
            $this->artisan('admin:reset-password', ['email' => $admin->email])
                ->expectsQuestion('New password', 'valid-password')
                ->expectsQuestion('Confirm new password', 'valid-password')
                ->execute();
            $this->fail('An audit failure must abort the password reset.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable', $exception->getMessage());
        }

        $this->assertSame(1, $admin->refresh()->auth_version);
        $this->assertSame($originalHash, $admin->password);
    }

    public function test_hidden_input_preserves_spaces_in_the_password(): void
    {
        $admin = User::factory()->create();
        $tester = new CommandTester($this->useTerminal());
        $password = ' recovered password ';
        $tester->setInputs([$password, $password]);

        $tester->execute(['email' => $admin->email]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringNotContainsString($password, $tester->getDisplay());
        $this->assertTrue(Hash::check($password, $admin->refresh()->password));
    }

    public function test_a_password_that_looks_like_a_hash_is_used_literally(): void
    {
        $admin = User::factory()->create();
        $password = Hash::make('different-password');
        $this->useTerminal();

        $this->artisan('admin:reset-password', ['email' => $admin->email])
            ->expectsQuestion('New password', $password)
            ->expectsQuestion('Confirm new password', $password)
            ->assertSuccessful();

        $this->assertTrue(Hash::check($password, $admin->refresh()->password));
    }

    #[DataProvider('invalidPasswords')]
    public function test_rejected_input_preserves_credentials(string $password, string $confirmation): void
    {
        $admin = User::factory()->create();
        $this->useTerminal();

        $this->artisan('admin:reset-password', ['email' => $admin->email])
            ->expectsQuestion('New password', $password)
            ->expectsQuestion('Confirm new password', $confirmation)
            ->assertFailed();

        $this->assertSame(1, $admin->refresh()->auth_version);
        $this->assertTrue(Hash::check('password', $admin->password));
        $this->assertDatabaseMissing('activity_log', ['event' => 'password_reset']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidPasswords(): array
    {
        return [
            'too short' => ['short', 'short'],
            'mismatch' => ['valid-password', 'different-password'],
        ];
    }

    public function test_unknown_administrator_is_reported(): void
    {
        $this->useTerminal();
        $this->artisan('admin:reset-password', ['email' => 'missing@example.com'])
            ->expectsQuestion('New password', 'valid-password')
            ->expectsQuestion('Confirm new password', 'valid-password')
            ->expectsOutput('Administrator account not found.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_non_interactive_reset_fails_without_changing_credentials(): void
    {
        $admin = User::factory()->create();
        $this->useTerminal();

        $this->artisan('admin:reset-password', ['email' => $admin->email, '--no-interaction' => true])
            ->expectsOutput('Password reset requires interactive input.')
            ->assertFailed();

        $this->assertSame(1, $admin->refresh()->auth_version);
        $this->assertTrue(Hash::check('password', $admin->password));
    }

    public function test_interactive_flag_alone_cannot_reset_a_password_without_a_terminal(): void
    {
        $admin = User::factory()->create();
        $tester = new CommandTester($this->useTerminal(available: false));
        $tester->setInputs(['valid-password', 'valid-password']);

        $exitCode = $tester->execute(['email' => $admin->email], ['interactive' => true]);

        $this->assertSame(ResetAdminPassword::FAILURE, $exitCode);
        $this->assertStringNotContainsString('New password', $tester->getDisplay());
        $this->assertSame(1, $admin->refresh()->auth_version);
        $this->assertTrue(Hash::check('password', $admin->password));
        $this->assertDatabaseMissing('activity_log', ['event' => 'password_reset']);
    }

    private function useTerminal(bool $available = true): ResetAdminPassword
    {
        $registered = Artisan::all()['admin:reset-password'];
        $this->assertInstanceOf(ResetAdminPassword::class, $registered);
        $command = new class($available) extends ResetAdminPassword
        {
            public function __construct(private readonly bool $available)
            {
                parent::__construct();
            }

            protected function isInteractiveTerminal(): bool
            {
                return $this->available;
            }
        };
        $command->setName($registered->getName());
        $command->setDefinition($registered->getDefinition());
        Artisan::registerCommand($command);

        return $command;
    }
}
