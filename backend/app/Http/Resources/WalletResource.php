<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Domains\Wallet\Models\Wallet
 */
class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'owner_type' => $this->owner_type,
            'owner_id' => $this->owner_id,
            'owner' => $this->whenLoaded('owner', fn () => $this->owner ? [
                'id' => $this->owner->id,
                'name' => $this->owner->name,
                'email' => $this->owner->email ?? null,
            ] : null),
            'balance' => (string) $this->balance,
            'currency' => $this->currency,
            'status' => $this->status,
            // Credit fields — see Wallet::debitFloor()/creditUsed()/
            // creditAvailable()/availableToSpend() for what each derived
            // value means; 0 across the board for a wallet with no credit
            // granted, so this is additive and changes nothing for anyone
            // who hasn't been given credit.
            'credit_limit' => (string) $this->credit_limit,
            'credit_terms' => $this->credit_terms,
            'credit_next_due_at' => $this->credit_next_due_at?->toDateString(),
            'credit_status' => $this->credit_status,
            'credit_used' => $this->creditUsed(),
            'credit_available' => $this->creditAvailable(),
            'available_to_spend' => $this->availableToSpend(),
            // Interest built up on overdue credit and not yet charged or waived.
            'overdue_interest' => app(\App\Domains\Wallet\Services\CreditInterestService::class)->openSummary($this->resource),
            // Whether "Add money" credits the wallet at once (test servers only, see
            // WalletController::topup). When false the page sends agents to Offline payments.
            'instant_topup' => (bool) config('security.allow_simulated_payments') && (bool) config('security.allow_free_wallet_topup'),
        ];
    }
}
