<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require 'vendor/autoload.php';

$check = in_array('--check', $argv, true);
$cache = ($check ? sys_get_temp_dir() : getcwd().'/docs').'/.admin9-docs-'.bin2hex(random_bytes(8));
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
if (! $check) {
    $files->ensureDirectoryExists('docs');
}
if (! $files->makeDirectory($cache, 0700, force: true)) {
    fwrite(STDERR, "Unable to create temporary export directory {$cache}.\n");

    exit(1);
}

$status = 0;
$documents = [];
$published = [];
$cleanup = true;
try {
    foreach (['default' => 'client', 'admin' => 'admin'] as $api => $audience) {
        $path = "docs/{$audience}-api.json";
        $temporary = "{$cache}/{$audience}-api.json";
        $process = new Process([PHP_BINARY, 'artisan', 'scramble:export', '--env=local', '--api='.$api, '--path='.$temporary, '--no-interaction'], getcwd(), $environment);
        $process->setTimeout(120)->mustRun(static function (string $type, string $buffer): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
        });
        $generated = $files->get($temporary);
        if (! json_validate($generated)) {
            throw new RuntimeException("Incomplete OpenAPI export for {$path}.");
        }
        if ($check) {
            if (! is_file($path) || $files->get($path) !== $generated) {
                fwrite(STDERR, "{$path} is missing or stale. Run composer docs:api.\n");
                $status = 1;
            }
        } else {
            $documents[$path] = $temporary;
        }
    }

    foreach ($documents as $path => $temporary) {
        $backup = $temporary.'.previous';
        if (is_link($path) || (file_exists($path) && (! is_file($path) || ! link($path, $backup)))) {
            throw new RuntimeException("Unable to preserve {$path}.");
        }
        if (! chmod($temporary, 0644) || ! $files->move($temporary, $path)) {
            throw new RuntimeException("Unable to replace {$path}.");
        }
        $published[$path] = $backup;
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    $status = 1;
    foreach ($published as $path => $backup) {
        $restored = is_file($backup) ? $files->move($backup, $path) : $files->delete($path);
        if (! $restored) {
            fwrite(STDERR, "Unable to restore {$path}. Check {$cache} for recovery.\n");
            $cleanup = false;
        }
    }
} finally {
    if ($cleanup) {
        $files->deleteDirectory($cache);
    }
}

exit($status);
