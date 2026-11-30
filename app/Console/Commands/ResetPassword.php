<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

use function Laravel\Prompts\password;

class ResetPassword extends Command
{
    protected $signature = 'piu:reset-password {email}';

    protected $description = 'Set a new password for an existing user (prompts; the password is never echoed)';

    public function handle(): int
    {
        $user = User::where('email', strtolower((string) $this->argument('email')))->first();
        if ($user === null) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }

        $user->password = password('New password', required: true, validate: fn ($v) => strlen($v) < 12 ? 'Use at least 12 characters.' : null);
        $user->save();

        $this->info("Password updated for {$user->email}.");

        return self::SUCCESS;
    }
}
