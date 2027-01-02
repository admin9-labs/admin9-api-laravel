<?php

namespace Tests\Feature;

use App\Listeners\LogQueueBusy;
use App\Models\MemberAuthSession;
use App\Models\MemberTokenRefresh;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ProcessUtils;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class OperationsConfigurationTest extends TestCase
{
    public function test_scheduler_registers_framework_operations_and_file_recovery(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);
        $events = collect($schedule->events());

        foreach ($this->coreSchedules() as $description => [$command, $expression]) {
            $event = $events->sole('description', $description);
            $this->assertSame(Application::formatCommandString($command), $event->command, $description);
            $this->assertSame($expression, $event->getExpression(), $description);
            $this->assertTrue($event->withoutOverlapping, $description);
            $this->assertSame(1440, $event->expiresAt, $description);
        }
    }

    public function test_operations_configuration_has_safe_defaults_without_secrets(): void
    {
        $environmentDefaults = parse_ini_file(base_path('.env.example'), false, INI_SCANNER_RAW);

        $this->assertSame('Admin9 API', $environmentDefaults['APP_NAME']);
        $this->assertSame('http://localhost:8000', $environmentDefaults['APP_URL']);
        $this->assertArrayNotHasKey('ADMIN_BOOTSTRAP_NAME', $environmentDefaults);
        $this->assertArrayNotHasKey('ADMIN_BOOTSTRAP_EMAIL', $environmentDefaults);
        $this->assertArrayNotHasKey('ADMIN_BOOTSTRAP_PASSWORD', $environmentDefaults);
        $this->assertSame('hello@admin9.dev', $environmentDefaults['MAIL_FROM_ADDRESS']);
        $this->assertSame('${APP_NAME}', $environmentDefaults['MAIL_FROM_NAME']);
        $readme = file_get_contents(base_path('README.md'));
        $this->assertStringContainsString('admin@admin9.dev', $readme);
        $this->assertStringContainsString('member@admin9.dev', $readme);
        $this->assertSame('database', $environmentDefaults['QUEUE_CONNECTION']);
        $this->assertArrayNotHasKey('FILES_URL', $environmentDefaults);
        $this->assertSame('database', $environmentDefaults['CACHE_STORE']);
        $this->assertSame('stack', $environmentDefaults['LOG_CHANNEL']);
        $this->assertSame(['single'], config('logging.channels.stack.channels'));
        $this->assertSame('database', config('queue.connections.database.driver'));
        $this->assertSame('redis', config('queue.connections.redis.driver'));
        $this->assertSame('deferred', config('queue.connections.deferred.driver'));
        $this->assertSame('background', config('queue.connections.background.driver'));
        $this->assertSame('failover', config('queue.connections.failover.driver'));
        $this->assertSame('cache_locks', config('cache.stores.database.lock_table'));
        $this->assertSame('storage', config('cache.stores.storage.driver'));
        $this->assertSame('redis', config('cache.stores.redis.driver'));
        $this->assertSame('failover', config('cache.stores.failover.driver'));
        $this->assertSame(168, config('queue.failed.prune_hours'));
        $this->assertSame(48, config('queue.batching.prune_hours'));
        $this->assertSame(72, config('queue.batching.prune_unfinished_hours'));
        $this->assertSame(72, config('queue.batching.prune_cancelled_hours'));
        $this->assertSame('sync:default', config('queue.monitor.queues'));
        $this->assertSame(1000, config('queue.monitor.max_jobs'));
        $this->assertSame('stack', config('logging.operations.scheduler_channel'));
        $this->assertSame('stack', config('logging.operations.queue_channel'));

        $serialized = json_encode([
            'queue' => config('queue.monitor'),
            'logging' => config('logging.operations'),
        ], JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('secret', strtolower($serialized));
        $this->assertStringNotContainsString('password', strtolower($serialized));
        $this->assertStringNotContainsString('token', strtolower($serialized));
    }

    public function test_application_and_sender_defaults_follow_the_project_name(): void
    {
        $defaults = ['APP_NAME' => null, 'MAIL_FROM_ADDRESS' => null, 'MAIL_FROM_NAME' => null, 'LOG_SLACK_USERNAME' => null];
        $this->assertSame('Admin9 API', $this->loadConfig('app', $defaults)['name']);
        $this->assertSame('hello@admin9.dev', $this->loadConfig('mail', $defaults)['from']['address']);

        $defaults['APP_NAME'] = 'Example Project';
        $this->assertSame('Example Project', $this->loadConfig('mail', $defaults)['from']['name']);
        $this->assertSame('Example Project', $this->loadConfig('logging', $defaults)['channels']['slack']['username']);
    }

    #[DataProvider('queueMonitorConnections')]
    public function test_queue_monitor_uses_the_selected_queue_unless_explicitly_overridden(string $connection, ?string $override, string $expected): void
    {
        $configuration = $this->loadConfig('queue', [
            'QUEUE_CONNECTION' => $connection,
            'DB_QUEUE' => 'reports',
            'REDIS_QUEUE' => 'notifications',
            'BEANSTALKD_QUEUE' => 'mail',
            'SQS_QUEUE' => 'imports',
            'QUEUE_MONITOR_QUEUES' => $override,
        ]);

        $this->assertSame($expected, $configuration['monitor']['queues']);
    }

    public static function queueMonitorConnections(): array
    {
        return [
            'database' => ['database', null, 'database:reports'],
            'failover' => ['failover', null, 'failover:reports'],
            'redis' => ['redis', null, 'redis:notifications'],
            'beanstalkd' => ['beanstalkd', null, 'beanstalkd:mail'],
            'sqs' => ['sqs', null, 'sqs:imports'],
            'no named queue' => ['sync', null, 'sync:default'],
            'explicit list' => ['redis', 'redis:urgent,database:slow', 'redis:urgent,database:slow'],
        ];
    }

    public function test_public_disk_url_prefers_files_url_and_falls_back_to_app_url_storage(): void
    {
        $this->assertSame(
            'https://api.example.test/storage',
            $this->publicDiskUrl('https://api.example.test/', null),
        );
        $this->assertSame(
            'https://files.example.test/storage',
            $this->publicDiskUrl('https://api.example.test/', 'https://files.example.test/storage/'),
        );
    }

    public function test_scheduler_failure_hooks_use_operations_log_channels(): void
    {
        config([
            'logging.operations.scheduler_channel' => 'scheduler-operations',
            'logging.operations.queue_channel' => 'queue-operations',
        ]);

        $schedulerLogger = Mockery::mock(LoggerInterface::class);
        $schedulerLogger->shouldReceive('warning')
            ->once()
            ->with('Failed to prune stale failed queue jobs');
        $schedulerLogger->shouldReceive('warning')
            ->once()
            ->with('Failed to prune stale queue batch records');
        $schedulerLogger->shouldReceive('warning')
            ->once()
            ->with('File deletion recovery failed');
        $schedulerLogger->shouldReceive('warning')
            ->once()
            ->with('Member authentication pruning failed');

        $queueLogger = Mockery::mock(LoggerInterface::class);
        $queueLogger->shouldReceive('warning')
            ->once()
            ->with('Queue monitor command failed');

        Log::shouldReceive('channel')
            ->times(4)
            ->with('scheduler-operations')
            ->andReturn($schedulerLogger);
        Log::shouldReceive('channel')
            ->once()
            ->with('queue-operations')
            ->andReturn($queueLogger);

        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);

        $events = collect($schedule->events());
        foreach (array_keys($this->coreSchedules()) as $description) {
            $events->sole('description', $description)->finish(app(), 1);
        }
    }

    private function publicDiskUrl(string $appUrl, ?string $filesUrl): string
    {
        return $this->loadConfig('filesystems', ['APP_URL' => $appUrl, 'FILES_URL' => $filesUrl])['disks']['public']['url'];
    }

    /**
     * @param  array<string, string|null>  $variables
     * @return array<string, mixed>
     */
    private function loadConfig(string $name, array $variables): array
    {
        $server = $_SERVER;
        $env = $_ENV;
        $original = [];

        try {
            foreach ($variables as $key => $value) {
                $original[$key] = getenv($key);
                unset($_SERVER[$key], $_ENV[$key]);
                putenv($key);
                if ($value !== null) {
                    $_SERVER[$key] = $value;
                }
            }

            return require config_path($name.'.php');
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
            foreach ($original as $key => $value) {
                if ($value !== false) {
                    putenv($key.'='.$value);
                }
            }
        }
    }

    public function test_queue_busy_event_logs_structured_warning_to_operations_channel(): void
    {
        config([
            'logging.operations.queue_channel' => 'queue-operations',
            'queue.monitor.max_jobs' => 1000,
        ]);

        $queueLogger = Mockery::mock(LoggerInterface::class);
        $queueLogger->shouldReceive('warning')
            ->once()
            ->with('Queue backlog threshold reached', [
                'connection' => 'redis',
                'queue' => 'critical',
                'size' => 1250,
                'configured_threshold' => 1000,
            ]);

        Log::shouldReceive('channel')
            ->once()
            ->with('queue-operations')
            ->andReturn($queueLogger);

        Event::dispatch(new QueueBusy('redis', 'critical', 1250));
    }

    public function test_queue_busy_listener_is_discoverable_by_the_framework(): void
    {
        Artisan::call('event:list', [
            '--event' => QueueBusy::class,
            '--json' => true,
        ]);

        $events = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertCount(1, $events);
        $this->assertSame(QueueBusy::class, $events[0]['event']);
        $this->assertContains(LogQueueBusy::class.'@handle', $events[0]['listeners']);
    }

    public function test_development_and_test_scripts_run_required_operations_processes(): void
    {
        /** @var array{scripts: array{dev: array<int, string>, test: array<int, string>}} $composer */
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertContains('@php artisan test --compact', $composer['scripts']['test']);

        $devCommand = implode(' ', $composer['scripts']['dev']);

        $this->assertStringContainsString('php artisan queue:listen --tries=1 --timeout=0', $devCommand);
        $this->assertStringContainsString('php artisan schedule:work', $devCommand);
        $this->assertStringContainsString('php artisan pail --timeout=0', $devCommand);
        $this->assertStringContainsString('php artisan serve', $devCommand);
        $this->assertStringContainsString('npm run dev', $devCommand);
    }

    public function test_composer_hooks_keep_discovery_setup_and_formatting_scripts(): void
    {
        /** @var array{scripts: array<string, array<int, string>>} $composer */
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertContains('@php artisan package:discover --ansi', $composer['scripts']['post-autoload-dump']);
        $this->assertContains('@php artisan key:generate --ansi', $composer['scripts']['post-create-project-cmd']);
        $this->assertTrue(collect($composer['scripts']['post-create-project-cmd'])->contains(
            fn (string $command): bool => str_contains($command, 'database/database.sqlite') && str_contains($command, 'touch')
        ));
        $this->assertContains('@php artisan migrate --graceful --ansi', $composer['scripts']['post-create-project-cmd']);
        $this->assertSame(['./vendor/bin/pint --parallel'], $composer['scripts']['pint']);
        $this->assertSame('@docs:api:check', $composer['scripts']['check'][0]);
    }

    public function test_setup_script_creates_sqlite_database_before_migrations(): void
    {
        /** @var array{scripts: array{setup: array<int, string>}} $composer */
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
        $setup = $composer['scripts']['setup'];

        $sqliteIndex = collect($setup)->search(fn (string $command): bool => str_contains($command, 'database/database.sqlite')
            && str_contains($command, 'touch'));
        $migrateIndex = array_search('@php artisan migrate --force', $setup, true);
        $npmInstallIndex = array_search('npm ci --ignore-scripts', $setup, true);
        $buildIndex = array_search('npm run build', $setup, true);

        $this->assertIsInt($sqliteIndex);
        $this->assertIsInt($migrateIndex);
        $this->assertIsInt($npmInstallIndex);
        $this->assertIsInt($buildIndex);
        $this->assertLessThan($migrateIndex, $sqliteIndex);
        $this->assertLessThan($buildIndex, $npmInstallIndex);
    }

    public function test_ci_uses_the_project_node_version_and_frozen_npm_lockfile(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/ci.yml'));

        $this->assertNotEmpty(trim(file_get_contents(base_path('.node-version'))));
        $this->assertStringContainsString('node-version-file: .node-version', $workflow);
        $this->assertStringContainsString('npm ci --ignore-scripts', $workflow);
        $this->assertFileExists(base_path('package-lock.json'));
        $this->assertFileDoesNotExist(base_path('pnpm-lock.yaml'));
    }

    public function test_health_route_and_schedule_list_are_bootable(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertJson([
                'name' => config('app.name'),
                'status' => 'ok',
            ]);

        $this->get('/up')->assertOk();

        Artisan::call('schedule:list', ['--json' => true]);

        $scheduled = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));

        $descriptions = $scheduled->pluck('description')->all();
        foreach (array_keys($this->coreSchedules()) as $description) {
            $this->assertContains($description, $descriptions);
        }
    }

    public function test_readme_documents_minimum_production_operations_checklist_without_secrets(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));
        $checklist = Str::before(Str::after($readme, '## Production run checklist'), "\n## ");

        foreach ([
            'php artisan migrate --force',
            'php artisan config:cache',
            'php artisan route:cache',
            'php artisan queue:work',
            'php artisan queue:restart',
            'php artisan schedule:run',
            'GET /up',
            'logging.operations',
            'php artisan db:seed --force',
            'php artisan admin:create',
            'APP_ENV=production',
            'APP_DEBUG=false',
        ] as $expected) {
            $this->assertStringContainsString($expected, $checklist);
        }

        foreach (['APP_KEY=', 'JWT_SECRET=', 'DB_PASSWORD='] as $secretShape) {
            $this->assertStringNotContainsString($secretShape, $readme);
        }

        $this->assertLessThan(
            strpos($checklist, 'php artisan db:seed --force'),
            strpos($checklist, 'php artisan migrate --force'),
        );
        $this->assertLessThan(
            strpos($checklist, 'php artisan admin:create'),
            strpos($checklist, 'php artisan db:seed --force'),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    private function coreSchedules(): array
    {
        return [
            'Prune stale failed queue job records' => ['queue:prune-failed --hours=168', '15 1 * * *'],
            'Prune stale queue batch records' => ['queue:prune-batches --hours=48 --unfinished=72 --cancelled=72', '30 1 * * *'],
            'Monitor configured queue backlog' => ['queue:monitor '.ProcessUtils::escapeArgument('sync:default').' --max=1000', '*/5 * * * *'],
            'Recover interrupted, previously authorized file deletions' => ['files:recover-deletions', '*/5 * * * *'],
            'Prune inactive member sessions and expired refresh results' => [
                'model:prune --model='.ProcessUtils::escapeArgument(MemberAuthSession::class)
                    .' --model='.ProcessUtils::escapeArgument(MemberTokenRefresh::class),
                '*/5 * * * *',
            ],
        ];
    }
}
