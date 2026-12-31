<?php

namespace App\Support\Ledger;

use LogicException;

/**
 * Money records that are written once and never changed or deleted through
 * the application: wallet ledger rows, invoices and credit notes, and
 * commission credits (audit ACC-20, 30 Dec 2026).
 *
 * A correction is a new row (a reversing ledger entry, a credit note), so the
 * books always show what happened and when. A model may name columns that
 * may still be filled in once afterwards (for example a commission credit's
 * reversal fields) in $appendOnlyFillLater; those can go from empty to a
 * value, never be changed again.
 *
 * Bulk query-builder statements (DB::table) bypass this on purpose: the only
 * one is the legacy-import rollback, which removes a whole imported batch.
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(function ($model) {
            $allowed = property_exists($model, 'appendOnlyFillLater') ? $model->appendOnlyFillLater : [];
            foreach (array_keys($model->getDirty()) as $column) {
                $was = $model->getOriginal($column);
                if (! in_array($column, $allowed, true) || ($was !== null && $was !== '')) {
                    throw new LogicException(class_basename($model)." #{$model->getKey()} is a money record and cannot be changed ({$column}). Add a correcting entry instead.");
                }
            }
        });

        static::deleting(function ($model) {
            throw new LogicException(class_basename($model)." #{$model->getKey()} is a money record and cannot be deleted. Add a correcting entry instead.");
        });
    }
}
