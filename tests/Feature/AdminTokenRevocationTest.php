<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\Member;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use PHPOpenSourceSaver\JWTAuth\JWT;
use PHPOpenSourceSaver\JWTAuth\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminTokenRevocationTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('revocationFailures')]
    public function test_returns_503_without_success_or_replacement_until_revocation_is_confirmed(string $action, string $failure): void
    {
        $store = $this->failNextRevocation($failure);
        $user = User::factory()->create();
        $token = $this->postJson(ApiRouting::adminPath('/auth/login'), [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk()->json('data.access_token');
        $store->tokenKey = app(JWT::class)->manager()->decode(new Token($token), false)->get('jti');
        $headers = ['Authorization' => 'Bearer '.$token, 'Origin' => 'https://admin.example.test'];
        $uri = ApiRouting::adminPath('/auth/'.$action);
        $success = ['guard' => 'admin', 'event' => $action, 'successful' => true];

        $this->postJson($uri, headers: $headers)
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '1')
            ->assertHeader('Access-Control-Expose-Headers', 'Retry-After')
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
            'logout first read' => ['logout', 'read1'],
            'logout second read' => ['logout', 'read2'],
            'refresh first read' => ['refresh', 'read1'],
            'refresh second read' => ['refresh', 'read2'],
            'logout silent failure' => ['logout', 'silent'],
            'logout exception' => ['logout', 'exception'],
            'logout readback failure' => ['logout', 'readback'],
            'refresh silent failure' => ['refresh', 'silent'],
            'refresh exception' => ['refresh', 'exception'],
            'refresh readback failure' => ['refresh', 'readback'],
        ];
    }

    public function test_blacklist_failure_on_profile_requests_keeps_the_existing_error_contract(): void
    {
        $store = $this->failNextRevocation('read1');
        $user = User::factory()->create();
        $token = $this->postJson(route('admin.auth.login'), [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk()->json('data.access_token');

        $store->tokenKey = app(JWT::class)->manager()->decode(new Token($token), false)->get('jti');
        $this->withToken($token)->getJson(route('admin.auth.me'))
            ->assertInternalServerError()->assertHeaderMissing('Retry-After');
    }

    public function test_member_refresh_blacklist_read_failure_is_retryable_without_success_logging(): void
    {
        $store = $this->failNextRevocation('read1');
        $member = Member::factory()->create();
        $token = $this->postJson(route('member.auth.login'), [
            'account' => $member->email, 'password' => 'password',
        ])->assertOk()->json('data.access_token');

        $store->tokenKey = app(JWT::class)->manager()->decode(new Token($token), false)->get('jti');
        $this->withToken($token)->postJson(route('member.auth.refresh'))
            ->assertServiceUnavailable()->assertHeader('Retry-After', '1')->assertJsonMissingPath('data.access_token');
        $this->assertDatabaseMissing(LoginLog::class, ['guard' => 'member', 'event' => 'refresh', 'successful' => true]);
        $this->withToken($token)->postJson(route('member.auth.refresh'))->assertOk();
    }

    public function test_unrelated_logout_exceptions_are_not_reported_as_blacklist_outages(): void
    {
        $user = User::factory()->create();
        $token = $this->postJson(route('admin.auth.login'), [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk()->json('data.access_token');

        Event::listen(Logout::class, static fn () => throw new RuntimeException('Unrelated listener error.'));
        $this->withToken($token)->postJson(route('admin.auth.logout'))
            ->assertInternalServerError()->assertHeaderMissing('Retry-After');
        $this->assertDatabaseMissing(LoginLog::class, ['guard' => 'admin', 'event' => 'logout', 'successful' => true]);
    }

    private function failNextRevocation(string $failure): ArrayStore
    {
        $store = new class($failure) extends ArrayStore
        {
            public ?string $tokenKey = null;

            private int $reads = 0;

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

                    if ($failure === 'readback') {
                        $this->failedReadKey = $key;
                    }
                }

                return parent::put($key, $value, $seconds);
            }

            public function get(mixed $key): mixed
            {
                if ($this->tokenKey !== null && str_ends_with($key, $this->tokenKey) && $this->failure === 'read'.(++$this->reads)) {
                    $this->failure = null;
                    throw new RuntimeException('Cannot read the blacklist.');
                }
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

        return $store;
    }
}
