<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * The one seeder a deployment runs.
 *
 * It used to seed demo content unconditionally — six `test1..test6@test.com`
 * accounts on the password `password`, two invented agencies with four invented
 * packages, and eighteen sample posts. The provisioning runbook told you to run
 * this seeder *and* warned you not to run the test seeders, which was a
 * contradiction it had no way to honour: launch day would have opened with fake
 * agencies listed next to real ones and a handful of guessable logins.
 *
 * Now it splits: real platform data (roles, the operator account, the 49
 * Pakistani destinations) always seeds. Demo content seeds everywhere except
 * production.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['traveler', 'agency', 'admin'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }

        $this->seedAdmin();

        // Real product content — the destination catalogue ships to production.
        $this->call(DestinationSeeder::class);

        if (app()->environment('production')) {
            $this->command?->warn(
                'Production environment — demo travellers, sample agencies and seeded posts were skipped.',
            );

            return;
        }

        $this->seedDemoTraveler();

        $this->call([
            TestUsersSeeder::class,
            AgencySeeder::class,
            ImageSeeder::class,
            CommunityPostSeeder::class,
        ]);
    }

    /**
     * The platform operator.
     *
     * In production the password comes from ADMIN_PASSWORD, and a missing one
     * generates a random password that is printed once rather than silently
     * defaulting to something guessable. Locally it stays `password`.
     *
     * Seed *before* `config:cache` (the runbook's order): once the config is
     * cached, `env()` outside a config file returns null. That degrades safely
     * here — you'd get a generated password printed rather than a wrong one —
     * but you'd be re-seeding to find out.
     */
    private function seedAdmin(): void
    {
        if (User::where('email', 'admin@meramusafir.com')->exists()) {
            return;
        }

        $isProduction = app()->environment('production');
        $generated = null;

        if ($isProduction) {
            $password = env('ADMIN_PASSWORD');

            if (blank($password)) {
                $password = $generated = Str::password(20);
            }
        } else {
            $password = 'password';
        }

        User::create([
            'email' => 'admin@meramusafir.com',
            'name' => 'Admin User',
            'password' => Hash::make($password),
            'type' => 'admin',
            'is_verified' => true,
        ])->assignRole('admin');

        if ($generated) {
            $this->command?->warn('ADMIN_PASSWORD was not set. Generated admin password (shown once):');
            $this->command?->line("    {$generated}");
        }
    }

    /** A convenience login for local work. Never reaches production. */
    private function seedDemoTraveler(): void
    {
        User::firstOrCreate(
            ['email' => 'traveler@example.com'],
            [
                'name' => 'Test Traveler',
                'password' => Hash::make('password'),
                'type' => 'traveler',
                'is_verified' => true,
            ],
        )->assignRole('traveler');
    }
}
