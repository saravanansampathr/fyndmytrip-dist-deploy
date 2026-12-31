{{--
  The one branded HTML email: every message the platform sends uses it
  (EmailRenderer builds the blocks from the plain-text message; BrandedMail
  and NotificationService send it with the plain text alongside).

  Built for mail apps, not browsers: tables + inline styles (Gmail, Outlook
  desktop/web, Apple Mail, Yahoo), 600px wide on desktop and full width on
  phones (the <style> block narrows paddings and stacks the footer), and a
  dark-mode palette for apps that honour prefers-color-scheme (Apple Mail,
  Outlook). Gmail's own dark mode recolours light areas; the navy header,
  the white logo and the badge colours are chosen to stay readable there.

  Inputs (EmailRenderer::render): subject, preheader, heading, badge, greeting,
  code, code_note, blocks (p | h | list | facts | cta), cta, team, internal,
  brand (EmailRenderer::brand), unsubscribe, unsubscribe_note, pixel.
--}}
@php
  $c = $brand['primary_color'] ?? '#1e1c66';
  $a = $brand['accent_color'] ?? '#ff234f';
  $name = $brand['brand_name'] ?? 'FyndMyTrip';
  $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,'Noto Sans',sans-serif";
  // Help goes to the website (contact page with the assistant chat open), never a phone number.
  $helpUrl = !empty($brand['site_url']) ? $brand['site_url'].'/contact-us?chat=1' : null;

  $signTeam = $team ? $name.' '.$team : 'Team '.$name;
