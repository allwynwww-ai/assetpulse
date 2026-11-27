@php
    $body = '<h2 style="margin:0 0 10px;font-size:17px">'.e($heading).'</h2>';
    foreach ($lines as $l) {
        $body .= '<p style="margin:0 0 8px;font-size:13.5px;color:#334155">'.e($l).'</p>';
    }
    if ($actionUrl) {
        $body .= '<p style="margin:18px 0 0"><a href="'.e($actionUrl).'" style="background:#1d4ed8;color:#fff;padding:9px 16px;border-radius:8px;text-decoration:none;font-size:13.5px;font-weight:600">'.e($actionLabel ?? 'Open in AssetPulse').'</a></p>';
    }
@endphp
@include('mail.layout', ['body' => $body, 'companyName' => $companyName])
