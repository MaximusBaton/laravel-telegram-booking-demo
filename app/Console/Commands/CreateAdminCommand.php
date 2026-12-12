<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

final class CreateAdminCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'admin:create {email} {--name=Admin}';

    /**
     * @var string
     */
    protected $description = 'Create a user who can open the admin panel, or make an existing user one';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $user = User::query()->where('email', $email)->first();

        if ($user !== null) {
            $user->update(['is_admin' => true]);
            $this->info("{$email} can now open the admin panel.");

            return self::SUCCESS;
        }

        $password = (string) $this->secret('Password (at least 12 characters)');

        if (mb_strlen($password) < 12) {
            $this->error('The password is too short.');

            return self::FAILURE;
        }

        User::query()->create(['name' => (string) $this->option('name'), 'email' => $email, 'password' => $password, 'is_admin' => true]);
        $this->info("Admin {$email} created.");

        return self::SUCCESS;
    }
}
