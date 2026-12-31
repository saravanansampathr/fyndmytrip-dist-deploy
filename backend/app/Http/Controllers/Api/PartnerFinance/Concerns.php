<?php

namespace App\Http\Controllers\Api\PartnerFinance;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Shared checks for the partner finance pages (gaps-1):
 *  - finance(): FyndMyTrip's own finance team (platform staff who may approve deposits).
 *  - partner(): a partner login (agent, sub-agent, white-label admin, staff user, API user)
 *    that may see its wallet.
 */
trait Concerns
{
    protected function isFinance(User $user): bool
    {
        return $user->isPlatformStaff() && $user->hasPermission('payments.offline.review');
    }

    protected function finance(User $user): void
    {
        abort_unless($this->isFinance($user), 403, 'Only the FyndMyTrip finance team can do this.');
    }

    protected function partner(User $user): void
    {
        abort_if($user->isPlatformStaff() || $user->role === User::ROLE_CUSTOMER, 403, 'This page is for partner logins.');
        abort_unless($user->hasPermission('wallet.view'), 403, 'Missing required permission: wallet.view');
    }

    protected function csvResponse(string $file, Collection $rows)
    {
        $out = fopen('php://temp', 'r+');
        $first = $rows->first();
        if ($first) {
            \App\Support\Security\CsvSafe::put($out, array_map(fn ($k) => ucfirst(str_replace('_', ' ', $k)), array_keys($first)));
            foreach ($rows as $r) {
                \App\Support\Security\CsvSafe::put($out, array_map(fn ($v) => is_bool($v) ? ($v ? 'yes' : 'no') : (is_array($v) ? json_encode($v) : $v), array_values($r)));
            }
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => "attachment; filename=\"{$file}\""]);
    }
}
