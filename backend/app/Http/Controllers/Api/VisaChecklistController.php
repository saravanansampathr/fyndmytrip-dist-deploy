<?php

namespace App\Http\Controllers\Api;

use App\Domains\Marketing\Models\Lead;
use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\Marketing\Services\LeadRecorder;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Visa\Models\VisaProduct;
use App\Http\Controllers\Controller;
use App\Support\TenantMailBranding;
use Illuminate\Http\Request;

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
        $support = trim(($brand['support_phone'] ?? '').(! empty($brand['support_phone']) && ! empty($brand['support_email']) ? ' or ' : '').($brand['support_email'] ?? ''));

        $lines = ['Hi '.self::greetingName($request, $data).',', '', "Here is the document checklist for a {$name} visa for Indian passport holders. Keep these ready before you apply.", ''];
        if ($product) {
            $lines[] = 'Visa type: '.$product->visa_type;
            if ($product->processing_time_label) {
                $lines[] = 'Processing time: '.$product->processing_time_label;
            }
            $lines[] = '';
            $lines[] = 'Documents you need:';
            foreach ((array) $product->documents_required as $d) {
                $lines[] = "- {$d}";
            }
        } else {
            $types = $country['types'] ?? [];
            if (count($types) === 1) {
                $t = $types[0];
                $lines[] = 'Visa type: '.$t['name'].(! empty($t['kind']) ? ' ('.$t['kind'].')' : '');
                foreach (['processing' => 'Processing time', 'stay' => 'Stay allowed', 'validity' => 'Validity', 'entry' => 'Entry'] as $k => $label) {
                    if (! empty($t[$k])) {
                        $lines[] = "{$label}: {$t[$k]}";
                    }
                }
            } elseif ($types) {
                $lines[] = 'Visa types:';
                foreach ($types as $t) {
                    $lines[] = '- '.$t['name'].(! empty($t['processing']) ? ': processing '.$t['processing'] : '');
                }
            }
            foreach ($country['docs'] ?? [] as $g) {
                $lines[] = '';
                $lines[] = ($g['title'] ?? 'Documents').':';
                foreach ($g['items'] ?? [] as $it) {
                    $lines[] = '- '.$it['name'].(! empty($it['optional']) ? ' (if applicable)' : '').(! empty($it['note']) ? ': '.$it['note'] : '');
                }
            }
        }
        $lines[] = '';
        $lines[] = 'Visa rules, fees and documents are set by each country and can change. Our visa desk confirms the latest list before you apply.';
        if ($support !== '') {
            $lines[] = '';
            $lines[] = "Questions? Reach our visa desk on {$support}.";
        }

        // The country's visa page: its own page when we sell that visa, else the visa list filtered to it.
        $siteUrl = BrandedMail::siteUrl($site);
        $cta = $product
            ? ['label' => 'Apply for this visa', 'url' => $siteUrl.'/visa/'.\App\Domains\Seo\Services\SeoService::slug($name).\App\Domains\Seo\Services\SeoService::VISA_SUFFIX]
            : ['label' => 'See visa options', 'url' => $siteUrl.'/visa?q='.rawurlencode($name)];

        try {
            BrandedMail::send($data['email'], "{$name} visa: your document checklist", implode("\n", $lines), $site, [
                'event' => 'visa_checklist',
                'heading' => "Your {$name} visa checklist",
                'cta' => $cta,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => "We have emailed the {$name} visa checklist to {$data['email']}."]);
    }

    /**
     * The name to greet: a signed-in traveller's own first name when the
     * checklist goes to their account email (what they typed in the form can
     * be a typo), else the name typed in the form, first name, capitalised.
     */
    private static function greetingName(Request $request, array $data): string
    {
        $user = $request->user('sanctum');
        $typed = trim((string) $data['name']);
        if ($user && ! ($user->is_guest ?? false) && strcasecmp((string) $user->email, (string) $data['email']) === 0 && trim((string) $user->name) !== '') {
            $typed = trim((string) $user->name);
        }
        // "S. Saravanan" / "Dr Asha Rao": skip initials and titles.
        $words = array_values(array_filter(preg_split('/\s+/', $typed), fn ($w) => mb_strlen(rtrim($w, '.')) > 2 && ! preg_match('/^(mr|mrs|ms|miss|dr)\.?$/i', $w)));
        $first = $words[0] ?? $typed;

        return mb_convert_case($first, MB_CASE_TITLE, 'UTF-8');
    }
}
