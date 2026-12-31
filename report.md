## App tests

| Suite | Result |
|---|---|
| screen-by-screen | PASS |
| journeys | PASS |
| sign-in-and-booking-rework | PASS |
| sort-and-filters | PASS |
| passport | PASS |
| sticky-header | PASS |
| tour-every-screen | PASS |

### journeys
PASS guest flight: calendar, travellers sheet, sort/filter, promo code, UPI {"pax":"2 Travellers · Economy","count":"7 of 12 flights","before":24200,"after":22830,"recent":"󰀝 DEL → BLR 13 Feb 2027 · 2 travellers","quoted":22830,"paid":22830,"ref":"FMTFL26123101","status":"Confirmed","summary":"Booking summary Prime Falcon Airways Booking ID FMTFL26123101 Travel date 13 Feb 2027 Travellers 2 Base Fare ₹20,091 Airline GST (K3) ₹936 Fuel surcharge (YQ/YR) ₹1,370 Airport & other taxes ₹1,804 Discount (FLYFIRST10) −₹1,370 Total payable ₹22,830"}
PASS guest bus booking with seat choice {"seats":"Seats: 1C","quoted":584,"paid":584,"ref":"FMTBU26123101","status":"Confirmed","summary":"Booking summary Coastal Cruiser Lines Booking ID FMTBU26123101 Travel date 5 Jan 2027 Travellers 1 Base Fare ₹584 Total payable ₹584"}
PASS cab needs an account for guests {"toast":"Please sign in or create an account to book cabs."}
PASS customer hotel booking with wallet, then cancel in My Trips {"quoted":1875,"paid":1875,"ref":"FMTHO26123101","status":"Confirmed","summary":"Booking summary Highway Inn Booking ID FMTHO26123101 Travel date 10 Jan 2027 Travellers 2 Base Fare ₹1,875 Total payable ₹1,875 Wallet balance: ₹5,10,000","refund":"₹1,688","notes":3,"balance":"₹5,09,812"}
PASS customer holiday package, pay later from My Trips {"quoted":42735,"paid":42735,"ref":"FMTHD26123101","status":"Confirmed","summary":"Booking summary Holidays Booking ID FMTHD26123101 Travel date 30 Jan 2027 Total payable ₹42,735 Wallet balance: ₹5,09,812"}
PASS offers tab lists live promo codes {"codes":["SAVE500","FLYFIRST10"]}
PASS currency switch to USD {"sample":"$52.03"}
PASS sign in, account and sign out {"name":"Demo Customer"}
PASS accounts of another brand cannot sign in {"refused":["customer@acmetravel.fyndmytrip.com","agent@acmetravel.fyndmytrip.com"]}
PASS partner (agent) books for a customer from wallet {"quoted":4090,"paid":4090,"ref":"FMTFL26123102","status":"Confirmed","summary":"Booking summary MockAir Express Booking ID FMTFL26123102 Travel date 10 Jan 2027 Travellers 1 Base Fare ₹3,354 Airline GST (K3) ₹168 Fuel surcharge (YQ/YR) ₹245 Airport & other taxes ₹323 Total payable ₹4,090 Wallet and credit available: ₹5,00,000","rows":1,"walletBefore":"₹5,00,000","walletAfter":"₹4,95,910","count":"1"}
PASS customer login does not show the Dashboard tab {"partnerTab":0}
PASS only services switched on for the account are shown {"shown":["flight","hotel"]}
PASS customer from the old app sets a password with the emailed code {"email":"oldapp1798728795459@example.test","signedInAs":"Old App User","oldAppNote":true}

### passport
PASS app: international flight offers the passport upload
PASS app: passport fills the traveller
PASS app: hold carries passport_scan_id and passport details
PASS app: no sideways scroll
PASS app: no JavaScript errors

