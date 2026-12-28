<?php

namespace App\Domains\Suppliers\Contracts;

/**
 * Optional for a cruise supplier adapter: the cruise lines and ports it
 * sells, so the search card can offer them before anyone searches
 * (CruiseBookingController::options()). An adapter without it still works;
 * its lines and ports simply aren't pre-listed.
 */
interface ListsCruiseCatalogue
{
    /** @return list<string> cruise line names */
    public function cruiseLines(array $credentials): array;

    /** @return list<array{0:string,1:string,2:string}> [city, country, region] */
    public function cruisePorts(array $credentials): array;
}
