<?php

namespace App\Domains\Marketing\Services;

use App\Domains\Marketing\Models\Lead;
use App\Domains\Marketing\Models\NewsletterSubscriber;
use App\Domains\Tenancy\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Saves a website lead for the CRM. When the visitor ticked "Send me deals and
 * offers", the email also joins the newsletter list; without that tick it is
 * used only for what they asked for (DPDP Act).
 */
class LeadRecorder
{
    public function record(Request $request, string $source, array $person, ?string $subject = null, ?string $subjectRef = null, ?int $userId = null): Lead
    {
        $tenant = $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        $consent = (bool) ($person['marketing_consent'] ?? false);
        $email = Str::lower(trim((string) $person['email']));

        $lead = Lead::query()->create([
            'tenant_id' => $tenant?->id,
            'source' => $source,
            'subject' => $subject ? Str::limit($subject, 188, '') : null,
            'subject_ref' => $subjectRef ? Str::limit($subjectRef, 100, '') : null,
            'name' => Str::limit(trim((string) $person['name']), 188, ''),
            'email' => $email,
            'phone' => isset($person['phone']) ? Str::limit(trim((string) $person['phone']), 30, '') : null,
            'marketing_consent' => $consent,
            'consent_at' => $consent ? now() : null,
            'user_id' => $userId ?? $request->user()?->id,
            'ip' => $request->ip(),
        ]);

        if ($consent) {
            NewsletterSubscriber::query()->updateOrCreate(
                ['tenant_id' => $tenant?->id, 'email' => $email],
                ['subscribed_at' => now(), 'unsubscribed_at' => null],
            );
        }

        return $lead;
    }
}
