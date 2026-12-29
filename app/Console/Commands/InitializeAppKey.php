<?php

namespace App\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

#[Signature('setup:key {--jwt : Initialize JWT_SECRET instead of APP_KEY}')]
#[Description('Initialize a missing application or JWT key during local setup')]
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
        $jwt = $this->option('jwt');
        $name = $jwt ? 'JWT_SECRET' : 'APP_KEY';
        $current = strtolower(trim($variables[$name] ?? ''));
        if (filled(config($jwt ? 'jwt.secret' : 'app.key')) || ! in_array($current, ['', 'null', '(null)', 'empty', '(empty)'], true)) {
            return self::SUCCESS;
        }

        $key = $jwt ? Str::random(64) : 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
        $updated = array_key_exists($name, $variables)
            ? preg_replace('/^\h*'.$name.'\h*=[^#\r\n]*?(?=\h*(?:#|\r?$))/m', $name.'='.$key, $contents, 1)
            : $contents.PHP_EOL.$name.'='.$key.PHP_EOL;

        if ($updated === null || (Dotenv::parse($updated)[$name] ?? null) !== $key) {
            $this->error("Unable to initialize {$name}. Use one empty {$name}= line in the environment file.");

            return self::FAILURE;
        }

        $temporary = tempnam(dirname($path), '.app-key-');
        try {
            if (File::put($temporary, $updated) !== strlen($updated) || ! File::move($temporary, $path)) {
                $this->error("Unable to write {$name} to the environment file.");

                return self::FAILURE;
            }

            return self::SUCCESS;
        } finally {
            File::delete($temporary);
        }
    }
}
