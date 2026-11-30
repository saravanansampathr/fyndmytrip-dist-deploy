<?php

namespace App\Domains\Automation\Services;

use App\Domains\Booking\Models\Booking;
use App\Models\User;

/**
 * Explainable risk score (0-100) for a booking, from signals travel
 * companies use to spot fraud and costly mistakes: a much higher value
 * than this account usually books, travel within a day, a new or guest
 * login, many travellers, a throwaway email domain, several failed tries
 * just before, and an international trip booked last minute. Every point
 * comes with its reason, so staff can see why a booking was flagged.
 */
class BookingRiskScorer
{
    public const DISPOSABLE = ['mailinator.com', 'yopmail.com', 'guerrillamail.com', 'tempmail.com', '10minutemail.com', 'trashmail.com', 'sharklasers.com', 'getnada.com', 'temp-mail.org', 'dispostable.com'];

    /** @return array{score:int, reasons:array<int,string>} */
    public function score(Booking $b, ?float $typicalValue = null): array
    {
        $score = 0;
        $why = [];
        $add = function (int $pts, string $reason) use (&$score, &$why) {
            $score += $pts;
            $why[] = $reason;
        };

        $value = (float) $b->total_amount;
        if ($typicalValue && $typicalValue > 0 && $value > $typicalValue * 4) {
            $add(25, 'Value is '.round($value / $typicalValue, 1).'× this account\'s usual booking');
        } elseif ($value >= 300000) {
            $add(15, 'High value booking');
        }

        if ($b->travel_date_start) {
            $hours = now()->diffInHours($b->travel_date_start->copy()->startOfDay(), false);
            if ($hours <= 24) {
                $add($b->is_international ? 25 : 15, ($b->is_international ? 'International trip' : 'Trip').' starts within a day');
            }
        }

        $user = $b->relationLoaded('createdBy') ? $b->createdBy : $b->createdBy()->first();
        if (! $user || ($user->is_guest ?? false)) {
            $add(10, 'Guest checkout');
        } elseif ($user->created_at && $user->created_at->gt(now()->subDay()) && $user->role === User::ROLE_CUSTOMER) {
            $add(10, 'Login created less than a day ago');
        }

        if ((int) $b->passenger_count >= 7) {
            $add(10, $b->passenger_count.' travellers in one booking');
        }

        $domain = strtolower((string) substr(strrchr((string) $b->contact_email, '@') ?: '', 1));
        if ($domain && in_array($domain, self::DISPOSABLE, true)) {
            $add(25, 'Throwaway email address');
        }

        $failed = Booking::withoutTenantScope()->where('id', '!=', $b->id)->where('status', Booking::STATUS_FAILED)
            ->where('created_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->where(fn ($w) => $b->contact_email ? $w->where('contact_email', $b->contact_email) : $w->whereRaw('1=0'))
                ->orWhere(fn ($w) => $b->created_by_user_id ? $w->where('created_by_user_id', $b->created_by_user_id) : $w->whereRaw('1=0')))
            ->count();
        if ($failed >= 2) {
            $add(20, $failed.' failed bookings in the last day');
        }

        return ['score' => min(100, $score), 'reasons' => $why];
    }
}
