<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Audit\SecurityActivityRecorder;
use App\Support\Security\PasswordPolicy;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Question\Question;

#[Signature('admin:reset-password {email : Administrator login email}')]
#[Description('Reset an administrator password and invalidate existing tokens')]
class ResetAdminPassword extends Command
{
    public function handle(SecurityActivityRecorder $recorder): int
    {
        if (! $this->input->isInteractive() || ! $this->isInteractiveTerminal()) {
            $this->error('Password reset requires interactive input.');

            return self::FAILURE;
        }

        $email = trim($this->argument('email'));
        $password = $this->askPassword('New password');
        $confirmation = $this->askPassword('Confirm new password');
        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirmation],
            ['password' => PasswordPolicy::rules(confirmed: true)],
        );

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $passwordHash = Hash::make($password);
        $reset = DB::transaction(function () use ($email, $passwordHash, $recorder): bool {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            if ($user === null) {
                return false;
            }

            $user->forceFill([
                'password' => $passwordHash,
                'auth_version' => $user->auth_version + 1,
            ])->save();
            $recorder->record($user, null, 'admin', 'password_reset', ['command' => $this->getName()]);

            return true;
        });

        if (! $reset) {
            $this->error('Administrator account not found.');

            return self::FAILURE;
        }

        $this->info('Administrator password reset.');

        return self::SUCCESS;
    }

    protected function isInteractiveTerminal(): bool
    {
        return defined('STDIN')
            && defined('STDOUT')
            && is_resource(STDIN)
            && is_resource(STDOUT)
            && stream_isatty(STDIN)
            && stream_isatty(STDOUT);
    }

    private function askPassword(string $prompt): string
    {
        $question = (new Question($prompt))
            ->setHidden(true)
            ->setHiddenFallback(false)
            ->setTrimmable(false);

        return rtrim((string) $this->output->askQuestion($question), "\r\n");
    }
}
