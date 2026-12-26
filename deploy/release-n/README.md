# Release n (22 Dec 2026)

- Logo: the ™ is drawn at 13% of the logo height (was 22%) in every copy: site header and footer, app, PDF tickets and invoices (backend/resources/images).
- Buses round trip: choosing Round trip (or "+ Add return") asks for From and To first. With both filled, one calendar takes the travel date and then the return date. The same one-calendar flow now works for flights and hotel check-in / check-out.
- Flights multi-city on the home page: the Search flights button sits inside the card again (it hung outside on the left).
- Visa: a card keeps its size when its details popup opens.

Files (built in /home/user/rel-n, not in git): site-demo-n.zip, api-n.zip (two logo images), api-n.sha256.

    cd ~/deploy-uploads/dec20
    bash deploy-n.sh demo check && bash deploy-n.sh demo backup && bash deploy-n.sh demo apply

Live: build site-live-n.zip with tools/domains/retarget.py --profile live, add it to SHA256SUMS14, then the same three steps with live. Only with Saravanan's OK.
