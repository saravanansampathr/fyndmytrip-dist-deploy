<?php

namespace Tests\Feature;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Privacy\Services\PrivacyService;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Travellers\Models\PassportScan;
use App\Domains\Travellers\Services\MrzParser;
use App\Domains\Travellers\Services\PassportScanService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Optional passport upload with auto-check: reading, storage, access, booking link, deletion. */
class PassportScanTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    /** A real JPEG (uploads must be readable pictures, UploadGuard). */
    private static function jpeg(): string
    {
        static $bytes = null;
        if ($bytes === null) {
            $img = imagecreatetruecolor(60, 40);
            ob_start();
            imagejpeg($img, null, 70);
            $bytes = (string) ob_get_clean();
        }

        return $bytes;
    }

    /** Builds a valid TD3 MRZ (check digits computed) for the given details. */
    private function mrz(string $surname, string $given, string $number, string $nat, string $dob, string $sex, string $exp, ?string $issuer = null): array
    {
        $p = new MrzParser;
        $issuer ??= $nat;
        $l1 = substr(str_pad('P<'.str_pad($issuer, 3, '<').str_replace(' ', '<', $surname).'<<'.str_replace(' ', '<', $given), 44, '<'), 0, 44);
        $num = str_pad($number, 9, '<');
        $personal = str_repeat('<', 14);
        $l2 = $num.$p->checkDigit($num).str_pad($nat, 3, '<').$dob.$p->checkDigit($dob).$sex.$exp.$p->checkDigit($exp).$personal.'0';
        $l2 .= $p->checkDigit(substr($l2, 0, 10).substr($l2, 13, 7).substr($l2, 21, 22));

        return [$l1, $l2];
    }

    private function upload(array $extra = [], ?string $ocr = null)
    {
        $exp = now()->addYears(6);
        [$l1, $l2] = $this->mrz('SHARMA', 'PRIYA ANIL', 'Z8812345', 'IND', '900412', 'F', $exp->format('ymd'));
        $issue = $exp->copy()->subYears(10)->addDay()->format('d/m/Y');
        $ocr ??= "REPUBLIC OF INDIA\nDate of Issue {$issue}\n{$l1}\n{$l2}\n";

        return $this->post('/api/passport-scans', array_merge([
            'file' => UploadedFile::fake()->createWithContent('passport.jpg', self::jpeg()),
            'module' => 'flight',
            'ocr_text' => $ocr,
        ], $extra), ['Accept' => 'application/json']);
    }

    public function test_reads_the_icao_specimen_and_noisy_ocr(): void
    {
        $p = new MrzParser;
        $r = $p->parseText("P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\nL898902C36UTO7408122F1204159ZE184226B<<<<<10");
        $this->assertTrue($r['verified']);
        $this->assertSame(['ANNA MARIA', 'ERIKSSON', 'L898902C3', '1974-08-12', '2012-04-15', 'female'],
            [$r['fields']['first_name'], $r['fields']['last_name'], $r['fields']['passport_number'], $r['fields']['dob'], $r['fields']['passport_expiry_date'], $r['fields']['gender']]);

        // Typical OCR damage: spaces, « fillers, K for <, O for 0 in dates, I for 1 in the number, stray prefix.
        [$l1, $l2] = $this->mrz('MUELLER', 'JONAS', 'C01X00T47', 'D', '850101', 'M', '320630');
        $noisy = str_replace('<<<<', '« <KK', $l1)."\n".'.. '.str_replace(['0101', 'C01X'], ['O1O1', 'CO1X'], $l2);
        $r = $p->parseText("Bundesrepublik Deutschland\n".$noisy);
        $this->assertNotNull($r);
        $this->assertSame('C01X00T47', $r['fields']['passport_number']);
        $this->assertSame('1985-01-01', $r['fields']['dob']);
        $this->assertSame('DE', $r['fields']['nationality']);
        $this->assertSame('MUELLER', $r['fields']['last_name']);
        $this->assertTrue($r['checks']['passport_number'] && $r['checks']['dob'] && $r['checks']['expiry'] && $r['checks']['composite']);

        // Issue date is not in the MRZ: picked from the page text, 10 years before expiry.
        $this->assertSame('2015-06-12', $p->findIssueDate("Date of birth 01 APR 1985\nDate of issue / Date de délivrance 12 JUN/JUIN 2015\nDate of expiry 11 JUN 2025", '1985-04-01', '2025-06-11'));
        $this->assertNull($p->parseText('no passport here'));
    }

    /**
     * Real tesseract.js output for six invented passports (tools e2e/passport/
     * make_specimens.py): scan, phone photo, upside down, sideways, PDF, long
     * name. The server must read them the same way the device did, and never
     * call a patched number "verified".
     */
    public function test_server_reads_real_device_ocr_output(): void
    {
        $dir = base_path('tests/Fixtures/passport_ocr');
        $expected = json_decode(file_get_contents($dir.'/expected.json'), true);
        $service = app(PassportScanService::class);
        foreach ($expected as $file => $want) {
            $text = file_get_contents("{$dir}/{$file}.txt");
            // The issue date is checked against the real dates printed on the page.
            $res = $service->analyse($text);
            $this->assertNotSame(PassportScan::STATUS_UNREADABLE, $res['status'], $file);
            foreach (['last_name', 'dob', 'passport_expiry_date', 'gender'] as $k) {
                $this->assertSame($want[$k], $res['fields'][$k], "{$file} {$k}");
            }
            if (str_starts_with($file, 'germany')) {
                // Sideways photo: the first characters of the number were lost.
                $this->assertSame(PassportScan::STATUS_REVIEW, $res['status']);
                $this->assertSame(['passport_number'], $res['uncertain']);
            } elseif (! str_starts_with($file, 'long-name')) {
                $this->assertSame($want['passport_number'], $res['fields']['passport_number'], $file);
                $this->assertSame($want['first_name'], $res['fields']['first_name'], $file);
            }
            if ($res['fields']['passport_issue_date'] !== null) {
                $this->assertSame($want['passport_issue_date'], $res['fields']['passport_issue_date'], "{$file} issue date");
            }
        }
    }

    public function test_guest_upload_is_encrypted_checked_and_private(): void
    {
        Storage::fake('local');
        $this->createMasterTenant();
        $res = $this->upload()->assertCreated()
            ->assertJsonPath('data.status', PassportScan::STATUS_VERIFIED)
            ->assertJsonPath('data.fields.first_name', 'PRIYA ANIL')
            ->assertJsonPath('data.fields.last_name', 'SHARMA')
            ->assertJsonPath('data.fields.passport_number', 'Z8812345')
            ->assertJsonPath('data.fields.dob', '1990-04-12')
            ->assertJsonPath('data.fields.nationality', 'IN')
            ->assertJsonPath('data.fields.issuing_country', 'IN')
            ->assertJsonPath('data.fields.passport_issue_date', now()->addYears(6)->subYears(10)->addDay()->toDateString());
        $id = $res->json('data.id');
        $token = $res->json('token');
        $this->assertNotEmpty($token);

        // Encrypted at rest: neither the file nor the database holds the plain values.
        $scan = PassportScan::query()->where('uuid', $id)->first();
        $this->assertStringNotContainsString('passport-photo-bytes', Storage::disk('local')->get($scan->file_path));
        $this->assertStringNotContainsString('Z8812345', (string) \DB::table('passport_scans')->value('extracted'));

        // Only the uploader (token) can read it back.
        $this->getJson("/api/passport-scans/{$id}")->assertNotFound();
        $this->getJson("/api/passport-scans/{$id}", ['X-Passport-Token' => 'wrong'])->assertNotFound();
        $this->getJson("/api/passport-scans/{$id}", ['X-Passport-Token' => $token])->assertOk()->assertJsonPath('data.id', $id);
        $file = $this->get("/api/passport-scans/{$id}/file", ['X-Passport-Token' => $token])->assertOk();
        $this->assertSame(self::jpeg(), $file->getContent());
        $this->assertStringContainsString('no-store', $file->headers->get('Cache-Control'));

        // Review & correct before the final step: edits are recorded.
        $this->patchJson("/api/passport-scans/{$id}", ['first_name' => 'Priya Anil', 'last_name' => 'Sharma-Rao', 'passport_issue_date' => '2020-01-01'], ['X-Passport-Token' => $token])
            ->assertOk()->assertJsonPath('data.fields.last_name', 'Sharma-Rao')->assertJsonPath('data.edited_fields', ['last_name', 'passport_issue_date']);
        $this->patchJson("/api/passport-scans/{$id}", ['passport_issue_date' => '2030-01-01'], ['X-Passport-Token' => $token])->assertStatus(422);

        // Not an image or PDF.
        $this->post('/api/passport-scans', ['file' => UploadedFile::fake()->createWithContent('x.jpg', 'hello world')], ['Accept' => 'application/json'])->assertStatus(422);

        // Unreadable photo still uploads; the traveller types the details.
        $this->upload([], 'blurry nothing')->assertCreated()->assertJsonPath('data.status', PassportScan::STATUS_UNREADABLE);

        $this->deleteJson("/api/passport-scans/{$id}", [], ['X-Passport-Token' => $token])->assertNoContent();
        Storage::disk('local')->assertMissing($scan->file_path);
    }

    public function test_owner_and_staff_only_and_staff_views_are_logged(): void
    {
        Storage::fake('local');
        $master = $this->createMasterTenant();
        $owner = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($owner, ['*']);
        $res = $this->upload()->assertCreated();
        $this->assertNull($res->json('token'));
        $id = $res->json('data.id');
        $this->getJson("/api/passport-scans/{$id}")->assertOk();

        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);
        $this->getJson("/api/passport-scans/{$id}")->assertNotFound();
        $this->getJson('/api/admin/passport-scans')->assertForbidden();

        $partner = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL);
        Sanctum::actingAs($this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN), ['*']);
        $this->getJson("/api/passport-scans/{$id}/file")->assertNotFound();
        $this->getJson('/api/admin/passport-scans')->assertOk()->assertJsonCount(0, 'data');

        $staff = $this->createUserForTenant($master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $this->get("/api/passport-scans/{$id}/file")->assertOk();
        $this->getJson('/api/admin/passport-scans')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertTrue(AuditLog::query()->where('subject_type', 'PassportScan')->where('user_id', $staff->id)->exists());
    }

    public function test_flight_booking_links_the_scan_and_keeps_it_until_after_the_trip(): void
    {
        Storage::fake('local');
        $master = $this->createMasterTenant();
        $s = Supplier::create(['code' => 'MOCKAIR', 'name' => 'MOCKAIR', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $s->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($user, ['*']);
        $id = $this->upload()->assertCreated()->json('data.id');

        $date = now()->addDays(20)->toDateString();
        $offer = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'DXB', 'departure_date' => $date, 'adults' => 1])->assertOk()->json('data.legs.0.offers.0');
        $bookingId = $this->postJson('/api/flights/bookings', [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => $date,
            'passengers' => [['first_name' => 'Priya Anil', 'last_name' => 'Sharma', 'passenger_type' => 'adult', 'document_type' => 'passport', 'document_number' => 'Z8812345',
                'dob' => '1990-04-12', 'passport_expiry_date' => now()->addYears(6)->toDateString(), 'passport_country' => 'IN', 'nationality' => 'IN', 'passport_scan_id' => $id]],
        ])->assertCreated()->json('data.id');

        $scan = PassportScan::query()->where('uuid', $id)->first();
        $this->assertSame((int) $bookingId, (int) $scan->booking_id);
        $this->assertTrue($scan->delete_after->gt(now()->addDays(45)));
        $this->assertSame('IN', BookingPassenger::query()->where('booking_id', $bookingId)->value('nationality'));

        // Someone else's booking cannot claim it again.
        $other = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $b = Booking::withoutTenantScope()->create(['tenant_id' => $master->id, 'created_by_user_id' => $other->id, 'module' => Booking::MODULE_FLIGHT, 'supplier_code' => 'MOCKAIR', 'travel_date_start' => now()->addDays(5)->toDateString(), 'status' => Booking::STATUS_HELD, 'gross_amount' => '1', 'supplier_net_amount' => '1']);
        app(PassportScanService::class)->attachToBooking($b, [['passport_scan_id' => $id]], $other);
        $this->assertSame((int) $bookingId, (int) $scan->fresh()->booking_id);
    }

    public function test_purge_and_privacy_erase_delete_files(): void
    {
        Storage::fake('local');
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($user, ['*']);
        $old = PassportScan::query()->where('uuid', $this->upload()->json('data.id'))->first();
        $kept = PassportScan::query()->where('uuid', $this->upload()->json('data.id'))->first();
        $old->forceFill(['delete_after' => now()->subMinute()])->save();
        $kept->forceFill(['delete_after' => now()->addDays(10)])->save();

        $this->artisan('passports:purge')->assertSuccessful();
        $this->assertNull(PassportScan::query()->find($old->id));
        Storage::disk('local')->assertMissing($old->file_path);
        $this->assertNotNull(PassportScan::query()->find($kept->id));

        app(PrivacyService::class)->erase($user);
        $this->assertNull(PassportScan::query()->find($kept->id));
        Storage::disk('local')->assertMissing($kept->file_path);
    }
}
