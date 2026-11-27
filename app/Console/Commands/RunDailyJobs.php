<?php

namespace App\Console\Commands;

use App\Services\Alerts\DailyJobs;
use Illuminate\Console\Command;

class RunDailyJobs extends Command
{
    protected $signature = 'app:daily {--company= : Only this company id} {--force : Run even if it already ran today} {--trigger=console}';

    protected $description = 'Daily background jobs: auto work orders from PM schedules, low-stock checks and email alert digests';

    public function handle(DailyJobs $jobs): int
    {
        $res = $jobs->run((string) $this->option('trigger'), $this->option('company') ? (int) $this->option('company') : null, (bool) $this->option('force'));
        $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