### screen-by-screen
PASS home shows all 9 services {"services":9}
PASS search flight: form, search button, results {"results":8,"label":"8 flights found"}
PASS search hotel: form, search button, results {"results":6,"label":"6 hotels found"}
PASS search bus: form, search button, results {"results":9,"label":"9 buses found"}
PASS search cab: form, search button, results {"results":5,"label":"5 cabs found"}
PASS search holiday: form, search button, results {"results":1,"label":"1 holiday found"}
PASS search cruise: form, search button, results {"results":46,"label":"46 cruises found"}
PASS search activity: form, search button, results {"results":3,"label":"3 activities found"}
PASS search insurance: form, search button, results {"results":16,"label":"16 insurance plans found"}
PASS search visa: form, search button, results {"results":1,"label":"1 country found"}
PASS flight result opens Review and book (travellers form) {}
PASS Account tab shows the sign-in form straight away (one step) {"url":"/account"}
PASS My Trips and Wallet tabs show the form straight away {"/trips":true,"/wallet":true}
PASS sign up (create account) from the Account tab {"email":"app.e2e.1798728683640@example.com","signedInAs":"App Test Traveller"}
PASS sign in from the Account tab (customer) {"name":"Demo Customer"}
PASS wrong password shows an error and stays on the form {"message":"These credentials do not match our records."}
PASS sign in from My Trips shows the trips list {"trips":0}
PASS sign in from Wallet shows the balance {"balance":"₹5,10,000"}
PASS login with OTP sends a code {"message":"If this email has an account, we have sent a 6-digit code to it."}
PASS forgot password: code by email, new password, signed in {"signedInAs":"Afynd Ops Staff"}
PASS sign out from Account brings the form back {}
PASS agent signs in from the Account tab (Partner / Agent) and lands on the Dashboard {}
PASS agent: flight booking paid from wallet, ticket buttons {"total":"₹4,090","customerPrice":"₹4,390","status":"Confirmed","ticketWithoutFareButton":true,"priceAfter":"₹4,490","files":{"dl-doc":"FMTFL26123101-ticket.pdf","dl-doc-no-fare":"FMTFL26123101-ticket-no-fare.pdf","dl-invoice":"FMTFL26123101-invoice.pdf"},"sentGender":"female","sentMobile":"+447700900123","holdUrl":"http://127.0.0.1:8010/api/flights/bookings"}
PASS admin sees Show test fares (demo) at the top of Account; customers do not {"switch_y":202,"wallet_y":299}
PASS offers tab lists promo codes {"offers":2}
PASS notifications screen opens {}
PASS chat (Samira assistant) answers a message {"reply":"Hi, I'm the FyndMyTrip travel assistant. I can search flights, hotels, buses, holidays and more, check a booking, or answer visa and insurance questions. How ca"}
PASS legal links on Account open the right pages {}

### sign-in-and-booking-rework
PASS sign-in screen: password eye, one-time code, terms, agent sign-up {"otp":"ok","resend":"Send a new code in 30s"}
PASS round-trip flight with a child and an infant, end to end {"pax":"3 Travellers · Economy","title":"DEL ⇄ BOM","legText":"Onward · Tue, 12 Jan DEL → BOM ✓ SkyRath Express 06:30 · Change Return · Fri, 15 Jan BOM → DEL Choose a flight","heads":["Adult 1 (lead)","Child 1","Infant 1"],"quoted":12817,"ref":"FMTFL26123101"}
PASS hotel: one card per hotel, choose a room {"hotels":6,"rooms":3}
PASS customer Manage trip: itinerary, travellers, change request {"ref":"FMTFL26123102","row":"󰀝 Flights · in 10 days Confirmed DEL → BOM · MockAir Express  Demo Customer  10 Jan 2027 · FMTFL26123102 ₹4,336   ","request":"Change travel date Sent 31 Dec 2026 14:53"}
PASS agent: 9 service tiles, add money request, wallet shows booking IDs {"tiles":9,"row":" ₹25,000 · UPI UTR1798728830249 · 31 Dec 2026 Being checked"}

### sort-and-filters
PASS flight sorts: cheapest, highest, fastest, earliest, latest, best tab {"n":8}
PASS flight nearby airports: departing and arriving airport filters, layover time {"total":30}
PASS flight filters: non-stop, airline, slot, price, baggage, clear {"airline":"MockAir Express","maxPrice":5395,"left":5,"total":8}
PASS hotel: star rating, meals, free cancellation, star sort {"stars":[5,5,4,4,3,2]}
PASS bus: AC, sleeper, seat type, operator, evening {"seater":4}
PASS cab: sheets open, cheapest sort, first chip filter {"before":5,"after":2}
PASS holiday: sheets open, cheapest sort, first chip filter {}
PASS cruise: sheets open, cheapest sort, first chip filter {"before":46,"after":13}
PASS activity: sheets open, cheapest sort, first chip filter {"before":3,"after":2}
PASS insurance: sheets open, cheapest sort, first chip filter {"before":16,"after":6}
PASS visa: sheets open, cheapest sort, first chip filter {}

### sticky-header
PASS home: bar stays, services follow pixel7 {"services":9}
PASS partner dashboard: bar stays, wallet and services follow pixel7 {}
PASS home: bar stays, services follow small {"services":9}
PASS partner dashboard: bar stays, wallet and services follow small {}
PASS home: bar stays, services follow iphone {"services":9}
PASS partner dashboard: bar stays, wallet and services follow iphone {}

### tour-every-screen
shot a07-payment
shot a08-done
no errors

