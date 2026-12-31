<?php

namespace App\Domains\Auth\Support;

/**
 * Ready-made roles for a partner's own staff logins (gaps-4, like TripJack's sub-user roles).
 * Each sets the login's rights (permission_overrides) and which bookings it sees.
 * A partner admin can still fine-tune rights one by one afterwards.
 */
final class PartnerStaffRoles
{
    /** key => [label, what it does, grant, revoke, bookings scope] */
    public const ROLES = [
        'accounts' => ['Accounts', 'Wallet, deposits, statements and invoices; cannot make bookings.',
            ['wallet.view', 'wallet.topup', 'payments.offline.submit', 'booking.view'], ['booking.create', 'booking.cancel'], 'all'],
        'counter_quotes' => ['Counter staff: quotes only', 'Searches and sends quotations; cannot book, pay or add money.',
            ['booking.view'], ['booking.create', 'booking.cancel', 'wallet.topup', 'payments.offline.submit'], 'own'],
        'counter_own' => ['Counter staff: books, sees own bookings', 'Books and manages only the bookings this login made.',
            ['booking.view', 'booking.create'], ['wallet.topup', 'payments.offline.submit'], 'own'],
        'counter_all' => ['Counter staff: books, sees all bookings', "Books and manages every booking of the account.",
            ['booking.view', 'booking.create', 'booking.cancel'], ['wallet.topup', 'payments.offline.submit'], 'all'],
    ];

    public static function view(): array
    {
        return collect(self::ROLES)->map(fn ($r, $k) => ['key' => $k, 'label' => $r[0], 'description' => $r[1]])->values()->all();
    }
}
