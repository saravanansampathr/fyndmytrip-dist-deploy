{{--
  Branded HTML email used for every message sent by NotificationService
  (booking confirmations, cancellations, refunds, reminders, abandoned
  search, promotions, fare alerts, staff alerts). Table layout + inline
  styles so it renders in Gmail, Outlook and Apple Mail. Colours, logo and
  name come from the sending tenant (white-label partners get their own).
  The plain-text version is always sent alongside it.
--}}
@php
  $c = $brand['primary_color'] ?? '#1e1c66';
  $a = $brand['accent_color'] ?? '#e11d48';
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light only">
<title>{{ $subject }}</title>
</head>
<body style="margin:0;padding:0;background:#f1f4f9;-webkit-text-size-adjust:100%;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">{{ $preheader }}</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f1f4f9;">
<tr><td align="center" style="padding:24px 12px;">
  <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;font-family:Inter,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
    <tr><td style="background:{{ $c }};padding:20px 28px;">
      @if(!empty($brand['logo_url']))
        <img src="{{ $brand['logo_url'] }}" alt="{{ $brand['brand_name'] }}" height="32" style="display:block;height:32px;max-width:200px;border:0;">
      @else
        <span style="font-size:20px;font-weight:800;color:#ffffff;letter-spacing:-.01em;">{{ $brand['brand_name'] }}</span>
      @endif
    </td></tr>
    @if($badge)
    <tr><td style="padding:24px 28px 0;">
      <span style="display:inline-block;padding:6px 12px;border-radius:999px;background:{{ $badge['bg'] }};color:{{ $badge['fg'] }};font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;">{{ $badge['text'] }}</span>
    </td></tr>
    @endif
    <tr><td style="padding:16px 28px 8px;">
      <h1 style="margin:0;font-size:22px;line-height:1.3;color:{{ $c }};">{{ $heading }}</h1>
    </td></tr>
    <tr><td style="padding:4px 28px 0;font-size:15px;line-height:1.6;color:#334155;">
      @foreach($paragraphs as $p)
        <p style="margin:0 0 14px;">{!! $p !!}</p>
      @endforeach
    </td></tr>
    @if(count($facts))
    <tr><td style="padding:4px 28px 8px;">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc;">
        @foreach($facts as $i => $f)
        <tr>
          <td style="padding:10px 16px;font-size:13px;color:#64748b;{{ $i ? 'border-top:1px solid #e2e8f0;' : '' }}width:42%;">{{ $f[0] }}</td>
          <td style="padding:10px 16px;font-size:14px;font-weight:700;color:#0f172a;{{ $i ? 'border-top:1px solid #e2e8f0;' : '' }}">{{ $f[1] }}</td>
        </tr>
        @endforeach
      </table>
    </td></tr>
    @endif
    @if($cta)
    <tr><td align="left" style="padding:16px 28px 8px;">
      <table role="presentation" cellspacing="0" cellpadding="0" border="0"><tr>
        <td style="border-radius:10px;background:{{ $a }};">
          <a href="{{ $cta['url'] }}" style="display:inline-block;padding:13px 24px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:10px;">{{ $cta['label'] }}</a>
        </td>
      </tr></table>
    </td></tr>
    @endif
    @foreach($after as $p)
    <tr><td style="padding:8px 28px 0;font-size:14px;line-height:1.6;color:#475569;"><p style="margin:0;">{!! $p !!}</p></td></tr>
    @endforeach
    <tr><td style="padding:24px 28px;">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-top:1px solid #e2e8f0;">
        <tr><td style="padding-top:16px;font-size:12px;line-height:1.6;color:#64748b;">
          Need help? Write to <a href="mailto:{{ $brand['support_email'] }}" style="color:{{ $c }};">{{ $brand['support_email'] }}</a>@if(!empty($brand['support_phone'])) or call <a href="tel:{{ preg_replace('/\s+/', '', $brand['support_phone']) }}" style="color:{{ $c }};">{{ $brand['support_phone'] }}</a>@endif.<br>
          Never share your OTP, card PIN or password with anyone, including us.<br>
          @if($unsubscribe)
            {{ $unsubscribe_note ?? ('You are receiving this because you agreed to offers from '.$brand['brand_name'].'.') }} <a href="{{ $unsubscribe }}" style="color:#64748b;">Unsubscribe</a>.<br>
          @endif
          &copy; {{ date('Y') }} {{ $brand['brand_name'] }}@if(!empty($brand['legal_name'])) &middot; a product of {{ $brand['legal_name'] }}@endif
        </td></tr>
      </table>
    </td></tr>
  </table>
</td></tr>
</table>
@if(!empty($pixel))
<img src="{{ $pixel }}" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">
@endif
</body>
</html>
