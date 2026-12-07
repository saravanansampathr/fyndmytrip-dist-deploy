<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $quote->code }} · Travel quote</title>
<style>
    @page { margin: 24px 30px; }
    * { box-sizing: border-box; }
    body { font-family: 'Helvetica', 'DejaVu Sans', sans-serif; color: #1e293b; margin: 0; font-size: 11px; line-height: 1.5; }
    table { border-collapse: collapse; width: 100%; }
    .brand-name { font-size: 22px; font-weight: bold; color: #0b2545; }
    .logo-img { height: 36px; }
    .company { text-align: right; font-size: 9.5px; color: #475569; }
    .company strong { color: #0b2545; font-size: 11px; }
    .banner { margin-top: 12px; background: #0b2545; color: #fff; padding: 14px 16px; border-radius: 4px; }
    .banner .t { font-size: 16px; font-weight: bold; }
    .banner .s { font-size: 9.5px; color: #cbd5e1; }
    .banner .amt { text-align: right; font-size: 18px; font-weight: bold; }
    .meta td { padding: 8px 0 0; font-size: 10px; color: #475569; }
    .meta b { color: #0b2545; }
    .item { margin-top: 12px; border: 1px solid #e2e8f0; border-radius: 4px; }
    .item-head td { padding: 8px 12px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
    .tag { display: inline-block; font-size: 8.5px; text-transform: uppercase; color: #14b8a6; font-weight: bold; letter-spacing: .4px; }
    .item-title { font-size: 12.5px; font-weight: bold; color: #0b2545; }
    .item-sub { font-size: 9.5px; color: #64748b; }
    .price { text-align: right; font-size: 13px; font-weight: bold; color: #0b2545; white-space: nowrap; }
    .facts td { padding: 6px 12px; font-size: 9.5px; vertical-align: top; width: 25%; }
    .facts .k { color: #94a3b8; font-size: 8.5px; text-transform: uppercase; }
    .total td { padding: 10px 12px; font-size: 13px; font-weight: bold; color: #0b2545; border-top: 2px solid #0b2545; }
    .notes { margin-top: 14px; padding: 10px 12px; background: #fffbeb; border: 1px solid #fde68a; font-size: 10px; }
    ol.terms { margin: 8px 0 0; padding-left: 14px; }
    ol.terms li { font-size: 8.5px; color: #64748b; margin-bottom: 3px; }
    .cta { margin-top: 14px; font-size: 10px; }
    .cta a { color: #e11d48; font-weight: bold; }
    .footer { margin-top: 18px; padding-top: 8px; border-top: 1px solid #e2e8f0; font-size: 8.5px; color: #94a3b8; text-align: center; }
</style>
</head>
<body>
    <table>
        <tr>
            <td style="width:55%">
                @if($logo ?? null)<img src="{{ $logo }}" class="logo-img">@else<div class="brand-name">{{ $brandName }}</div>@endif
            </td>
            <td class="company">
                <strong>{{ $brandName }}</strong><br>@if(\App\Support\TenantMailBranding::productOf($tenant ?? null))<span style="font-size:8px;color:#64748b;">{{ ucfirst(\App\Support\TenantMailBranding::productOf($tenant ?? null)) }}</span><br>@endif
                @if($view['agency']['phone']){{ $view['agency']['phone'] }}<br>@endif
                @if($view['agency']['email']){{ $view['agency']['email'] }}<br>@endif
                @if($tenant?->business_address){{ $tenant->business_address }}@endif
            </td>
        </tr>
    </table>

    <div class="banner">
        <table><tr>
            <td><div class="s">TRAVEL QUOTE · {{ $quote->code }}</div><div class="t">{{ $quote->title }}</div>
                <div class="s">Prepared for {{ $quote->customer_name ?: 'you' }} by {{ $view['agency']['agent_name'] }} on {{ $quote->created_at->format('d M Y') }}</div></td>
            <td class="amt">{{ $quote->currency }} {{ number_format((float) $quote->sell_total, 2) }}<div class="s">total for all options</div></td>
        </tr></table>
    </div>
    <table class="meta"><tr>
        <td>Valid until: <b>{{ $quote->valid_until ? $quote->valid_until->format('d M Y') : 'On request' }}</b></td>
        <td style="text-align:right">Options: <b>{{ count($view['items']) }}</b></td>
    </tr></table>

    @foreach($view['items'] as $it)
        <div class="item">
            <table class="item-head"><tr>
                <td><span class="tag">{{ $it['option_label'] ? $it['option_label'].' · ' : '' }}{{ ucfirst($it['module']) }}</span>
                    <div class="item-title">{{ $it['title'] }}</div>
                    <div class="item-sub">{{ $it['subtitle'] }}@if($it['travel_date']) · {{ \Carbon\Carbon::parse($it['travel_date'])->format('D, d M Y') }}@endif · {{ $it['pax'] }} {{ $it['pax'] == 1 ? 'traveller' : 'travellers' }}</div></td>
                <td class="price">{{ $quote->currency }} {{ number_format((float) $it['price'], 2) }}</td>
            </tr></table>
            @php $facts = collect($it['details'])->filter(fn ($v) => is_scalar($v) && $v !== '')->take(8)->all(); @endphp
            @if($facts)
                <table class="facts"><tr>
                    @foreach($facts as $k => $v)
                        <td><div class="k">{{ str_replace('_', ' ', $k) }}</div>{{ $v }}</td>
                        @if($loop->iteration % 4 === 0 && ! $loop->last)</tr><tr>@endif
                    @endforeach
                </tr></table>
            @endif
        </div>
    @endforeach

    <table><tr class="total"><td>Total</td><td style="text-align:right">{{ $quote->currency }} {{ number_format((float) $quote->sell_total, 2) }}</td></tr></table>

    @if($quote->notes)<div class="notes">{!! nl2br(e($quote->notes)) !!}</div>@endif

    <div class="cta">View, choose options and accept online: <a href="{{ $quote->shareUrl() }}">{{ $quote->shareUrl() }}</a></div>

    <ol class="terms">
        <li>Prices include taxes and fees unless stated. Fares and availability are confirmed only at the time of booking and may change.</li>
        <li>No seats or rooms are held by this quote. Cancellation and change rules of each airline, hotel or operator apply.</li>
        <li>Passport, visa and travel insurance requirements are the traveller's responsibility.</li>
    </ol>
    <div class="footer">Generated {{ $generatedAt }} · {{ $brandName }}</div>
</body>
</html>
