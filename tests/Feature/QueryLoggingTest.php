<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mitoop\LaravelQueryLogger\QueryLogger;
use Mitoop\LaravelQueryLogger\ServiceProvider;
use Mockery;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class QueryLoggingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_unique_constraint_errors_and_reported_exceptions_omit_credential_bindings(): void
    {
        $user = User::factory()->create();
        $marker = 'synthetic-only-password-marker';
        $handler = new TestHandler(bubble: false);
        $handler->setFormatter(new LineFormatter);
        Log::channel()->getLogger()->pushHandler($handler);

        try {
            DB::table('users')->insert(['name' => 'Test', 'email' => $user->email, 'password' => $marker]);
            $this->fail('Expected a duplicate email.');
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            $this->assertTrue($handler->hasErrorRecords());
            $this->assertFalse(str_contains($exception->getMessage(), $marker));
            foreach ($handler->getRecords() as $record) {
                $this->assertFalse(str_contains($record->formatted, $marker));
            }
        }
    }

    public function test_optional_sql_logging_skips_sensitive_tables_but_retains_other_queries(): void
    {
        User::factory()->create();
        Event::forget(QueryExecuted::class);
        config(['logging.query.enabled' => true]);
        (new ServiceProvider($this->app))->boot();
        $handler = new TestHandler(bubble: false);
        Log::channel('sql')->getLogger()->pushHandler($handler);
        $marker = 'synthetic-only-credential-marker';

        DB::table('users')->insert(['name' => 'Test', 'email' => 'probe@example.test', 'password' => $marker]);
        Menu::factory()->create(['path' => 'https://example.test/?token='.$marker]);
        foreach (['members', 'login_logs', 'member_auth_sessions', 'member_token_refreshes', 'system_configs', 'activity_log', 'sessions', 'password_reset_tokens'] as $table) {
            DB::table($table)->whereRaw('? = ?', [$marker, 'never'])->exists();
        }
        DB::table('dictionary_items')->where('code', 'allowed-probe')->exists();

        $this->assertFalse(str_contains(collect($handler->getRecords())->pluck('message')->implode(' '), $marker));
        $this->assertCount(1, $handler->getRecords());
        $this->assertStringContainsString('allowed-probe', $handler->getRecords()[0]->message);
    }

    protected function tearDown(): void
    {
        QueryLogger::logWhen(static fn (): bool => true);

        parent::tearDown();
    }

    public function test_queries_use_the_sql_channel_and_evaluate_the_logging_condition_for_each_query(): void
    {
        Event::forget(QueryExecuted::class);
        config(['logging.query.enabled' => true]);
        $this->assertSame('debug', config('logging.channels.sql.level'));
        (new ServiceProvider($this->app))->boot();

        $enabled = false;
        QueryLogger::logWhen(static function () use (&$enabled): bool {
            return $enabled;
        });
        $logger = Mockery::mock(LoggerInterface::class);
        Log::shouldReceive('channel')->once()->with('sql')->andReturn($logger);
        $logger->shouldReceive('debug')->once()->withArgs(
            static fn (string $line): bool => preg_match('/^\[:memory:\] \[\d+(?:\.\d+)?(?:μs|ms|s)\] select 42 as answer$/u', $line) === 1,
        );

        DB::select('select ? as answer', [1]);
        $enabled = true;
        DB::select('select ? as answer', [42]);
        $enabled = false;
        DB::select('select ? as answer', [2]);
    }

    public function test_the_query_logging_switch_disables_logging(): void
    {
        Event::forget(QueryExecuted::class);
        config(['logging.query.enabled' => false]);
        (new ServiceProvider($this->app))->boot();
        Log::shouldReceive('channel')->never();

        $this->assertSame(42, DB::select('select 42 as answer')[0]->answer);
    }
}
