<?php

namespace App\Domains\Crm\Services;

use App\Domains\Crm\Models\LeadActivity;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Quotes\Models\Quote;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Works a lead through the CRM: who may see it, stage changes, assignment,
 * notes and follow-ups, turning it into a prospect and a quote. Every change
 * writes a line on the lead's history (lead_activities), so the history is the
 * audit of who did what and when.
 *
 * Who sees leads: FyndMyTrip staff (super admin, staff) see every lead; a
 * white-label partner admin sees only the leads of its own account.
 */
class LeadPipelineService
{
    /** Stages staff may pick by hand. "won" is set by a paid payment request (or by hand for money taken outside the site). */
    public const MANUAL_STAGES = [Lead::STAGE_NEW, Lead::STAGE_CONTACTED, Lead::STAGE_PROSPECT, Lead::STAGE_QUOTED, Lead::STAGE_WON, Lead::STAGE_LOST];

    public static function canUse(?User $user): bool
    {
        return $user && ($user->isPlatformStaff() || $user->role === User::ROLE_PARTNER_ADMIN);
    }

    public function visible(User $user): Builder
    {
        abort_unless(self::canUse($user), 403, 'Only staff and partner admins can see leads.');

        return Lead::query()->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id));
    }

    public function find(User $user, int $id): Lead
    {
        return $this->visible($user)->findOrFail($id);
    }

    public function log(Lead $lead, ?User $by, string $kind, ?string $body = null, array $meta = []): LeadActivity
    {
        $row = LeadActivity::query()->create([
            'lead_id' => $lead->id, 'user_id' => $by?->id, 'kind' => mb_substr($kind, 0, 30),
            'body' => $body !== null ? mb_substr($body, 0, 5000) : null, 'meta' => $meta ?: null, 'created_at' => now(),
        ]);
        $lead->forceFill(['last_activity_at' => now()])->saveQuietly();

        return $row;
    }

    /** People a lead can be given to: active staff of the lead's account (FyndMyTrip staff for FyndMyTrip's own leads). */
    public function assignable(User $user, ?Lead $lead = null): array
    {
        $tenantId = $lead?->tenant_id ?? $user->tenant_id;
        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('id');
        $roles = ((int) $tenantId === (int) $master || ! $tenantId)
            ? [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF]
            : [User::ROLE_PARTNER_ADMIN, User::ROLE_STAFF_USER];

        return User::query()->whereIn('role', $roles)->where('status', User::STATUS_ACTIVE)
            ->when($tenantId && (int) $tenantId !== (int) $master, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('name')->limit(300)->get(['id', 'name', 'email', 'role'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role])->all();
    }

    /**
     * Change stage, owner, follow-up, service or value. $d keys are optional:
     * stage, lost_reason, assigned_to, follow_up_at, follow_up_note, module, estimated_value, details.
     */
    public function update(Lead $lead, User $by, array $d): Lead
    {
        return DB::transaction(function () use ($lead, $by, $d) {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);

            if (array_key_exists('assigned_to', $d) && (int) ($d['assigned_to'] ?? 0) !== (int) $lead->assigned_to) {
                $to = $d['assigned_to'] ? User::query()->find($d['assigned_to']) : null;
                if ($to && ! in_array($to->id, array_column($this->assignable($by, $lead), 'id'), true)) {
                    throw ValidationException::withMessages(['assigned_to' => 'Pick someone from this account\'s staff.']);
                }
                $lead->assigned_to = $to?->id;
                $this->log($lead, $by, 'assign', $to ? "Given to {$to->name}" : 'Unassigned', ['user_id' => $to?->id]);
                if ($to && $to->id !== $by->id && class_exists(\App\Domains\Notifications\Services\InAppNotifier::class)) {
                    app(\App\Domains\Notifications\Services\InAppNotifier::class)->notify($to, 'lead_assigned', "Lead for you: {$lead->name}",
                        trim(($lead->subject ? $lead->subject.' · ' : '').$lead->email), '/admin/leads/'.$lead->id, 'lead', $lead->id);
                }
            }

            if (array_key_exists('follow_up_at', $d)) {
                $when = $d['follow_up_at'] ? \Illuminate\Support\Carbon::parse($d['follow_up_at']) : null;
                if ((string) $when !== (string) $lead->follow_up_at) {
                    $lead->follow_up_at = $when;
                    $details = $lead->details ?? [];
                    unset($details['follow_up_reminded_at']);
                    $lead->details = $details;
                    $this->log($lead, $by, 'follow_up', $when ? 'Follow up on '.$when->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d M Y, h:i A').($d['follow_up_note'] ?? null ? ': '.$d['follow_up_note'] : '') : 'Follow-up cleared', ['at' => $when?->toIso8601String()]);
                }
            }

            foreach (['module', 'estimated_value'] as $k) {
                if (array_key_exists($k, $d)) {
                    $lead->{$k} = $d[$k];
                }
            }
            if (array_key_exists('details', $d) && is_array($d['details'])) {
                $lead->details = array_merge($lead->details ?? [], array_intersect_key($d['details'], array_flip(['travel_date', 'return_date', 'travellers', 'destination', 'budget', 'requirements'])));
            }

            if (! empty($d['stage']) && $d['stage'] !== $lead->stage) {
                $this->moveTo($lead, $by, $d['stage'], $d['lost_reason'] ?? null);
            }
            $lead->save();

            return $lead->fresh();
        });
    }

    /** Stage change with its date and a history line. Lost needs a reason. */
    public function moveTo(Lead $lead, ?User $by, string $stage, ?string $reason = null): void
    {
        if (! in_array($stage, Lead::STAGES, true)) {
            throw ValidationException::withMessages(['stage' => 'Unknown stage.']);
        }
        if ($stage === Lead::STAGE_LOST && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['lost_reason' => 'Say why the lead was lost, so the team can learn from it.']);
        }
        $from = $lead->stage;
        $lead->stage = $stage;
        if ($stage === Lead::STAGE_PROSPECT && ! $lead->prospect_at) {
            $lead->prospect_at = now();
        }
        if ($stage === Lead::STAGE_WON) {
            $lead->won_at = now();
            $lead->lost_at = null;
            $lead->lost_reason = null;
        }
        if ($stage === Lead::STAGE_LOST) {
            $lead->lost_at = now();
            $lead->lost_reason = mb_substr(trim((string) $reason), 0, 191);
        }
        if (! in_array($stage, [Lead::STAGE_WON, Lead::STAGE_LOST], true)) {
            $lead->lost_at = null;
        }
        $lead->save();
        $this->log($lead, $by, 'stage', self::stageLabel($from).' → '.self::stageLabel($stage).($stage === Lead::STAGE_LOST ? ': '.$lead->lost_reason : ''), ['from' => $from, 'to' => $stage]);
    }

    /** Move forward only (a later payment request never pulls a won lead back). */
    public function advance(Lead $lead, ?User $by, string $stage): void
    {
        $order = array_flip(Lead::STAGES);
        if ($lead->isClosed() || ($order[$stage] ?? 0) <= ($order[$lead->stage] ?? 0)) {
            return;
        }
        $this->moveTo($lead, $by, $stage);
    }

    public function note(Lead $lead, User $by, string $kind, string $body): LeadActivity
    {
        if (! in_array($kind, LeadActivity::MANUAL_KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Pick note, call, email, WhatsApp or meeting.']);
        }
        $row = $this->log($lead, $by, $kind, $body);
        if ($lead->stage === Lead::STAGE_NEW && in_array($kind, ['call', 'email', 'whatsapp', 'meeting'], true)) {
            $this->moveTo($lead, $by, Lead::STAGE_CONTACTED);
        }

        return $row;
    }

    /**
     * A draft quote for the lead, with one line per item: pass_through (embassy fee or other
     * amount paid on the customer's behalf), supplier_cost and service_charge (ours; GST on it).
     * The quote opens in CRM → Quotes to refine, share and send.
     *
     * @param  array<int, array{title: string, module?: string, travel_date?: ?string, pax?: int, pass_through?: float, supplier_cost?: float, service_charge: float}>  $items
     */
    public function createQuote(Lead $lead, User $by, string $title, array $items, ?string $validUntil = null, ?string $notes = null): Quote
    {
        return DB::transaction(function () use ($lead, $by, $title, $items, $validUntil, $notes) {
            $rate = \App\Domains\Visa\Services\VisaServiceFee::gstPercent() ?: 18.0;
            $quote = Quote::create([
                'tenant_id' => $lead->tenant_id ?? $by->tenant_id, 'user_id' => $by->id, 'title' => mb_substr($title, 0, 191),
                'customer_name' => $lead->name, 'customer_email' => $lead->email, 'customer_phone' => $lead->phone, 'currency' => 'INR',
                'notes' => $notes, 'valid_until' => $validUntil ?: now()->addDays(3)->toDateString(), 'status' => 'draft',
            ]);
            foreach (array_values($items) as $i => $it) {
                $pass = round((float) ($it['pass_through'] ?? 0), 2);
                $cost = round((float) ($it['supplier_cost'] ?? 0), 2);
                $fee = round((float) ($it['service_charge'] ?? 0), 2);
                $gst = round($fee * $rate / 100, 2);
                $quote->items()->create([
                    'sort' => $i, 'module' => $it['module'] ?? ($lead->module ?: self::moduleFor($lead)), 'title' => mb_substr($it['title'], 0, 191),
                    'travel_date' => $it['travel_date'] ?? null, 'pax' => (int) ($it['pax'] ?? 1),
                    'net_amount' => number_format($pass + $cost, 2, '.', ''), 'markup_type' => 'flat', 'markup_value' => number_format($fee + $gst, 2, '.', ''),
                    'markup_amount' => number_format($fee + $gst, 2, '.', ''), 'sell_amount' => number_format($pass + $cost + $fee + $gst, 2, '.', ''),
                    'details' => ['pass_through' => $pass, 'supplier_cost' => $cost, 'service_charge' => $fee, 'gst_rate' => $rate, 'gst_amount' => $gst, 'lead_id' => $lead->id],
                ]);
            }
            $quote->recalc();
            $quote->save();
            $lead->forceFill(['quote_id' => $quote->id])->save();
            $this->log($lead, $by, 'quote', "Quote {$quote->code} made: ".number_format((float) $quote->sell_total, 2), ['quote_id' => $quote->id]);
            $this->advance($lead, $by, Lead::STAGE_QUOTED);

            return $quote;
        });
    }

    /** The service a lead is about, from where it came in. */
    public static function moduleFor(Lead $lead): string
    {
        return match ($lead->source) {
            Lead::SOURCE_VISA_CHECKLIST, Lead::SOURCE_VISA_APPLY => 'visa',
            Lead::SOURCE_HOLIDAY_ITINERARY => 'holiday',
            default => $lead->module ?: 'holiday',
        };
    }

    public static function stageLabel(?string $stage): string
    {
        return [
            Lead::STAGE_NEW => 'New', Lead::STAGE_CONTACTED => 'Contacted', Lead::STAGE_PROSPECT => 'Prospect', Lead::STAGE_QUOTED => 'Quoted',
            Lead::STAGE_PAYMENT_REQUESTED => 'Payment requested', Lead::STAGE_WON => 'Won', Lead::STAGE_LOST => 'Lost',
        ][$stage] ?? (string) $stage;
    }
}
