<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Seeds the local demonstration accounts.
 *
 * Passwords are public demo credentials, not production secrets.
 * The administrator may open Horizon. The demo user may not.
 */
class DemoUserSeeder extends Seeder
{
    /**
     * Seed the application's demonstration users.
     */
    public function run(): void
    {
        User::query()->updateOrCreate(
            ['email' => 'demo@example.com'],
            [
                'name' => 'Demo User',
                'password' => 'password',
                'email_verified_at' => now(),
            ],
        );

        User::query()->updateOrCreate(
            ['email' => 'admin@example.com'],
            [
                'name' => 'Lab Administrator',
                'password' => 'password',
                'email_verified_at' => now(),
            ],
        );
    }
}
