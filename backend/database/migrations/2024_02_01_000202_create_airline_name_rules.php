<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Passengers whose passport shows only one name (Dec 31 2026, owner's ask).
 * Airlines want a first and a last name, and each airline has its own way of
 * filling the empty one (FNU, LNU, the same name twice, the title...).
 *
 *  - airline_name_rules: one row per airline code, plus the default row "*"
 *    used for every airline without a row. Admin → Airline name rules.
 *  - booking_passengers.name_case / passport_name: what the traveller ticked
 *    and the one name printed in their passport, kept with the booking.
 *
 * The rows below come from each airline's own published guidance where it
 * could be found (source_type airline), otherwise from a travel agency or
 * OTA help page (secondary). Researched Dec 31 2026; staff can change them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airline_name_rules', function (Blueprint $table) {
            $table->id();
            $table->string('airline_code', 3)->unique();   // IATA code, or "*" for every other airline
            $table->string('airline_name', 80);
            $table->string('no_surname_rule', 20);        // passport shows only a given name
            $table->string('no_first_name_rule', 20);     // passport shows only a surname
            $table->string('first_filler', 10)->default('FNU');
            $table->string('last_filler', 10)->default('LNU');
            $table->string('note', 500)->nullable();      // shown to the customer under the name boxes
            $table->string('source_url', 300)->nullable();
            $table->string('source_type', 12)->default('airline'); // airline, secondary, none
            $table->string('confidence', 8)->default('high');      // high, medium, low
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by_user_id')->nullable();
            $table->timestamps();
        });

        Schema::table('booking_passengers', function (Blueprint $table) {
            $table->string('name_case', 16)->nullable();   // no_surname, no_first_name
            $table->string('passport_name', 100)->nullable();
        });

        $now = now();
        $rows = array_map(fn (array $r) => [
            'airline_code' => $r[0], 'airline_name' => $r[1], 'no_surname_rule' => $r[2], 'no_first_name_rule' => $r[3],
            'source_url' => $r[4], 'source_type' => $r[5], 'confidence' => $r[6], 'note' => $r[7] ?? null,
            'first_filler' => $r[8] ?? 'FNU', 'last_filler' => 'LNU', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ], self::SEED);
        DB::table('airline_name_rules')->insert($rows);
    }

    public function down(): void
    {
        Schema::table('booking_passengers', fn (Blueprint $t) => $t->dropColumn(['name_case', 'passport_name']));
        Schema::dropIfExists('airline_name_rules');
    }

    /** [code, name, no surname, no first name, source, type, confidence, note?, first filler?] */
    private const SEED = [
        ['*', 'Every other airline', 'fnu_first', 'fnu_first', 'https://www.qatarairways.com/tradeportal/en-us/news-updates/2026/Passengers-with-Single-Word-Name.html', 'airline', 'medium',
            'Most airlines take a single name as the last name, with FNU (first name unknown) as the first name.'],
        ['6E', 'IndiGo', 'repeat', 'repeat', 'https://www.goindigo.in/travel-information/en/reservations.html', 'airline', 'high'],
        ['AI', 'Air India', 'fnu_first', 'fnu_first', 'https://airindia.com/in/en/passenger-name-format.html', 'airline', 'high',
            'Air India uses LNU for flights to Canada and the same name twice for flights to Australia or New Zealand. Our team checks those routes.'],
        ['IX', 'Air India Express', 'repeat', 'repeat', 'https://happyfares.in/blog/single-name-passport-flight-booking-2026/', 'secondary', 'low'],
        ['SG', 'SpiceJet', 'repeat', 'repeat', 'https://corporate.spicejet.com/FlightTticketBbookingFaq.aspx', 'airline', 'high'],
        ['QP', 'Akasa Air', 'repeat', 'repeat', 'https://happyfares.in/blog/single-name-passport-flight-booking-2026/', 'secondary', 'low'],
        ['9I', 'Alliance Air', 'repeat', 'repeat', 'https://plone.allianceair.in/allianceair/en/assets/faqs/faqs-25-8-2025.pdf', 'airline', 'high'],
        ['EK', 'Emirates', 'fnu_first', 'fnu_first', 'https://agencyconnect.qantas.com/en/policies/book-and-service/your-customers-name', 'secondary', 'medium'],
        ['QR', 'Qatar Airways', 'fnu_first', 'fnu_first', 'https://www.qatarairways.com/tradeportal/en-us/news-updates/2026/Passengers-with-Single-Word-Name.html', 'airline', 'high'],
        ['EY', 'Etihad Airways', 'fnu_first', 'fnu_first', 'https://etihad.com/en/help/faq/name-format-guideline', 'airline', 'high'],
        ['SQ', 'Singapore Airlines', 'fnu_first', 'fnu_first', 'https://www.singaporeair.com/en_UK/in/faq/bookings/booking-online/', 'airline', 'low',
            'Singapore Airlines\' own website leaves the first name empty for a single name. Our booking needs a first name, so FNU is used.'],
        ['TG', 'Thai Airways', 'lnu_last', 'fnu_first', 'https://www.thaiairways.com/en-th/content/name-filling-instructions-onlinebookingonly/', 'airline', 'high'],
        ['MH', 'Malaysia Airlines', 'fnu_first', 'fnu_first', 'https://www.malaysiaairlines.com/my/en/askmh/booking-guide.html', 'airline', 'high'],
        ['LH', 'Lufthansa', 'fnu_first', 'fnu_first', 'https://business.lufthansagroup.com/content/dam/b2b/experts/files/LHG_NameField_Factsheet_NOV26.pdf', 'airline', 'high'],
        ['LX', 'SWISS', 'fnu_first', 'fnu_first', 'https://business.lufthansagroup.com/content/dam/b2b/experts/files/LHG_NameField_Factsheet_NOV26.pdf', 'airline', 'high'],
        ['OS', 'Austrian Airlines', 'fnu_first', 'fnu_first', 'https://business.lufthansagroup.com/content/dam/b2b/experts/files/LHG_NameField_Factsheet_NOV26.pdf', 'airline', 'high'],
        ['SN', 'Brussels Airlines', 'fnu_first', 'fnu_first', 'https://business.lufthansagroup.com/content/dam/b2b/experts/files/LHG_NameField_Factsheet_NOV26.pdf', 'airline', 'high'],
        ['BA', 'British Airways', 'title_first', 'title_first', 'https://www.britishairways.com/content/en/ae/information/help/faq/booking/first-but-no-last-name', 'airline', 'high'],
        ['FZ', 'flydubai', 'fnu_first', 'fnu_first', 'https://www.flydubai.com/en/help/booking-with-single-name', 'airline', 'high'],
        ['G9', 'Air Arabia', 'other_name', 'other_name', 'https://fursanassist.freshdesk.com/support/solutions/articles/47001280540-air-arabia', 'secondary', 'low',
            'Air Arabia asks for a second name from the passport, such as the father\'s name printed on the last page.'],
        ['WY', 'Oman Air', 'repeat', 'repeat', 'https://omanairholidays.tui.com/en/support/solutions/articles/82000919813-i-have-a-single-name-how-i-should-enter-the-name-', 'secondary', 'low'],
        ['SV', 'Saudia', 'fnu_first', 'fnu_first', 'https://happyfares.in/blog/single-name-passport-flight-booking-2026/', 'secondary', 'low'],
        ['GF', 'Gulf Air', 'fnu_first', 'fnu_first', 'https://happyfares.in/blog/single-name-passport-flight-booking-2026/', 'secondary', 'low'],
        ['KU', 'Kuwait Airways', 'fnu_first', 'fnu_first', 'https://happyfares.in/blog/single-name-passport-flight-booking-2026/', 'secondary', 'low'],
        ['UO', 'HK Express', 'title_first', 'title_first', 'https://hkexpress.com/en-hk/need-help/customer-care/passenger-name-faq', 'airline', 'high'],
        ['AK', 'AirAsia', 'title_first', 'title_first', 'https://in.trip.com/guide/info/how-to-enter-a-passenger-name.html', 'secondary', 'low'],
        ['FD', 'Thai AirAsia', 'title_first', 'title_first', 'https://in.trip.com/guide/info/how-to-enter-a-passenger-name.html', 'secondary', 'low'],
        ['D7', 'AirAsia X', 'title_first', 'title_first', 'https://in.trip.com/guide/info/how-to-enter-a-passenger-name.html', 'secondary', 'low'],
        ['UL', 'SriLankan Airlines', 'lnu_last', 'fnu_first', 'https://www.srilankan.com/en_uk/plan-and-book/passenger-name-tips', 'airline', 'high'],
        ['VN', 'Vietnam Airlines', 'fnu_first', 'fnu_first', 'https://www.vietnamairlines.com/us/en/buy-tickets-other-products/how-to-buy-tickets-and-make-payment/how-to-purchase-tickets', 'airline', 'low',
            'Vietnam Airlines asks travellers with one name to call its contact centre. Our team confirms the name with the airline.'],
        ['AA', 'American Airlines', 'fnu_first', 'fnu_first', 'https://saleslink.aa.com/en-US/resources/html/passenger-name-field.html', 'airline', 'high'],
        ['DL', 'Delta Air Lines', 'fnu_first', 'fnu_first', 'https://pro.delta.com/content/agency/ca/en/policy-library/government-tsa/secure-flight-passenger-data--sfpd--faqs.html', 'airline', 'high'],
        ['UA', 'United Airlines', 'fnu_first', 'fnu_first', null, 'none', 'low',
            'United\'s own page could not be read. FNU is the rule US airlines use for travel to the United States.'],
        ['AC', 'Air Canada', 'lnu_last', 'fnu_first', 'https://airindia.com/in/en/passenger-name-format.html', 'secondary', 'low'],
    ];
};
