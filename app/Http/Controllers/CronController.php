<?php

namespace App\Http\Controllers;

use App\Services\Alerts\DailyJobs;
use Illuminate\Http\Request;

/** Token-protected trigger for the daily jobs, for an external daily ping (cron-job.org, UptimeRobot, GitHub Actions…). */
class CronController extends Controller
{
    public function daily(Request $request, DailyJobs $jobs)
    {
        $expected = (string) config('assetpulse.cron_token');
        abort_if($expected === '', 404);
        $given = (string) ($request->header('X-Cron-Token') ?? $request->query('token', ''));
        abort_unless(hash_equals($expected, $given), 403, 'Invalid token.');

        $res = $jobs->run('endpoint', null, $request->boolean('force'));

        return response()->json(['ok' => true] + $res);
    }
}
