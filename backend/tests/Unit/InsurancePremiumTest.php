<?php

namespace Tests\Unit;

use App\Domains\Suppliers\Support\InsurancePremium;
use PHPUnit\Framework\TestCase;

class InsurancePremiumTest extends TestCase
{
    public function test_region_and_age_change_the_premium(): void
    {
        $this->assertSame('USA & Canada', InsurancePremium::region('United States')[1]);
        $this->assertSame('Europe, UK & long-haul', InsurancePremium::region('France')[1]);
        $this->assertSame('Asia & rest of world', InsurancePremium::region('Thailand')[1]);
        $this->assertSame(1.0, InsurancePremium::multiplier('Thailand', [30], 1));
        // A 65-year-old costs 2.2x an adult under 40; two travellers average out.
        $this->assertSame(2.2, InsurancePremium::multiplier('Thailand', [65], 1));
        $this->assertSame(1.6, InsurancePremium::multiplier('Thailand', [30, 65], 2));
        $this->assertSame(1.6, InsurancePremium::multiplier('USA', [30], 1));
        $this->assertSame(34, InsurancePremium::ageOn('1992-06-01', '2027-01-10'));
    }
}
