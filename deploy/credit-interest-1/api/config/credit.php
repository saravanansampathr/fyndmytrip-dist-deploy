<?php

/*
 * Partner credit (Partner terms, Dec 29 2026): credit not paid by its due date
 * carries interest at 18% a year (1.5% a month) from the due date until it is paid.
 * Interest builds up daily (credit:accrue-interest); staff charge or waive it on the
 * Credit page. 0 stops new interest.
 */
return [
    'overdue_interest_percent' => (float) env('CREDIT_OVERDUE_INTEREST_PERCENT', 18),
];
