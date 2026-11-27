<?php

namespace App\Services\Alerts;

use App\Models\Company;
use App\Models\JobRun;
use App\Support\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The once-a-day background work, per active company:
 *   1. tasks registered by modules (auto work orders from PM schedules, …)
 *   2. the email alert digest
 * Idempotent per calendar day (IST): a second trigger on the same day is skipped unless forced.
 * Triggered by the in-container scheduler (hourly catch-up), the token-protected
 * /cron/daily endpoint, `php artisan app:daily`, or "Run now" on the Alerts page.
 */
class DailyJobs
{
    /** @var array<string, callable(\Illuminate\Support\Carbon): array> */
    protected static array $tasks = [];

    public static function register(string $name, callable $task): void
    {
        static::$tasks[$name] = $task;
    }

    public function __construct(private Notifier $notifier) {}

    public function alreadyRan(?int $companyId = null): bool
    {
        return JobRun::where('job', 'daily')->whereDate('run_date', now()->toDateString())
            ->whereIn('company_id', array_unique([0, (int) $companyId]))->where('status', 'done')->exists();
    }

    /** @return array{skipped?:bool, companies?:array} */
    public function run(string $trigger = 'console', ?int $companyId = null, bool $force = false): array
    {
        if (! $force && $this->alreadyRan($companyId)) {
            return ['skipped' => true, 'reason' => 'Already ran today'];
        }
        $lock = Cache::lock('assetpulse-daily-jobs', 900);
        if (! $lock->get()) {
            return ['skipped' => true, 'reason' => 'Another run is in progress'];
        }
        $run = JobRun::create(['job' => 'daily', 'run_date' => now()->toDateString(), 'company_id' => (int) $companyId, 'trigger' => $trigger, 'status' => 'running', 'started_at' => now()]);
        $out = [];
        try {
            $companies = Company::query()->where('is_active', true)->when($companyId, fn ($q) => $q->whereKey($companyId))->orderBy('id')->get();
            foreach ($companies as $c) {
                $out[$c->code] = Tenant::run($c->id, function () {
                    $res = [];
                    foreach (static::$tasks as $name => $task) {
                        try {
                            $res[$name] = $task(now()->startOfDay());
                        } catch (\Throwable $e) {
                            Log::error("Daily task {$name} failed", ['error' => $e->getMessage()]);
                            $res[$name] = ['error' => $e->getMessage()];
                        }
                    }
                    $res['alerts'] = $this->notifier->digest(now()->startOfDay());

                    return $res;
                });
            }
            $run->update(['status' => 'done', 'summary' => $out, 'finished_at' => now()]);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'summary' => ['error' => $e->getMessage()] + $out, 'finished_at' => now()]);
            throw $e;
        } finally {
            $lock->release();
        }

        return ['companies' => $out, 'run_id' => $run->id];
    }
}
