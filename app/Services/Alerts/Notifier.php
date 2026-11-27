<?php

namespace App\Services\Alerts;

use App\Enums\Role;
use App\Mail\AlertDigest;
use App\Mail\AlertMessage;
use App\Models\AlertLog;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends email alerts for the current tenant using the configured mailer
 * (MAIL_MAILER – "log" until SMTP is set up). A mail failure is logged and
 * counted but never breaks the business action that triggered it.
 */
class Notifier
{
    public function __construct(private AlertCollector $collector) {}

    /** Users of the current company who want this category (optionally limited to roles). */
    public function recipients(string $category, ?array $roles = null): Collection
    {
        return User::where('company_id', Tenant::id() ?? 0)
            ->when($roles, fn ($q) => $q->whereIn('role', collect($roles)->map(fn ($r) => $r instanceof Role ? $r->value : $r)->all()))
            ->orderBy('id')->get()
            ->filter(fn (User $u) => $u->wantsAlert($category))->values();
    }

    /** Immediate single alert. Returns the number of emails sent. */
    public function notify(string $category, string $heading, array $lines, ?string $url = null, ?array $roles = null, ?Collection $users = null, ?int $exceptUserId = null, ?string $actionLabel = null): int
    {
        $users = ($users ?? $this->recipients($category, $roles))
            ->filter(fn (User $u) => $u->wantsAlert($category) && $u->id !== $exceptUserId);
        $company = Tenant::company()?->name;
        $lines = array_values(array_filter($lines, fn ($l) => filled($l)));
        $sent = 0;
        foreach ($users as $u) {
            $sent += $this->send($u, new AlertMessage($heading, $lines, $url, $actionLabel, $company)) ? 1 : 0;
        }

        return $sent;
    }

    /** Daily digest for the current tenant: new (not yet emailed) alert items per recipient. */
    public function digest(?Carbon $today = null): array
    {
        $company = Tenant::company();
        $items = $this->collector->fresh($today);
        $summary = ['items' => $items->count(), 'emails' => 0, 'failed' => 0, 'by_category' => $items->countBy('category')->all()];
        if ($items->isEmpty() || ! $company) {
            return $summary;
        }
        $users = User::where('company_id', $company->id)->orderBy('id')->get();
        foreach ($users as $u) {
            $mine = $items->filter(fn ($i) => $u->wantsAlert($i['category'])
                && (empty($i['roles']) || in_array($u->role->value, $i['roles'], true))
                && (empty($i['user_ids']) || in_array($u->id, $i['user_ids'], true)))->values();
            if ($mine->isEmpty()) {
                continue;
            }
            $this->send($u, new AlertDigest($company, $u, $mine)) ? $summary['emails']++ : $summary['failed']++;
        }
        // Remember milestones so they are not emailed again (even if nobody subscribed today)
        foreach ($items->filter(fn ($i) => $i['dedupe'] ?? true) as $i) {
            AlertLog::firstOrCreate(['alert_key' => mb_substr($i['key'], 0, 191)], ['category' => $i['category'], 'recipients' => $summary['emails'], 'sent_at' => now()]);
        }

        return $summary;
    }

    private function send(User $u, $mailable): bool
    {
        try {
            Mail::to($u->email, $u->name)->send($mailable);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Alert email failed', ['user' => $u->id, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
