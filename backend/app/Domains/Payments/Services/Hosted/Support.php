<?php

namespace App\Domains\Payments\Services\Hosted;

use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;

/** Small helpers the three hosted gateways share. */
trait Support
{
    public static function isLiveMode(array $c): bool
    {
        return in_array(strtolower(trim((string) ($c['mode'] ?? ''))), ['live', 'production', 'prod'], true);
    }

    /** Amount in rupees with two decimals, as the gateways want it. */
    protected function rupees(PaymentTransaction $txn): string
    {
        return number_format((float) ($txn->charge_amount ?? $txn->amount), 2, '.', '');
    }

    /** Our order id: letters and digits only, unique per attempt, short enough for every gateway. */
    protected function orderId(PaymentTransaction $txn): string
    {
        return 'FMT'.$txn->id.'T'.base_convert((string) time(), 10, 36);
    }

    protected function creds(PaymentGatewayConfig $config): array
    {
        return $config->credentials_encrypted ?? [];
    }

    /** A page that posts a form to the gateway as soon as it opens (button too, if scripts are off). */
    protected function autoPost(string $action, array $fields, string $brand = ''): string
    {
        $inputs = '';
        foreach ($fields as $k => $v) {
            $inputs .= '<input type="hidden" name="'.e($k).'" value="'.e((string) $v).'">';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>Opening the payment page</title><style>body{font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:90vh;color:#1e1c66}button{background:#ff234f;color:#fff;border:0;border-radius:10px;padding:12px 22px;font-size:16px}</style></head>'
            .'<body><form id="f" method="post" action="'.e($action).'">'.$inputs
            .'<p>Opening the secure payment page'.($brand ? ' for '.e($brand) : '').'…</p><noscript><button type="submit">Continue to pay</button></noscript></form>'
            .'<script>document.getElementById("f").submit()</script></body></html>';
    }
}
