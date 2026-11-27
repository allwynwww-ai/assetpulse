@php
    $tones = ['rose' => '#e11d48', 'amber' => '#d97706', 'sky' => '#0284c7', 'emerald' => '#059669', 'brand' => '#1d4ed8', 'violet' => '#7c3aed'];
    $body = '<p style="margin:0 0 4px;font-size:15px">Hello '.e(\Illuminate\Support\Str::before($user->name, ' ')).',</p>'
        .'<p style="margin:0 0 18px;font-size:13.5px;color:#475569">Here is what needs attention at <b>'.e($company->name).'</b> today ('.now()->format('d M Y').').</p>';
    foreach ($groups as $cat => $items) {
        $body .= '<h3 style="margin:18px 0 8px;font-size:14px;color:#0f172a">'.e($labels[$cat][0] ?? ucfirst($cat)).' <span style="color:#64748b;font-weight:400">('.count($items).')</span></h3>';
        foreach ($items as $i) {
            $c = $tones[$i['tone']] ?? '#334155';
            $body .= '<div style="border-left:3px solid '.$c.';padding:6px 10px;margin:0 0 6px;background:#f8fafc;border-radius:6px">'
                .'<a href="'.e($i['url']).'" style="color:#0f172a;text-decoration:none;font-weight:600;font-size:13.5px">'.e($i['title']).'</a>'
                .'<div style="font-size:12px;color:#64748b">'.e($i['detail']).'</div></div>';
        }
    }
    $body .= '<p style="margin:20px 0 0"><a href="'.e(route('alerts.index')).'" style="background:#1d4ed8;color:#fff;padding:9px 16px;border-radius:8px;text-decoration:none;font-size:13.5px;font-weight:600">Open alerts in AssetPulse</a></p>';
    $companyName = $company->name;
@endphp
@include('mail.layout', ['body' => $body, 'companyName' => $companyName])
