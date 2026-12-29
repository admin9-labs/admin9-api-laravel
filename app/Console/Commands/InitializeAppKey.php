<?php

namespace App\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\File;

#[Signature('setup:key')]
#[Description('Initialize a missing application key during local setup')]
class InitializeAppKey extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $path = realpath($this->laravel->environmentFilePath());
        $contents = File::get($path);
        $variables = Dotenv::parse($contents);
        $current = strtolower($variables['APP_KEY'] ?? '');
        if (filled(config('app.key')) || ! in_array($current, ['', 'null', '(null)', 'empty', '(empty)'], true)) {
            return self::SUCCESS;
        }

        $key = 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
        $updated = array_key_exists('APP_KEY', $variables)
            ? preg_replace('/^\h*APP_KEY\h*=[^#\r\n]*?(?=\h*(?:#|\r?$))/m', 'APP_KEY='.$key, $contents, 1)
            : $contents.PHP_EOL.'APP_KEY='.$key.PHP_EOL;

        if ($updated === null || (Dotenv::parse($updated)['APP_KEY'] ?? null) !== $key) {
            $this->error('Unable to initialize APP_KEY. Use one empty APP_KEY= line in the environment file.');

            return self::FAILURE;
        }

        $temporary = tempnam(dirname($path), '.app-key-');
        try {
            if (File::put($temporary, $updated) !== strlen($updated) || ! File::move($temporary, $path)) {
                $this->error('Unable to write the application key to the environment file.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        } finally {
            File::delete($temporary);
        }
    }
}
