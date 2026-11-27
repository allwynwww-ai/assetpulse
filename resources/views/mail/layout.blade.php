<!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>AssetPulse</title></head>
<body style="margin:0;background:#f1f5f9;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#0f172a">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 12px"><tr><td align="center">
<table width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e2e8f0">
<tr><td style="background:#1d4ed8;padding:16px 22px;color:#fff;font-weight:700;font-size:17px">AssetPulse <span style="font-weight:400;opacity:.8;font-size:13px">· {{ $companyName ?? '' }}</span></td></tr>
<tr><td style="padding:22px">{!! $body !!}</td></tr>
<tr><td style="padding:14px 22px;border-top:1px solid #e2e8f0;font-size:11.5px;color:#64748b">You get this email because alerts are on in your AssetPulse profile. <a href="{{ route('profile.edit') }}#alerts" style="color:#1d4ed8">Change email alerts</a>.</td></tr>
</table></td></tr></table>
</body></html>
