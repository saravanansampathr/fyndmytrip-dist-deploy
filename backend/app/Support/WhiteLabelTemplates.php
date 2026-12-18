<?php

namespace App\Support;

use App\Domains\Tenancy\Models\Tenant;

/**
 * The template catalog (config/whitelabel_templates.php) and who may use which entry.
 *
 * Family "approved" holds the 24 templates built from the 12 approved FyndMyTrip designs
 * (tools/approved-ui/templates.json): audience "admin" is for FyndMyTrip's own site only,
 * audience "tenant" for white-label partners. Family "classic" is the older catalog, kept
 * so partners already on one of those keep it until they switch.
 */
class WhiteLabelTemplates
{
    /** FyndMyTrip's own default: the approved D01 "FyndMyTrip Signature". */
    public const MASTER_DEFAULT = 101;

    /** A partner that never picked one keeps the original look (Classic Navy). */
    public const PARTNER_DEFAULT = 1;

    public static function all(): array
    {
        return config('whitelabel_templates');
    }

    public static function find(?int $id): ?array
    {
        if (! $id) {
            return null;
        }
        foreach (self::all() as $tpl) {
            if ($tpl['id'] === $id) {
                return $tpl;
            }
        }

        return null;
    }

    /** Templates a white-label partner may choose: everything but FyndMyTrip's own. */
    public static function partnerIds(): array
    {
        return array_column(array_filter(self::all(), fn ($t) => ($t['audience'] ?? 'tenant') !== 'admin'), 'id');
    }

    /** Templates FyndMyTrip's own site (the master tenant) may choose: all of them. */
    public static function masterIds(): array
    {
        return array_column(self::all(), 'id');
    }

    /**
     * The template a tenant's site shows: its own choice, else the nearest white-label
     * partner's (an agent under a partner looks like the partner), else FyndMyTrip's.
     */
    public static function resolve(?Tenant $tenant): array
    {
        $seen = 0;
        $t = $tenant;
        while ($t && $seen++ < 8) {
            if ($tpl = self::find($t->template_id)) {
                return $tpl;
            }
            if ($t->type === Tenant::TYPE_WHITE_LABEL) {
                return self::find(self::PARTNER_DEFAULT) ?? self::all()[0];
            }
            if ($t->type === Tenant::TYPE_MASTER || ! $t->parent_tenant_id) {
                break;
            }
            $t = $t->parent;
        }
        $master = $t && $t->type === Tenant::TYPE_MASTER ? $t : Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();

        return self::find($master?->template_id) ?? self::find(self::MASTER_DEFAULT) ?? self::all()[0];
    }
}
