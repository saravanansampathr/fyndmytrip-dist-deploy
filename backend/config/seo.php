<?php

return [
    // Whether search engines may index the sites this API serves (the main
    // site and every white-label partner's site). Leave on for the live site.
    // On the demo set SEO_ALLOW_INDEXING=false: every page then says
    // "noindex", so demo copies never compete with fyndmytrip.com in Google.
    'allow_indexing' => filter_var(env('SEO_ALLOW_INDEXING', true), FILTER_VALIDATE_BOOL),

    // Minutes the page data for one URL is kept before it is read again.
    'cache_minutes' => (int) env('SEO_CACHE_MINUTES', 10),
];
