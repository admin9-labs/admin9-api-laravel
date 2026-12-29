<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require 'vendor/autoload.php';

$check = in_array('--check', $argv, true);
$cache = sys_get_temp_dir().'/admin9-docs-'.bin2hex(random_bytes(8));
$environment = [
    'APP_URL' => 'http://localhost',
    'API_VERSION' => '1.0.0-rc.1',
    'API_ROUTE_PREFIX' => 'api',
    'API_DOMAIN' => '',
    'ADMIN_API_ROUTE_PREFIX' => 'api/admin',
    'ADMIN_API_DOMAIN' => '',
    'APP_CONFIG_CACHE' => $cache.'/config.php',
    'APP_ROUTES_CACHE' => $cache.'/routes.php',
];

$files = new Filesystem;
$files->ensureDirectoryExists($cache, 0700);
$status = 0;
try {
    foreach (['default' => 'client', 'admin' => 'admin'] as $api => $audience) {
        $path = "docs/{$audience}-api.json";
        $temporary = "{$cache}/{$audience}-api.json";
        $process = new Process([PHP_BINARY, 'artisan', 'scramble:export', '--env=local', '--api='.$api, '--path='.$temporary, '--no-interaction'], getcwd(), $environment);
        $process->setTimeout(120)->mustRun(static function (string $type, string $buffer): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
        });
        if ($check) {
            if (! is_file($path) || $files->get($path) !== $files->get($temporary)) {
                fwrite(STDERR, "{$path} is missing or stale. Run composer docs:api.\n");
                $status = 1;
            }
        }
    }

    if (! $check) {
        $files->ensureDirectoryExists('docs');
        foreach (['client-api.json', 'admin-api.json'] as $filename) {
            $files->replace("docs/{$filename}", $files->get("{$cache}/{$filename}"), 0644);
        }
    }
} finally {
    $files->deleteDirectory($cache);
}

exit($status);
