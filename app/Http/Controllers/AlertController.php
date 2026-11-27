<?php

namespace App\Http\Controllers;

use App\Models\AlertLog;
use App\Models\JobRun;
use App\Services\Alerts\AlertCollector;
use App\Services\Alerts\DailyJobs;
use App\Services\Alerts\Notifier;
use App\Support\Tenant;
use Illuminate\Http\Request;

/** In-app alerts (everything currently relevant) + email delivery status for admins. */
class AlertController extends Controller
{
    public function index(Request $request, AlertCollector $collector)
    {
        $me = $request->user();
        $items = $collector->all()->filter(fn ($i) => (empty($i['user_ids']) || in_array($me->id, $i['user_ids'], true))
            && (empty($i['roles']) || in_array($me->role->value, $i['roles'], true)))->values();
        $cat = $request->query('category');
        $counts = $items->countBy('category');
        if ($cat) {
            $items = $items->where('category', $cat)->values();
        }
        $cid = Tenant::id();

        return view('alerts.index', [
            'items' => $items->sortBy('days')->values(),
            'counts' => $counts,
            'category' => $cat,
            'runs' => JobRun::whereIn('company_id', [0, $cid])->latest('started_at')->limit(8)->get(),
            'sentCount' => AlertLog::count(),
            'mailer' => config('mail.default'),
            'prefs' => $request->user()->alertPreferences(),
        ]);
    }

    /** Company admin: run today's jobs for this company now (forced). */
    public function run(DailyJobs $jobs)
    {
        $res = $jobs->run('manual', Tenant::id(), true);
        $c = collect($res['companies'] ?? [])->first() ?? [];
        $a = $c['alerts'] ?? [];
        $wo = $c['pm_work_orders']['created'] ?? null;

        return back()->with('success', 'Daily jobs ran: '.($a['items'] ?? 0).' new alert(s), '.($a['emails'] ?? 0).' email(s) sent'.($wo !== null ? ", {$wo} work order(s) raised" : '').'.');
    }

    /** Send a test email to yourself. */
    public function test(Request $request, Notifier $notifier)
    {
        $u = $request->user();
        if (! $u->wantsAlert('expiry')) {
            return back()->with('error', 'Turn on email alerts (and the expiry category) in your profile first.');
        }
        $sent = $notifier->notify('expiry', 'Test alert', ['This is a test email from AssetPulse.', 'Mailer in use: '.config('mail.default').'.'], route('alerts.index'), users: collect([$u]), actionLabel: 'Open alerts');

        return back()->with($sent ? 'success' : 'error', $sent ? 'Test email sent to '.$u->email.(config('mail.default') === 'log' ? ' (mailer is "log" – it was written to the server log, not delivered).' : '.') : 'The test email could not be sent – check the SMTP settings.');
    }
}
