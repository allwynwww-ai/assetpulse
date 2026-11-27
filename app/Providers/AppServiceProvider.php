<?php

namespace App\Providers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Daily jobs and alert sources contributed by modules (see App\Services\Alerts\DailyJobs)
        \App\Services\Alerts\DailyJobs::register('pm_work_orders', fn ($today) => app(\App\Services\PmWorkOrderGenerator::class)->run($today));
        // Pending approvals: a daily reminder to everyone who can decide them (not de-duplicated)
        \App\Services\Alerts\AlertCollector::register('approvals', function ($today) {
            $svc = app(\App\Services\ApprovalService::class);

            return \App\Models\ApprovalRequest::with('steps')->where('status', 'pending')->orderBy('created_at')->get()->map(function ($r) use ($svc) {
                $users = \App\Models\User::where('company_id', $r->company_id)->get()->filter(fn ($u) => $svc->canDecide($u, $r))->pluck('id')->all();

                return ['key' => 'approval:'.$r->id.':'.$r->current_level, 'dedupe' => false, 'category' => 'approvals', 'tone' => 'violet', 'icon' => 'check-circle',
                    'title' => 'Waiting for your approval: '.$r->request_number.' – '.$r->action_label,
                    'detail' => \Illuminate\Support\Str::limit($r->summary, 140).' · '.inr((float) $r->amount),
                    'date' => $r->created_at->toDateString(), 'days' => 0, 'url' => route('approvals.show', $r), 'roles' => null, 'user_ids' => $users ?: [0]];
            })->all();
        });
        \App\Services\Alerts\AlertCollector::register('auto_work_orders', fn ($today) => \App\Models\WorkOrder::with('asset:id,asset_code,name')
            ->where('auto_generated', true)->where('created_at', '>=', $today->copy()->subDay())->whereIn('status', ['open', 'in_progress', 'on_hold'])->get()
            ->map(fn ($wo) => ['key' => 'woauto:'.$wo->id, 'category' => 'pm', 'tone' => 'brand', 'icon' => 'wrench',
                'title' => 'Work order '.$wo->wo_number.' raised automatically – '.$wo->title,
                'detail' => ($wo->asset?->asset_code ?? '').' '.($wo->asset?->name ?? '').' · scheduled '.($wo->scheduled_date?->format('d M Y') ?? '—'),
                'date' => $wo->scheduled_date?->toDateString(), 'days' => 0, 'url' => route('work-orders.show', $wo), 'roles' => null])->all());

        // Spare parts at / below reorder level: counted by the daily job, emailed once per low-stock episode
        // (the key changes after the next receipt, so a part that runs low again alerts again)
        \App\Services\Alerts\DailyJobs::register('low_stock', fn ($today) => ['items' => \App\Models\SparePart::lowStock()->count()]);
        \App\Services\Alerts\AlertCollector::register('stock', fn ($today) => \App\Models\SparePart::lowStock()->map(function ($p) {
            $st = $p->stockStatus();
            $lastIn = \App\Models\StockMovement::where('spare_part_id', $p->id)->where('quantity', '>', 0)->max('id') ?? 0;
            $q = fn ($v) => rtrim(rtrim(number_format((float) $v, 3), '0'), '.');

            return ['key' => "stock:{$p->id}:{$st}:{$lastIn}", 'category' => 'stock', 'tone' => $st === 'reorder' ? 'amber' : 'rose', 'icon' => 'package',
                'title' => \App\Models\SparePart::STATUS[$st][0].' – '.$p->part_code.' '.$p->name,
                'detail' => 'On hand '.$q($p->onHand()).' '.$p->uom.' · reorder at '.$q($p->reorder_level).($p->reorder_qty ? ' · order '.$q($p->reorder_qty) : ''),
                'date' => now()->toDateString(), 'days' => 0, 'url' => route('spare-parts.show', $p), 'roles' => ['company_admin', 'asset_manager']];
        })->all());

        // Behind Render's TLS-terminating proxy: always generate https:// URLs in production
        // (trustProxies('*') in bootstrap/app.php makes request->secure() correct as well).
        if ($this->app->isProduction() || filter_var(env('FORCE_HTTPS', false), FILTER_VALIDATE_BOOL)) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        \Illuminate\Foundation\AliasLoader::getInstance()->alias('Tenant', \App\Support\Tenant::class);
        \Illuminate\Database\Eloquent\Model::preventLazyLoading(! app()->isProduction());

        // Authorisation gates used by Blade (@can) and routes (can:...)
        Gate::define('manage-platform', fn (User $u) => $u->isSuperAdmin());
        Gate::define('manage-masters', fn (User $u) => $u->canManageMasters());
        Gate::define('manage-assets', fn (User $u) => $u->canManageAssets());
        Gate::define('run-depreciation', fn (User $u) => $u->canManageAssets());
        Gate::define('finalize-depreciation', fn (User $u) => $u->isCompanyAdmin() || $u->isSuperAdmin());

        // Security events into the audit trail
        Event::listen(Login::class, function (Login $e) {
            $user = $e->user;
            $user->forceFill(['last_login_at' => now(), 'last_login_ip' => Request::ip()])->saveQuietly();
            $this->securityLog($user, 'login');
        });
        Event::listen(Logout::class, fn (Logout $e) => $e->user ? $this->securityLog($e->user, 'logout') : null);
        Event::listen(Failed::class, function (Failed $e) {
            AuditLog::create([
                'company_id' => $e->user?->company_id, 'user_id' => $e->user?->id,
                'user_name' => $e->credentials['email'] ?? 'unknown', 'event' => 'login_failed',
                'url' => Request::fullUrl(), 'ip_address' => Request::ip(),
                'user_agent' => mb_substr((string) Request::userAgent(), 0, 500),
            ]);
        });
    }

    protected function securityLog(User $user, string $event): void
    {
        AuditLog::create([
            'company_id' => $user->company_id, 'user_id' => $user->id, 'user_name' => $user->name,
            'event' => $event, 'auditable_type' => User::class, 'auditable_id' => $user->id,
            'auditable_label' => $user->email, 'url' => Request::fullUrl(), 'ip_address' => Request::ip(),
            'user_agent' => mb_substr((string) Request::userAgent(), 0, 500),
        ]);
    }
}