@endphp
<!doctype html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<meta name="format-detection" content="telephone=no,date=no,address=no,email=no,url=no">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>{{ $subject }}</title>
<!--[if mso]><noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript><![endif]-->
<style>
  body,table,td,a{-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;}
  table,td{mso-table-lspace:0pt;mso-table-rspace:0pt;border-collapse:collapse;}
  img{-ms-interpolation-mode:bicubic;border:0;outline:none;text-decoration:none;}
  a[x-apple-data-detectors]{color:inherit!important;text-decoration:none!important;}
  u + #body a{color:inherit;text-decoration:none;}
  @media only screen and (max-width:620px){
    .fmt-outer{padding:0!important;}
    .fmt-card{border-radius:0!important;}
    .fmt-pad{padding-left:20px!important;padding-right:20px!important;}
    .fmt-h1{font-size:22px!important;}
    .fmt-code{font-size:30px!important;letter-spacing:6px!important;}
    .fmt-btn,.fmt-btn a{display:block!important;width:100%!important;text-align:center!important;box-sizing:border-box;}
    .fmt-fact-label,.fmt-fact-value{display:block!important;width:100%!important;box-sizing:border-box;}
    .fmt-fact-label{padding-bottom:0!important;}
    .fmt-fact-value{padding-top:2px!important;border-top:0!important;}
  }
  @media (prefers-color-scheme:dark){
    .fmt-body,.fmt-outer{background:#0b1120!important;}
    .fmt-card{background:#111827!important;}
    .fmt-text,.fmt-text p,.fmt-text li,.fmt-text td{color:#e5e7eb!important;}
    .fmt-muted{color:#9ca3af!important;}
    .fmt-h1,.fmt-h2,.fmt-strong{color:#f9fafb!important;}
    .fmt-panel{background:#1f2937!important;border-color:#374151!important;}
    .fmt-line{border-color:#374151!important;}
    .fmt-foot{background:#0f172a!important;}
    .fmt-link{color:#93c5fd!important;}
    .fmt-help{border-color:#93c5fd!important;}
    .fmt-help a{color:#93c5fd!important;}
  }
  [data-ogsc] .fmt-text,[data-ogsc] .fmt-text p,[data-ogsc] .fmt-text li{color:#e5e7eb!important;}
  [data-ogsc] .fmt-h1,[data-ogsc] .fmt-h2,[data-ogsc] .fmt-strong{color:#f9fafb!important;}
  [data-ogsc] .fmt-muted{color:#9ca3af!important;}
  [data-ogsb] .fmt-card{background:#111827!important;}
  [data-ogsb] .fmt-panel{background:#1f2937!important;}
  [data-ogsb] .fmt-foot{background:#0f172a!important;}
</style>
</head>
<body id="body" class="fmt-body" style="margin:0;padding:0;width:100%;background:#eef1f6;">
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;color:transparent;">{{ $preheader }}&#8202;&#847;&#8202;&#847;&#8202;&#847;&#8202;&#847;&#8202;&#847;&#8202;&#847;&#8202;&#847;&#8202;&#847;</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="fmt-outer" style="background:#eef1f6;">
<tr><td align="center" class="fmt-outer" style="padding:28px 12px;">
  <!--[if mso]><table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0"><tr><td><![endif]-->
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="fmt-card" style="width:100%;max-width:600px;background:#ffffff;border-radius:16px;overflow:hidden;">

    {{-- Header: logo on the brand colour --}}
    <tr><td class="fmt-pad" style="background:{{ $c }};padding:22px 32px;" bgcolor="{{ $c }}">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr>
        <td align="left" valign="middle">
          @if(!empty($brand['logo_url']))
            @if(!empty($brand['logo_on_panel']))
              <table role="presentation" cellspacing="0" cellpadding="0" border="0"><tr><td style="background:#ffffff;border-radius:10px;padding:8px 12px;" bgcolor="#ffffff">
                <a href="{{ $brand['site_url'] ?? '#' }}" target="_blank" style="text-decoration:none;"><img src="{{ $brand['logo_url'] }}" alt="{{ $name }}" height="32" style="display:block;height:32px;width:auto;max-width:200px;border:0;font-family:{{ $font }};font-size:18px;font-weight:700;color:{{ $c }};"></a>
              </td></tr></table>
            @else
              <a href="{{ $brand['site_url'] ?? '#' }}" target="_blank" style="text-decoration:none;"><img src="{{ $brand['logo_url'] }}" alt="{{ $name }}" width="186" height="34" style="display:block;width:186px;height:34px;max-width:186px;border:0;font-family:{{ $font }};font-size:22px;font-weight:800;color:#ffffff;"></a>
            @endif
          @else
            <span style="font-family:{{ $font }};font-size:22px;font-weight:800;color:#ffffff;letter-spacing:-.01em;">{{ $name }}</span>
          @endif
        </td>
        @if($helpUrl && !$internal)
        <td align="right" valign="middle" style="font-family:{{ $font }};font-size:12px;line-height:1.4;color:#c7d2fe;">
          <span style="color:#c7d2fe;">Need help?</span><br>
          <a href="{{ $helpUrl }}" target="_blank" rel="noopener" style="color:#ffffff;font-weight:700;text-decoration:none;white-space:nowrap;">Chat with us</a>
        </td>
        @endif
      </tr></table>
    </td></tr>
    <tr><td style="height:4px;line-height:4px;font-size:0;background:{{ $a }};" bgcolor="{{ $a }}">&nbsp;</td></tr>

    {{-- Heading --}}
    <tr><td class="fmt-pad fmt-text" style="padding:30px 32px 0;font-family:{{ $font }};">
      @if($badge)
        <span style="display:inline-block;padding:5px 12px;border-radius:999px;background:{{ $badge['bg'] }};color:{{ $badge['fg'] }};font-size:12px;line-height:16px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;">{{ $badge['text'] }}</span>
        <div style="height:14px;line-height:14px;font-size:0;">&nbsp;</div>
      @endif
      <h1 class="fmt-h1" style="margin:0;font-family:{{ $font }};font-size:26px;line-height:1.25;font-weight:800;color:#0f172a;letter-spacing:-.01em;">{{ $heading }}</h1>
    </td></tr>

    @if($greeting)
    <tr><td class="fmt-pad fmt-text" style="padding:20px 32px 0;font-family:{{ $font }};font-size:16px;line-height:1.6;color:#334155;">{!! $greeting !!}</td></tr>
    @endif

    {{-- One-time code --}}
    @if($code)
    <tr><td class="fmt-pad" style="padding:20px 32px 4px;">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="fmt-panel" style="background:#f5f7ff;border:1px dashed #c7d2fe;border-radius:14px;">
        <tr><td align="center" style="padding:22px 16px 20px;font-family:{{ $font }};">
          <div class="fmt-muted" style="font-size:12px;line-height:16px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#64748b;">Your code</div>
          <div class="fmt-code fmt-strong" style="margin-top:8px;font-family:'SFMono-Regular',Menlo,Consolas,'Courier New',monospace;font-size:36px;line-height:44px;font-weight:800;letter-spacing:10px;color:{{ $c }};">{{ $code }}</div>
          @if($code_note)
          <div class="fmt-muted" style="margin-top:8px;font-size:13px;line-height:18px;color:#64748b;">{{ $code_note }}</div>
          @endif
        </td></tr>
      </table>
    </td></tr>
    @endif

    {{-- Body blocks, in the order the message has them --}}
    @foreach($blocks as $b)
      @if($b['type'] === 'p')
      <tr><td class="fmt-pad fmt-text" style="padding:16px 32px 0;font-family:{{ $font }};font-size:16px;line-height:1.6;color:#334155;">{!! $b['html'] !!}</td></tr>
      @elseif($b['type'] === 'h')
      <tr><td class="fmt-pad" style="padding:24px 32px 0;font-family:{{ $font }};">
        <h2 class="fmt-h2" style="margin:0;font-family:{{ $font }};font-size:17px;line-height:1.35;font-weight:700;color:#0f172a;">{{ $b['text'] }}</h2>
      </td></tr>
      @elseif($b['type'] === 'list')
      <tr><td class="fmt-pad fmt-text" style="padding:10px 32px 0;font-family:{{ $font }};">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
          @foreach($b['items'] as $item)
          <tr>
            <td width="26" valign="top" style="width:26px;padding:5px 0 5px;font-family:{{ $font }};font-size:15px;line-height:24px;font-weight:700;color:{{ $b['kind'] === 'tick' ? '#059669' : $a }};">{!! $b['kind'] === 'tick' ? '&#10003;' : '&#9679;' !!}</td>
            <td valign="top" style="padding:5px 0 5px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#334155;">{!! $item !!}</td>
          </tr>
          @endforeach
        </table>
      </td></tr>
      @elseif($b['type'] === 'facts')
      <tr><td class="fmt-pad" style="padding:18px 32px 0;">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="fmt-panel" style="border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc;">
          @foreach($b['rows'] as $i => $f)
          <tr>
            <td class="fmt-fact-label fmt-muted fmt-line" width="40%" style="width:40%;padding:11px 16px;font-family:{{ $font }};font-size:13px;line-height:20px;color:#64748b;{{ $i ? 'border-top:1px solid #e2e8f0;' : '' }}">{{ $f[0] }}</td>
            <td class="fmt-fact-value fmt-strong fmt-line" style="padding:11px 16px;font-family:{{ $font }};font-size:15px;line-height:20px;font-weight:700;color:#0f172a;{{ $i ? 'border-top:1px solid #e2e8f0;' : '' }}">{{ $f[1] }}</td>
          </tr>
          @endforeach
        </table>
      </td></tr>
      @elseif($b['type'] === 'cta' && $cta)
      <tr><td class="fmt-pad" align="left" style="padding:24px 32px 4px;">
        <table role="presentation" cellspacing="0" cellpadding="0" border="0" class="fmt-btn"><tr>
          <td class="fmt-btn" align="center" style="border-radius:10px;background:{{ $a }};" bgcolor="{{ $a }}">
            <!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" href="{{ $cta['url'] }}" style="height:48px;v-text-anchor:middle;width:240px;" arcsize="20%" stroke="f" fillcolor="{{ $a }}"><w:anchorlock/><center style="color:#ffffff;font-family:Arial,sans-serif;font-size:16px;font-weight:bold;">{{ $cta['label'] }}</center></v:roundrect><![endif]-->
            <!--[if !mso]><!--><a href="{{ $cta['url'] }}" target="_blank" style="display:inline-block;padding:14px 28px;font-family:{{ $font }};font-size:16px;line-height:20px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:10px;">{{ $cta['label'] }}</a><!--<![endif]-->
          </td>
        </tr></table>
      </td></tr>
      @endif
    @endforeach

    {{-- Signature --}}
    <tr><td class="fmt-pad" style="padding:30px 32px 30px;">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" class="fmt-line" style="border-top:1px solid #e2e8f0;">
        <tr><td style="padding-top:20px;font-family:{{ $font }};">
          <div class="fmt-muted" style="font-size:14px;line-height:20px;color:#64748b;">Warm regards,</div>
          <div class="fmt-strong" style="margin-top:2px;font-size:16px;line-height:22px;font-weight:700;color:#0f172a;">{{ $signTeam }}</div>
          <div class="fmt-text" style="margin-top:8px;font-size:14px;line-height:22px;color:#475569;">
            @if(!empty($brand['site_url']))<a class="fmt-link" href="{{ $brand['site_url'] }}" target="_blank" rel="noopener" style="color:{{ $c }};font-weight:600;text-decoration:none;">{{ $brand['site_label'] }}</a>@endif
            @if(!empty($brand['support_email']))@if(!empty($brand['site_url'])) <span class="fmt-muted" style="color:#cbd5e1;">&nbsp;|&nbsp;</span> @endif<a class="fmt-link" href="mailto:{{ $brand['support_email'] }}" style="color:{{ $c }};font-weight:600;text-decoration:none;">{{ $brand['support_email'] }}</a>@endif
          </div>
          @if($helpUrl && !$internal)
          <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin-top:14px;"><tr>
            <td class="fmt-help" style="border:1.5px solid {{ $c }};border-radius:10px;">
              <a href="{{ $helpUrl }}" target="_blank" rel="noopener" style="display:inline-block;padding:10px 18px;font-family:{{ $font }};font-size:14px;line-height:18px;font-weight:700;color:{{ $c }};text-decoration:none;border-radius:10px;">Chat with us or get help &rarr;</a>
            </td>
          </tr></table>
          @endif
        </td></tr>
      </table>
    </td></tr>

    {{-- Footer: social icons, safety line, company line --}}
    <tr><td class="fmt-pad fmt-foot" align="center" style="background:#f8fafc;padding:24px 32px 28px;font-family:{{ $font }};" bgcolor="#f8fafc">
      @if(!empty($brand['logo_url']))
      {{-- The header's logo again, on the same colour panel, so it reads the same in light and dark mail apps. --}}
      <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 auto 16px;"><tr>
        <td style="background:{{ !empty($brand['logo_on_panel']) ? '#ffffff' : $c }};border-radius:10px;padding:8px 14px;" bgcolor="{{ !empty($brand['logo_on_panel']) ? '#ffffff' : $c }}">
          <a href="{{ $brand['site_url'] ?? '#' }}" target="_blank" rel="noopener" style="text-decoration:none;"><img src="{{ $brand['logo_url'] }}" alt="{{ $name }}" height="22" style="display:block;height:22px;width:auto;max-width:150px;border:0;font-family:{{ $font }};font-size:14px;font-weight:700;color:#ffffff;"></a>
        </td>
      </tr></table>
      @endif
      @if(!empty($brand['social']))
      <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 auto 16px;"><tr>
        @foreach($brand['social'] as $s)
        <td style="padding:0 5px;"><a href="{{ $s['url'] }}" target="_blank" title="{{ $name }} on {{ $s['label'] }}" style="text-decoration:none;"><img src="{{ $s['icon'] }}" width="30" height="30" alt="{{ $s['label'] }}" style="display:block;width:30px;height:30px;border:0;font-family:{{ $font }};font-size:11px;color:#64748b;"></a></td>
        @endforeach
      </tr></table>
      @endif
      <div class="fmt-muted" style="font-size:12px;line-height:19px;color:#64748b;">
        @unless($internal)
          For your safety, never share your OTP, card PIN or password with anyone, including us.<br>
        @endunless
        @if($unsubscribe)
          {{ $unsubscribe_note ?? ('You are receiving this because you agreed to offers from '.$name.'.') }} <a href="{{ $unsubscribe }}" style="color:#64748b;text-decoration:underline;">Unsubscribe</a><br>
        @endif
        @if(!empty($brand['address']))
          {{ $brand['address'] }}<br>
        @endif
        &copy; {{ date('Y') }} {{ $name }}@if(!empty($brand['legal_name'])) &middot; a product of {{ $brand['legal_name'] }}@else. All rights reserved.@endif
      </div>
    </td></tr>
  </table>
  <!--[if mso]></td></tr></table><![endif]-->
</td></tr>
</table>
@if(!empty($pixel))
<img src="{{ $pixel }}" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">
@endif
</body>
</html>
