<?php

namespace App\Http\Controllers\Api;

use App\Domains\Marketing\Models\Lead;
use App\Domains\Marketing\Services\LeadRecorder;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Visa\Models\VisaProduct;
use App\Http\Controllers\Controller;
use App\Support\TenantMailBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * "Email me this checklist" on the Visa page: the documents for one country
 * (resources/visa/checklists.json, or the listed visa's own list) sent to the
 * visitor, and a lead for the CRM with the country.
 */
class VisaChecklistController extends Controller
{
    public function send(Request $request, string $cc)
    {
        $cc = strtoupper($cc);
        abort_unless(preg_match('/^[A-Z]{2}$/', $cc), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', \App\Support\Security\SafeText::PERSON],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{6,20}$/'],
            'marketing_consent' => ['nullable', 'boolean'],
            'visa_product_id' => ['nullable', 'integer'],
        ]);

        $catalogue = json_decode((string) @file_get_contents(resource_path('visa/checklists.json')), true) ?: [];
        $country = $catalogue[$cc] ?? null;
        $product = ! empty($data['visa_product_id'])
            ? VisaProduct::query()->where('status', VisaProduct::STATUS_ACTIVE)->whereNull('tenant_id')
                ->where('destination_country', $cc)->find($data['visa_product_id'])
            : null;
        abort_if(! $country && ! $product, 404, 'No checklist for this country yet.');
        $name = $product?->destination_country_name ?? $country['name'];

        app(LeadRecorder::class)->record($request, Lead::SOURCE_VISA_CHECKLIST, $data, $name, $cc);

        $site = $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        $brand = TenantMailBranding::resolve($site);
        $brandName = $brand['brand_name'] ?? config('app.name');
        $support = trim(($brand['support_phone'] ?? '').' '.($brand['support_email'] ?? ''));

        $lines = ["Hi {$data['name']},", '', "Here is the document checklist for a {$name} visa (Indian passport holders).", ''];
        if ($product) {
            $lines[] = $product->visa_type.($product->processing_time_label ? ' · processing '.$product->processing_time_label : '');
            $lines[] = '';
            foreach ((array) $product->documents_required as $d) {
                $lines[] = "  - {$d}";
            }
        } else {
            foreach ($country['types'] ?? [] as $t) {
                $lines[] = '* '.$t['name'].(! empty($t['processing']) ? ' (processing '.$t['processing'].')' : '');
            }
            foreach ($country['docs'] ?? [] as $g) {
                $lines[] = '';
                $lines[] = ($g['title'] ?? 'Documents').':';
                foreach ($g['items'] ?? [] as $it) {
                    $lines[] = '  - '.$it['name'].(! empty($it['optional']) ? ' (if applicable)' : '').(! empty($it['note']) ? ': '.$it['note'] : '');
                }
            }
        }
        $lines[] = '';
        $lines[] = 'Visa rules, fees and documents are set by each country and can change. Our visa desk confirms the latest list before you apply.';
        if ($support !== '') {
            $lines[] = "Questions? Reach our visa desk: {$support}.";
        }
        $lines[] = '';
        $lines[] = "— {$brandName}";

        try {
            Mail::raw(implode("\n", $lines), function ($m) use ($data, $name, $brandName, $brand) {
                $m->to($data['email'])->subject("{$name} visa: your document checklist")->from(config('mail.from.address'), $brandName);
                if (! empty($brand['support_email'])) {
                    $m->replyTo($brand['support_email']);
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => "We have emailed the {$name} visa checklist to {$data['email']}."]);
    }
}
