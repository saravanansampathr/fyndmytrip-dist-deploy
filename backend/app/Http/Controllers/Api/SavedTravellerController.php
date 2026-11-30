<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Travellers\Models\SavedTraveller;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Saved travellers (co-travellers): GET/POST/PUT/DELETE /my/travellers.
 * Each signed-in user keeps their own list; checkout fills a passenger from
 * it in one tap. GET also suggests people from the user's past bookings who
 * are not saved yet ("from your trips"), so the list fills itself.
 */
class SavedTravellerController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $rows = SavedTraveller::query()->where('user_id', $user->id)
            ->orderByDesc('is_self')->orderByRaw('last_used_at IS NULL')->orderByDesc('last_used_at')->orderBy('first_name')->get();

        $suggestions = [];
        if ($request->boolean('suggest', true)) {
            $known = $rows->map(fn ($t) => self::key($t->first_name, $t->last_name))->flip();
            $bookingIds = Booking::withoutTenantScope()->where('created_by_user_id', $user->id)
                ->orderByDesc('id')->limit(40)->pluck('id');
            $seen = [];
            foreach (BookingPassenger::query()->whereIn('booking_id', $bookingIds)->orderByDesc('id')->limit(120)->get() as $p) {
                [$first, $last] = $p->first_name ? [$p->first_name, $p->last_name] : self::split((string) $p->name);
                $k = self::key($first, $last);
                if ($k === '|' || isset($known[$k]) || isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $suggestions[] = [
                    'title' => $p->title, 'first_name' => $first, 'last_name' => $last,
                    'gender' => in_array($p->gender, ['male', 'female', 'other'], true) ? $p->gender : null,
                    'dob' => $p->dob?->toDateString(),
                    'passport_expiry_date' => $p->passport_expiry_date?->toDateString(),
                    'passport_country' => $p->passport_country,
                    'from_booking_id' => $p->booking_id,
                ];
                if (count($suggestions) >= 8) {
                    break;
                }
            }
        }

        return response()->json([
            'data' => $rows->map(fn (SavedTraveller $t) => $t->toApi(! $request->boolean('masked')))->values(),
            'suggestions' => $suggestions,
            'max' => SavedTraveller::MAX_PER_USER,
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_if(SavedTraveller::query()->where('user_id', $user->id)->count() >= SavedTraveller::MAX_PER_USER, 422,
            'You can keep up to '.SavedTraveller::MAX_PER_USER.' travellers. Remove one first.');
        $data = $this->validated($request);

        // Suggestion from a past booking: copy the encrypted passport number across.
        if ($request->filled('from_booking_id') && empty($data['passport_number'])) {
            $owns = Booking::withoutTenantScope()->whereKey($request->integer('from_booking_id'))->where('created_by_user_id', $user->id)->exists();
            if ($owns) {
                $p = BookingPassenger::query()->where('booking_id', $request->integer('from_booking_id'))->get()
                    ->first(fn ($p) => self::key(...($p->first_name ? [$p->first_name, $p->last_name] : self::split((string) $p->name))) === self::key($data['first_name'], $data['last_name'] ?? null));
                if ($p && $p->passport_number) {
                    $data['passport_number'] = $p->passport_number;
                }
            }
        }

        if (! empty($data['is_self'])) {
            SavedTraveller::query()->where('user_id', $user->id)->update(['is_self' => false]);
        }
        $t = SavedTraveller::create($data + ['user_id' => $user->id, 'tenant_id' => $user->tenant_id]);

        return response()->json(['data' => $t->toApi(), 'message' => 'Traveller saved.'], 201);
    }

    public function update(Request $request, int $id)
    {
        $t = SavedTraveller::query()->where('user_id', $request->user()->id)->findOrFail($id);
        $data = $this->validated($request, true);
        if (! empty($data['is_self'])) {
            SavedTraveller::query()->where('user_id', $request->user()->id)->whereKeyNot($t->id)->update(['is_self' => false]);
        }
        $t->fill($data)->save();

        return response()->json(['data' => $t->fresh()->toApi(), 'message' => 'Traveller updated.']);
    }

    /** Checkout calls this when a saved traveller is picked, to keep the most used first. */
    public function touch(Request $request, int $id)
    {
        SavedTraveller::query()->where('user_id', $request->user()->id)->whereKey($id)->update(['last_used_at' => now()]);

        return response()->json(['message' => 'ok']);
    }

    public function destroy(Request $request, int $id)
    {
        SavedTraveller::query()->where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json(['message' => 'Traveller removed.']);
    }

    protected function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $d = $request->validate([
            'title' => ['nullable', 'in:Mr,Mrs,Ms,Miss,Master,Dr'],
            'first_name' => [$req, 'string', 'max:80', 'regex:/^[\pL .\'-]+$/u'],
            'last_name' => ['nullable', 'string', 'max:80', 'regex:/^[\pL .\'-]+$/u'],
            'gender' => ['nullable', 'in:male,female,other'],
            'dob' => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'nationality' => ['nullable', 'string', 'size:2'],
            'email' => ['nullable', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30'],
            'passport_number' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'passport_issue_date' => ['nullable', 'date', 'before_or_equal:today'],
            'passport_expiry_date' => ['nullable', 'date', 'after:passport_issue_date'],
            'passport_country' => ['nullable', 'string', 'size:2'],
            'document_type' => ['nullable', 'in:aadhaar,pan,voter_id,driving_license,other'],
            'document_number' => ['nullable', 'string', 'max:30'],
            'frequent_flyer' => ['nullable', 'array', 'max:10'],
            'frequent_flyer.*.airline' => ['required_with:frequent_flyer', 'string', 'max:3'],
            'frequent_flyer.*.number' => ['required_with:frequent_flyer', 'string', 'max:30'],
            'meal_preference' => ['nullable', 'string', 'max:30'],
            'seat_preference' => ['nullable', 'in:window,aisle,middle,any'],
            'is_self' => ['nullable', 'boolean'],
        ]);
        foreach (['nationality', 'passport_country', 'passport_number'] as $k) {
            if (! empty($d[$k])) {
                $d[$k] = strtoupper($d[$k]);
            }
        }
        if (isset($d['frequent_flyer'])) {
            $d['frequent_flyer'] = array_values(array_map(fn ($f) => ['airline' => strtoupper($f['airline']), 'number' => trim($f['number'])], $d['frequent_flyer']));
        }

        return $d;
    }

    protected static function key(?string $first, ?string $last): string
    {
        return Str::lower(trim((string) $first)).'|'.Str::lower(trim((string) $last));
    }

    protected static function split(string $name): array
    {
        $name = trim(preg_replace('/^(Mr|Mrs|Ms|Miss|Master|Dr)\.?\s+/i', '', $name));
        $parts = preg_split('/\s+/', $name, 2);

        return [$parts[0] ?? '', $parts[1] ?? null];
    }
}
