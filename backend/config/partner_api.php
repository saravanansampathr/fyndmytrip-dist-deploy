<?php

/*
| Partner (Connect) API settings — see docs/partner-api/ROADMAP.md.
|
| environment: which kind of partner key this server accepts. The live API
| (api.fyndmytrip.com) is "live"; the demo API is "test", so a partner's test
| key reaches only test suppliers and the demo wallet, and a live key only
| works on the live server. Set PARTNER_API_ENVIRONMENT=test in the demo
| server's .env.
|
| idempotency_hours: how long a partner's Idempotency-Key is remembered, so a
| resent hold, confirm or cancel answers the first result instead of doing
| the work again.
*/
return [
    'environment' => env('PARTNER_API_ENVIRONMENT', 'live') === 'test' ? 'test' : 'live',
    'idempotency_hours' => (int) env('PARTNER_API_IDEMPOTENCY_HOURS', 24),
];
