# Release m (22 Dec 2026)

Cruise search card, as Saravanan asked with reference screenshots (their fields, our look):

- Destination or river: type a few letters and pick a city (Chennai, Kochi, Goa, Colombo, Hambantota, Jaffna, Kavaratti, Agatti, Singapore, Kuala Lumpur, Bali, Darwin, Cairns, Brisbane and more; ports from suppliers and our own inventory are added).
- Sail month (this month and the next 17), nights (1-3, 4-6, 7-9, 10-13, 14+), cruise line (from our suppliers and own inventory).
- Results list every sailing in that month calling at the city, narrowed to the nights and cruise line; each sailing shows its own date and route and books on that date.
- Same card in the app (destination, then month / nights / cruise line in the travellers sheet) and on partner storefronts.

Server: CruiseBookingController (search by month, GET /cruises/options), MockCruiseSupplierAdapter (month search), Suppliers/Contracts/ListsCruiseCatalogue, config/cruise.php, routes/api.php. No database change.

Files (built in /home/user/rel-m, not in git): site-demo-m.zip, api-m.zip.

    cd ~/deploy-uploads/dec20
    bash deploy-m.sh demo check && bash deploy-m.sh demo backup && bash deploy-m.sh demo apply

The check stops if the server's CruiseBookingController, MockCruiseSupplierAdapter or routes/api.php differ from the versions this release was built on (api-base-m.sha256).
