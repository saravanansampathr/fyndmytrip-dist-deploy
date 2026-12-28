<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Models\TenantHierarchyClosure;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\WhatsApp\Models\WhatsAppContact;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides who a chat is with, so every message and booking lands on one record:
 *
 *  1. an agent: a login of an agent, sub-agent or partner company under this
 *     business with this mobile number, or the company's support number;
 *  2. a traveller who already has an account here with this number;
 *  3. otherwise a new traveller (pax) record is opened for the chat: the same
 *     kind of account guest checkout makes (no password, no email, no phone, so
 *     it never blocks the person signing up later with this number). When they
 *     do sign up, the chat moves to their real account by itself.
 *
 * Runs once per chat; staff can correct it in the inbox.
 */
class ContactLinker
{
    public const AGENT_ROLES = [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_STAFF_USER];

    public function link(WhatsAppConversation $conv): WhatsAppConversation
    {
        if ($conv->contact_type !== null) {
            return $this->upgradeGuest($conv);
        }
        try {
            $tenantIds = $this->tenantsUnder($conv->tenant_id);

            if ($agent = $this->agentLogin($conv->wa_id, $tenantIds)) {
                $conv->forceFill(['contact_type' => WhatsAppConversation::CONTACT_AGENT, 'user_id' => $agent->id, 'agent_tenant_id' => $agent->tenant_id])->save();

                return $conv;
            }
            if ($agentTenantId = $this->agentCompany($conv->wa_id, $tenantIds, $conv->tenant_id)) {
                $conv->forceFill(['contact_type' => WhatsAppConversation::CONTACT_AGENT, 'agent_tenant_id' => $agentTenantId])->save();

                return $conv;
            }

            $userId = $conv->user_id ?: $this->customerId($conv->wa_id, $conv->tenant_id) ?: $this->newTraveller($conv)?->id;
            $conv->forceFill(['contact_type' => WhatsAppConversation::CONTACT_CUSTOMER, 'user_id' => $userId])->save();
        } catch (Throwable $e) {
            Log::warning('WhatsApp contact for chat '.$conv->id.' not linked: '.$e->getMessage());
        }

        return $conv;
    }

    /** A chat on a guest pax record moves to the person's real account once one has this number. */
    protected function upgradeGuest(WhatsAppConversation $conv): WhatsAppConversation
    {
        if ($conv->contact_type !== WhatsAppConversation::CONTACT_CUSTOMER || ! $conv->user_id) {
            return $conv;
        }
        $guest = User::query()->whereKey($conv->user_id)->value('is_guest');
        if ($guest && ($real = $this->customerId($conv->wa_id, $conv->tenant_id))) {
            $conv->forceFill(['user_id' => $real])->save();
        }

        return $conv;
    }

    /**
     * This business and every company under it. The platform (master) has
     * everyone under it, so null: no limit.
     *
     * @return array<int, int>|null
     */
    public function tenantsUnder(?int $tenantId): ?array
    {
        if (! $tenantId) {
            return [];
        }
        if (Tenant::query()->whereKey($tenantId)->value('type') === Tenant::TYPE_MASTER) {
            return null;
        }
        $ids = TenantHierarchyClosure::query()->where('ancestor_tenant_id', $tenantId)->pluck('descendant_tenant_id')->all();

        return array_values(array_unique(array_merge([$tenantId], array_map('intval', $ids))));
    }

    protected function agentLogin(string $waId, ?array $tenantIds): ?User
    {
        $q = User::query()->whereIn('role', self::AGENT_ROLES)->when($tenantIds !== null, fn ($w) => $w->whereIn('tenant_id', $tenantIds));

        return $this->byPhone($q, 'phone', $waId)->first();
    }

    protected function agentCompany(string $waId, ?array $tenantIds, ?int $own): ?int
    {
        $ids = $tenantIds === null ? null : array_values(array_diff($tenantIds, [$own]));
        if ($ids === []) {
            return null;
        }
        $q = Tenant::query()->where('id', '!=', (int) $own)->when($ids !== null, fn ($w) => $w->whereIn('id', $ids));
        $match = $this->byPhone($q, 'support_phone', $waId);

        return $match->count() === 1 ? (int) $match->first()->id : null;
    }

    protected function customerId(string $waId, ?int $tenantId): ?int
    {
        $match = $this->byPhone(User::query()->where('role', User::ROLE_CUSTOMER)->where(fn ($g) => $g->where('is_guest', false)->orWhereNull('is_guest'))->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId)), 'phone', $waId);

        return $match->count() === 1 ? (int) $match->first()->id : null;
    }

    /** Rows whose phone column is the same number however it was typed. */
    protected function byPhone($query, string $column, string $waId): \Illuminate\Support\Collection
    {
        $tail = PhoneNumber::tail($waId);
        if (strlen($tail) < 10) {
            return collect();
        }

        return $query->whereRaw(PhoneNumber::digitsSql($column).' like ?', ['%'.$tail])->limit(5)->get()
            ->filter(fn ($row) => PhoneNumber::same((string) $row->{$column}, $waId))->values();
    }

    protected function newTraveller(WhatsAppConversation $conv): ?User
    {
        if (! $conv->tenant_id || ! config('whatsapp.contacts.create_travellers', true)) {
            return null;
        }
        $name = $conv->profile_name
            ?: WhatsAppContact::query()->where('tenant_id', $conv->tenant_id)->where('wa_id', $conv->wa_id)->value('name')
            ?: 'WhatsApp +'.$conv->wa_id;

        return DB::transaction(function () use ($conv, $name) {
            $user = new User([
                'tenant_id' => $conv->tenant_id,
                'name' => mb_substr($name, 0, 120),
                'email' => null,
                'phone' => null, // phones are unique per business: leave it free for their own sign-up
                'password_hash' => null,
                'role' => User::ROLE_CUSTOMER,
                'status' => User::STATUS_ACTIVE,
            ]);
            $user->is_guest = true; // no password: they sign up or book as a guest to get one
            $user->save();
            Wallet::create(['tenant_id' => $conv->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $user->id]);

            return $user;
        });
    }
}
