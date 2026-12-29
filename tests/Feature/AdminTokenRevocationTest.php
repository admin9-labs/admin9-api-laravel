<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminTokenRevocationTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('revocationFailures')]
    public function test_returns_503_without_success_or_replacement_until_revocation_is_confirmed(string $action, string $failure): void
    {
        $this->failNextRevocation($failure);
        $user = User::factory()->create();
        $token = $this->postJson(ApiRouting::adminPath('/auth/login'), [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk()->json('data.access_token');
        $headers = ['Authorization' => 'Bearer '.$token];
        $uri = ApiRouting::adminPath('/auth/'.$action);
        $success = ['guard' => 'admin', 'event' => $action, 'successful' => true];

        $this->postJson($uri, headers: $headers)
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '1')
            ->assertJsonPath('code', 503)
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('data.access_token');
        $this->assertDatabaseMissing(LoginLog::class, $success);

        if ($failure !== 'readback') {
            $this->getJson(ApiRouting::adminPath('/auth/me'), $headers)->assertOk();
            $retry = $this->postJson($uri, headers: $headers)->assertOk();
            $this->assertDatabaseHas(LoginLog::class, $success);
            if ($action === 'refresh') {
                $this->getJson(ApiRouting::adminPath('/auth/me'), [
                    'Authorization' => 'Bearer '.$retry->json('data.access_token'),
                ])->assertOk()->assertJsonPath('data.user.id', $user->id);
            }
        }

        $this->getJson(ApiRouting::adminPath('/auth/me'), $headers)->assertUnauthorized();
        $this->postJson(ApiRouting::adminPath('/auth/refresh'), headers: $headers)->assertUnauthorized();
    }

    public static function revocationFailures(): array
    {
        return [
            'logout silent failure' => ['logout', 'silent'],
            'logout exception' => ['logout', 'exception'],
            'logout readback failure' => ['logout', 'readback'],
            'refresh silent failure' => ['refresh', 'silent'],
            'refresh exception' => ['refresh', 'exception'],
            'refresh readback failure' => ['refresh', 'readback'],
        ];
    }

    private function failNextRevocation(string $failure): void
    {
        $store = new class($failure) extends ArrayStore
        {
            private ?string $failedReadKey = null;

            public function __construct(private ?string $failure)
            {
                parent::__construct();
            }

            public function put(mixed $key, mixed $value, mixed $seconds): bool
            {
                if ($this->failure !== null && is_array($value) && array_key_exists('valid_until', $value)) {
                    $failure = $this->failure;
                    $this->failure = null;
                    if ($failure === 'exception') {
                        throw new RuntimeException('Blacklist storage unavailable.');
                    }
                    if ($failure === 'silent') {
                        return false;
                    }

                    $this->failedReadKey = $key;
                }

                return parent::put($key, $value, $seconds);
            }

            public function get(mixed $key): mixed
            {
                if ($key === $this->failedReadKey) {
                    $this->failedReadKey = null;
                    throw new RuntimeException('Could not verify the blacklist entry.');
                }

                return parent::get($key);
            }
        };

        Cache::getFacadeRoot()->extend('fail-once', fn (): Repository => new Repository($store));
        config(['cache.default' => 'fail-once', 'cache.stores.fail-once' => ['driver' => 'fail-once']]);
        $this->app->forgetInstance('cache.store');
    }
}
