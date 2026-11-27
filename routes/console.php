<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Container start-up seeding (see docker/entrypoint.sh). Idempotent: does nothing once any user exists.
 *  - DEMO_SEED=true                 -> full demo data set (DatabaseSeeder)
 *  - ADMIN_EMAIL + ADMIN_PASSWORD   -> just a platform Super Admin, who then creates companies in the UI
 */
Artisan::command('app:seed-if-empty', function () {
    if (\App\Models\User::query()->withoutGlobalScopes()->exists()) {
        $this->info('Database already has users - skipping seed.');

        return 0;
    }
    if (filter_var(env('DEMO_SEED', false), FILTER_VALIDATE_BOOL)) {
        $this->info('Empty database - seeding demo data (DEMO_SEED=true)...');

        return $this->call('db:seed', ['--force' => true]);
    }
    $email = env('ADMIN_EMAIL');
    $password = env('ADMIN_PASSWORD');
    if ($email && $password) {
        $u = \App\Models\User::create([
            'company_id' => null, 'role' => \App\Enums\Role::SuperAdmin->value, 'name' => 'Platform Super Admin',
            'email' => $email, 'password' => \Illuminate\Support\Facades\Hash::make($password),
        ]);
        $u->forceFill(['email_verified_at' => now()])->save();
        $this->info("Empty database - created Super Admin {$email}.");

        return 0;
    }
    $this->warn('Empty database and neither DEMO_SEED=true nor ADMIN_EMAIL/ADMIN_PASSWORD set - nobody can log in yet.');

    return 0;
})->purpose('Seed demo data or a Super Admin when the database has no users');

// Idempotent demo data for the newer modules (Precision Polymers only); run on boot when DEMO_SEED=true
Artisan::command('app:demo-extras', function () {
    $this->call('db:seed', ['--class' => \Database\Seeders\FeatureDemoSeeder::class, '--force' => true]);
})->purpose('Add demo data for newer modules to Precision Polymers (safe to repeat)');

/*
 * Daily jobs (alerts, auto work orders, stock). `schedule:work` runs inside the container
 * (docker/entrypoint.sh, RUN_SCHEDULER=true). Hourly from 07:00 to 22:00 IST it catches up
 * if today's run has not happened yet – the job itself is idempotent per day, so a free Render
 * instance that was asleep at 07:00 still sends alerts the first time it is awake.
 * For a guaranteed run, also point a daily external ping at POST /cron/daily (CRON_TOKEN).
 */
\Illuminate\Support\Facades\Schedule::command('app:daily --trigger=scheduler')
    ->hourly()->between('07:00', '22:00')->timezone('Asia/Kolkata')->withoutOverlapping(30);
