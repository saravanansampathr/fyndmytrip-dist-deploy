<?php

namespace App\Domains\Suppliers\Adapters;

use App\Domains\Suppliers\DTOs\SearchResultItem;

/** Shared repricing for the demo "supplier B" adapters. */
final class MockSupplierB
{
    /**
     * Same products as the base mock, each 8% cheaper to 8% dearer
     * (fixed per product), with about one in seven left out.
     *
     * @param  SearchResultItem[]  $items
     * @return SearchResultItem[]
     */
    public static function reprice(string $code, array $items, callable $identity): array
    {
        $out = [];
        foreach ($items as $item) {
            $seed = crc32($code.'|'.$identity($item));
            if ($seed % 7 === 0) {
                continue;
            }
            $factor = 0.92 + (($seed >> 3) % 17) / 100;
            $args = get_object_vars($item);
            $args['supplierCode'] = $code;
            $args['netAmount'] = number_format((float) $item->netAmount * $factor, 2, '.', '');
            $args['raw'] = array_merge($item->raw, ['mock' => true, 'external_id' => $item->externalId, 'demo_supplier_b' => true]);
            $out[] = new SearchResultItem(...$args);
        }

        return $out;
    }
}
