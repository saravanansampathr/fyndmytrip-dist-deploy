<?php

/*
| Starter text for the website's legal and company pages (Dec 2026 legal set,
| reviewed by the owner; have your lawyer check it too). An admin edits and
| publishes each page in Admin settings → Pages; until a page is published,
| the website keeps its built-in version (pages with no built-in version,
| such as the cookie and grievance pages, only appear once published).
|
| Company details are {{tokens}} (see App\Domains\Cms\Services\LegalDetails),
| filled in from Admin settings → Pages → Company details when the page is
| shown, so the address, CIN, GSTIN and grievance officer are entered once.
| `php artisan cms:publish-legal` publishes this text for the platform.
*/

return [
    'terms-and-conditions' => [
        'title' => 'Terms of Use',
        'meta_description' => 'The terms for using {{brand}} to search and book flights, hotels, buses, cabs, holidays, cruises, visas and insurance.',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<h2>1. Who we are</h2>
<p>{{brand}} is operated by {{legal_name}}, a company registered in India (CIN {{cin}}), with its registered office at {{registered_address}} (“{{brand}}”, “we”, “us”). GSTIN: {{gstin}}. These terms apply to our website, our mobile apps, our WhatsApp and chat assistant, our call centre, and any partner website or app that runs on the {{brand}} platform (together, the “Platform”).</p>
<h2>2. Accepting these terms</h2>
<p>By opening an account, searching, booking or otherwise using the Platform, you agree to these terms, our <a href="/privacy-policy">Privacy Policy</a>, <a href="/cancellation-policy">Cancellation Policy</a>, <a href="/refund-policy">Refund Policy</a> and <a href="/cookie-policy">Cookie Policy</a>, and the rules shown for each booking. If you do not agree, please do not use the Platform. If you book for other travellers, you confirm that you have their permission and that they accept these terms too.</p>
<h2>3. Who can use the Platform</h2>
<p>You must be at least 18 years old and able to enter a binding contract under Indian law. A person under 18 may travel on a booking made by a parent or guardian, who is responsible for that booking. Companies, travel agents and other businesses may use the Platform through an authorised person.</p>
<h2>4. Your account</h2>
<ol>
<li>Give true, current and complete details, and keep them up to date.</li>
<li>Keep your password, one-time codes and two-step sign-in private. You are responsible for everything done through your account.</li>
<li>Tell us at once at {{support_email}} if you think someone else has used your account.</li>
<li>One person or business may not hold accounts to get around limits, offers or a suspension.</li>
<li>We may verify your identity, including your mobile number, email, PAN or business documents, before allowing certain bookings, wallet use or credit.</li>
</ol>
<h2>5. Our role: we arrange, suppliers provide</h2>
<p>We arrange bookings for services supplied by others: airlines, hotels, bus and cab operators, cruise lines, tour operators, activity providers, insurers, embassies and visa centres (“Suppliers”). We are an intermediary. The Supplier provides the service and is responsible for it, and the Supplier's own conditions (such as an airline's conditions of carriage or a hotel's house rules) apply to you as well as these terms. Where we organise a holiday package ourselves, the package terms will say so.</p>
<p>We choose Suppliers with reasonable care, but we do not control how they run their services. Descriptions, photos, ratings, amenities and schedules come from Suppliers or public sources and may change without notice.</p>
<h2>6. Searching, prices, taxes and GST</h2>
<ol>
<li>Prices shown are live prices from Suppliers and can change until your payment is complete and the booking is confirmed.</li>
<li>Before you pay, we show the total price as one figure with its breakdown: base fare or rate, Supplier taxes and fees, our service or convenience fee, GST and any other charge.</li>
<li>GST is charged as Indian law requires. On visa services, GST at 18% is charged on our service charge only, not on the embassy fee. Where the law requires us to collect tax at source (for example, on overseas tour packages), we will collect it, ask for your PAN and issue the documents you need to claim credit.</li>
<li>If a price was shown wrongly because of a clear technical or Supplier error, we may cancel the booking and refund you in full, or offer it at the correct price for you to accept or decline.</li>
<li>We may show prices in other currencies for convenience. You are charged in the currency shown at checkout; your bank may add its own conversion charges.</li>
</ol>
<h2>7. Payments</h2>
<ol>
<li>You can pay by card, UPI, net banking, wallet or any other method shown at checkout. Payments are processed by licensed payment gateways. We do not store your full card number.</li>
<li>A booking is confirmed only when payment succeeds and the Supplier confirms it. If payment is taken but the booking fails, we refund the full amount to the original payment method.</li>
<li>Use only payment methods you are allowed to use. We may cancel bookings we reasonably believe are fraudulent and report them to the bank or the police.</li>
<li>Charges your own bank applies are not refundable by us.</li>
</ol>
<h2>8. Wallet</h2>
<ol>
<li>The wallet is a closed balance that can be used only to pay for bookings on the Platform. It is not a bank account and earns no interest.</li>
<li>Wallet balance cannot be transferred to another person or withdrawn as cash, except where we refund it to your original payment method or bank account as these terms or the law require.</li>
<li>Top-ups, credits, promotional cash and adjustments are added only after our approval process. Promotional cash may have an expiry date and conditions, which we show when it is added.</li>
<li>If we add money to your wallet by mistake, we may reverse it. If your account is closed, we will refund any paid balance after deducting amounts you owe us.</li>
</ol>
<h2>9. Booking confirmation and travel documents</h2>
<ol>
<li>Check every booking detail (names as on ID, dates, times, airports, number of travellers) before you pay. Name changes may not be possible or may cost extra.</li>
<li>You are responsible for valid passports, visas, transit visas, health certificates, vaccinations and identity documents for every traveller. We are not responsible if a Supplier or authority refuses travel because documents are missing or invalid.</li>
<li>Arrive on time for check-in, boarding or pick-up as the Supplier requires. A no-show may mean you lose the booking and the payment, as the Supplier's rules say.</li>
<li>Schedule changes made by Suppliers are sent to the email and mobile number you give us. Please keep them correct and check before you travel.</li>
</ol>
<h2>10. Changes, cancellations and refunds</h2>
<p>You can change or cancel a booking from My Trips or by contacting support; the charge is shown before you confirm. Charges, refund amounts and timelines are set out in our <a href="/cancellation-policy">Cancellation Policy</a> and <a href="/refund-policy">Refund Policy</a>, which form part of these terms. Our convenience fee and payment gateway charges are not refundable unless the booking failed or was cancelled by us or the Supplier.</p>
<h2>11. Rules for each kind of booking</h2>
<ul>
<li><strong>Flights:</strong> the airline's fare rules decide changes, cancellations, baggage and refunds. Non-refundable fares return only the government taxes the airline refunds.</li>
<li><strong>Hotels and stays:</strong> free cancellation applies only until the deadline shown at booking. Check-in needs valid photo ID; the hotel may refuse guests under its own policy. Extra charges at the hotel (deposits, resort fees, city taxes) are paid to the hotel.</li>
<li><strong>Buses:</strong> the operator decides boarding points, timings and seats. Reach the boarding point at least 15 minutes early with ID. Tickets cannot be transferred.</li>
<li><strong>Cabs:</strong> the operator or driver provides the ride and holds the licences and insurance. Tolls, parking, state taxes and waiting charges are extra unless the booking says they are included.</li>
<li><strong>Holidays and cruises:</strong> each package shows its inclusions, exclusions and cancellation charges before you pay. Itineraries may change because of weather, local conditions or Supplier changes; we will offer a similar alternative where possible.</li>
<li><strong>Activities and other services:</strong> the provider's age, health and safety rules apply, and you may be asked to sign the provider's waiver.</li>
</ul>
<h2>12. Visa services</h2>
<ol>
<li>We help you prepare and submit your visa application. The embassy, consulate or immigration authority alone decides whether to grant a visa, how long it takes and on what terms. We cannot promise approval or a processing time.</li>
<li>The price has two parts: the embassy or government fee, and our service charge. Both are non-refundable once your application is submitted, including if the visa is refused or delayed. GST at 18% applies to our service charge only.</li>
<li>You are responsible for the truth and completeness of every document and answer. A refusal caused by wrong, missing or false information is your responsibility.</li>
<li>Do not book non-refundable travel until your visa is granted.</li>
</ol>
<h2>13. Travel insurance</h2>
<p>Travel insurance sold on the Platform is issued by the insurer named on the policy. The policy document decides what is covered and how claims are made, and claims are handled by the insurer. Date of birth and health details must be correct; wrong details may make a claim fail.</p>
<h2>14. Offers, coupons and rewards</h2>
<p>Each offer, coupon, sale or reward has its own rules, shown with the offer. We may change or withdraw an offer at any time, cancel bookings made by misusing it, and recover any benefit taken unfairly. Coupons cannot be exchanged for cash.</p>
<h2>15. Travel agents, business partners and white-label partners</h2>
<ol>
<li>Travel agents, corporate clients and partners who sell or use the Platform under their own name (“Partners”) must also accept the partner agreement we give them. If it conflicts with these terms, the partner agreement wins for that Partner.</li>
<li>A Partner is responsible for its own customers, prices and mark-ups, GST and tax filings, and for giving its customers terms consistent with these terms and the Suppliers' rules.</li>
<li>A Partner must keep its staff logins, API keys and domains secure, and is responsible for all bookings made through them.</li>
<li>Credit, deposits and wallet limits for Partners are set by us and may be changed or withdrawn. Credit not paid by its due date carries interest at 18% a year (1.5% a month) from the due date until it is paid, and we may pause credit bookings or suspend the account until it is cleared.</li>
<li>A Partner may use our brand, content and data only as the partner agreement allows, and must stop when the agreement ends.</li>
<li>Partner websites and apps on our platform are built on FyndTech technology and remain ours. A Partner gets a licence to use it during the agreement, not ownership.</li>
</ol>
<h2>16. Our intellectual property</h2>
<p>Everything on the Platform, including its software, code, design, layout, text, photos, itineraries, prices, data, logos and brand names, belongs to {{legal_name}} (including its FyndTech division) or our licensors and is protected by Indian and international law. We give you a limited, personal, non-transferable licence to use the Platform to search for and book travel for yourself, your travellers or, if you are a Partner, your customers. All other rights are ours.</p>
<h2>17. No copying, scraping, reverse engineering or AI training</h2>
<p>Without our written permission, you must not, and must not help anyone else to:</p>
<ol>
<li>copy, download, reproduce, republish, resell or frame any part of the Platform, its content, prices or data;</li>
<li>use bots, crawlers, scrapers, spiders, headless browsers, scripts or any automated tool to access, search, collect or monitor the Platform or its prices;</li>
<li>get around robots.txt, rate limits, bot checks, access controls or any other technical measure we use;</li>
<li>reverse engineer, decompile, disassemble or try to extract the source code, design or logic of our websites, apps or APIs, except where the law expressly allows it;</li>
<li>use the Platform, its content or its data to train, fine-tune, test or prompt any artificial-intelligence or machine-learning system, or to build a dataset;</li>
<li>use the Platform to build, improve or benchmark a competing product or service; or</li>
<li>link deep into the Platform in a way that hides our brand or presents our content as someone else's.</li>
</ol>
<p>Search engines and AI search services may index our public pages as our robots.txt allows. Breaking this clause ends your licence at once. We may block access, cancel bookings, and seek an injunction, damages and our legal costs.</p>
<h2>18. Prohibited use</h2>
<p>You must not use the Platform to:</p>
<ul>
<li>make speculative, false, duplicate or fraudulent bookings, or hold inventory you do not intend to use;</li>
<li>use stolen or unauthorised payment details, or launder money;</li>
<li>give false information or pretend to be someone else;</li>
<li>upload viruses or harmful code, or attack, overload or test the security of the Platform without our written permission;</li>
<li>post content that is unlawful, defamatory, obscene, hateful, misleading or that infringes anyone's rights;</li>
<li>break any law, including Indian laws on information technology, consumer protection, foreign exchange and taxation; or</li>
<li>harass our staff, Suppliers or other users.</li>
</ul>
<h2>19. Reviews and content you share</h2>
<p>If you post reviews, photos or other content, you confirm it is your own, true and lawful. You give us a free, worldwide, non-exclusive licence to use, show and adapt it on the Platform and in our marketing. We may remove content that breaks these terms.</p>
<h2>20. Messages and our assistant</h2>
<ol>
<li>We send booking updates by email, SMS, WhatsApp and app notifications. By booking, you agree to receive these service messages. You can opt out of marketing messages at any time.</li>
<li>Our chat and voice assistant uses automated systems, including AI. Its answers are for help only and may be wrong. A booking, change or refund is confirmed only when you receive our written confirmation. You can ask for a human agent at any time.</li>
<li>Calls with our support team may be recorded for quality and training.</li>
</ol>
<h2>21. Links and third-party services</h2>
<p>The Platform may link to Supplier websites, payment pages, maps and other third-party services. Their own terms and privacy policies apply, and we are not responsible for them.</p>
<h2>22. Disclaimer</h2>
<p>We work to keep the Platform accurate, secure and available, but we provide it “as is” and “as available”. We do not promise it will be free of errors, interruptions or viruses, or that it will always show the lowest price. Travel advice, weather, safety and visa information on the Platform is general guidance only; please check official sources before you travel. See our <a href="/disclaimer">Disclaimer</a>.</p>
<h2>23. Limitation of liability</h2>
<ol>
<li>We are responsible for our own service of arranging your booking. We are not liable for any act, omission, delay, cancellation, overbooking, injury, loss or damage caused by a Supplier, a government authority or an event outside our control.</li>
<li>We are not liable for indirect or consequential loss, such as lost profit, lost opportunity, missed connections booked separately, or emotional distress.</li>
<li>Our total liability for any booking is limited to the amount we actually received from you for that booking.</li>
<li>Nothing in these terms limits liability that cannot be limited under Indian law, or your rights as a consumer under the Consumer Protection Act, 2019.</li>
</ol>
<h2>24. Indemnity</h2>
<p>You agree to compensate us, our directors, staff and Partners for any loss, claim, penalty or cost (including reasonable legal fees) caused by your breach of these terms, your misuse of the Platform, false information you give, or your breach of any law or anyone else's rights.</p>
<h2>25. Force majeure</h2>
<p>Neither we nor the Supplier is responsible for failing to perform because of events beyond reasonable control, such as natural disasters, extreme weather, epidemics, war, terrorism, riots, strikes, government orders, airspace or border closures, power or network failures and cyber attacks. In such cases we will pass on whatever refund, credit or alternative the Supplier gives, minus charges the Supplier does not return.</p>
<h2>26. Suspension and closing accounts</h2>
<p>We may suspend or close an account, cancel bookings or refuse service if we reasonably believe there is fraud, misuse, a breach of these terms or a legal requirement. Where we can, we will tell you why. You may close your account at any time by contacting support; bookings already made remain subject to these terms.</p>
<h2>27. Privacy</h2>
<p>We collect and use personal data as our <a href="/privacy-policy">Privacy Policy</a> explains, in line with the Digital Personal Data Protection Act, 2023 and other Indian law. We share travellers' details with Suppliers, payment gateways and authorities as needed to complete bookings and meet legal duties.</p>
<h2>28. Customer support and grievance officer</h2>
<p>For help, contact our support team at {{support_email}} or {{support_phone}}, or through My Trips. If your issue is not resolved, write to our Grievance Officer, {{grievance_name}} ({{grievance_designation}}), at {{grievance_email}} or {{grievance_phone}}, {{legal_name}}, {{registered_address}}. Please quote your booking ID. The Grievance Officer will acknowledge your complaint within 24 hours and aim to resolve it within 15 days. See our <a href="/grievance-redressal">Grievance Redressal Policy</a>.</p>
<h2>29. Governing law, disputes and courts</h2>
<ol>
<li>These terms are governed by the laws of India.</li>
<li>Before going to court, please contact the Grievance Officer so we can try to settle the dispute within 30 days.</li>
<li>Subject to point 4, the courts at Chennai, Tamil Nadu have exclusive jurisdiction over any dispute arising from these terms or the Platform.</li>
<li>If you are a consumer, nothing here stops you from approaching a consumer commission that has jurisdiction under the Consumer Protection Act, 2019.</li>
<li>For Partners, disputes will be settled by arbitration by a sole arbitrator under the Arbitration and Conciliation Act, 1996, with the seat and venue in Chennai and proceedings in English, unless the partner agreement says otherwise.</li>
</ol>
<h2>30. Changes to these terms</h2>
<p>We may update these terms from time to time. We will post the new version here with its date and, for important changes, tell registered users by email or app notification. Bookings made before a change follow the terms in force when they were made. Using the Platform after a change means you accept it.</p>
<h2>31. General</h2>
<ul>
<li><strong>Whole agreement:</strong> these terms, the policies linked here and the booking rules shown at checkout make up the whole agreement between you and us for using the Platform.</li>
<li><strong>Severability:</strong> if any part is found invalid, the rest stays in force.</li>
<li><strong>No waiver:</strong> if we do not enforce a right at once, we have not given it up.</li>
<li><strong>Transfer:</strong> we may transfer our rights and duties to a group company or a successor business; you may not transfer yours without our consent.</li>
<li><strong>Notices:</strong> we may send notices to the email or mobile number on your account. You may send notices to {{support_email}} or our registered office.</li>
<li><strong>Language:</strong> these terms are written in English. A translation is for convenience only; the English version prevails.</li>
</ul>
<h2>32. Contact us</h2>
<p>{{brand}}, {{legal_name}}, {{registered_address}}. Email: {{support_email}}. Phone: {{support_phone}}.</p>
HTML,
    ],

    'privacy-policy' => [
        'title' => 'Privacy Policy',
        'meta_description' => 'How {{brand}} collects, uses, shares and protects your personal data, and your rights under India\'s data protection law.',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<p>This policy explains what personal data we collect, why, who we share it with and the choices you have. It follows the Digital Personal Data Protection Act, 2023 (DPDP Act), the Information Technology Act, 2000 and the rules made under them.</p>
<h2>1. Who is responsible for your data</h2>
<p>{{legal_name}}, {{registered_address}} (CIN {{cin}}) decides how your data is used for bookings made on our website, our apps, our WhatsApp and chat assistant, and our call centre. When you book on a partner's website or app that runs on our platform, that partner also uses your data for its own business, and its own privacy policy applies to that use.</p>
<h2>2. What we collect</h2>
<ul>
<li><strong>Account details:</strong> name, mobile number, email, password (stored only in a protected, scrambled form), sign-in history and two-step sign-in settings.</li>
<li><strong>Traveller details:</strong> names as on ID, date of birth, gender, nationality, passport or ID details, frequent-flyer numbers, meal and seat choices, and any health or accessibility needs you choose to share for a booking.</li>
<li><strong>Visa details:</strong> the documents, photos and answers the embassy or visa centre asks for.</li>
<li><strong>Payment details:</strong> payment method, transaction ID and status. Card numbers are handled by licensed payment gateways; we do not store your full card number or CVV.</li>
<li><strong>Business details (agents and partners):</strong> company name, PAN, GSTIN, bank account for settlements, staff users and their roles.</li>
<li><strong>Booking and wallet history:</strong> what you searched, booked, changed, cancelled and paid, and your wallet balance and transactions.</li>
<li><strong>Messages and calls:</strong> emails, chats, WhatsApp messages, assistant conversations and recorded support calls.</li>
<li><strong>Device and usage data:</strong> IP address, device and browser type, app version, pages viewed and approximate location. Precise location only if you allow it in your device settings.</li>
<li><strong>Cookies:</strong> see our <a href="/cookie-policy">Cookie Policy</a>.</li>
</ul>
<h2>3. Why we use it</h2>
<ol>
<li>To search, book, change, cancel and refund travel, and send you tickets, vouchers and updates.</li>
<li>To take payments, manage wallets, credit and refunds, and issue GST invoices.</li>
<li>To process visa applications and insurance policies you ask for.</li>
<li>To give support, including through our assistant and call centre.</li>
<li>To keep accounts and payments safe, detect fraud and misuse, and block bots and scrapers.</li>
<li>To meet legal duties, such as tax, accounting, travel-security and law-enforcement requests.</li>
<li>To improve the Platform, fix problems and understand how it is used.</li>
<li>To send offers and newsletters, only where you agree. You can stop them at any time.</li>
</ol>
<p>We rely on your consent, and on the legitimate uses the DPDP Act allows, such as completing a booking you asked for and meeting legal duties. Where we rely on consent, you can withdraw it; this does not affect what we did before, but we may not be able to complete bookings that need that data.</p>
<h2>4. Who we share it with</h2>
<p>We share only what each recipient needs:</p>
<ul>
<li><strong>Suppliers:</strong> airlines, hotels, bus and cab operators, cruise lines, tour and activity providers, and the booking systems that connect us to them.</li>
<li><strong>Visa and insurance:</strong> embassies, consulates, visa centres and insurers, for applications and policies you ask for.</li>
<li><strong>Payments:</strong> payment gateways, banks and card networks.</li>
<li><strong>Service providers:</strong> cloud hosting, messaging (email, SMS, WhatsApp), customer support tools, analytics and security services, under contracts that require them to protect the data.</li>
<li><strong>Partners:</strong> the travel agent or partner whose website or app you booked through.</li>
<li><strong>Authorities:</strong> government, courts, police or regulators when the law requires.</li>
<li><strong>Business changes:</strong> a buyer or successor if our business is merged, sold or restructured, under this policy.</li>
</ul>
<p>We do not sell your personal data.</p>
<h2>5. Data sent outside India</h2>
<p>International travel means sharing data with suppliers, embassies and insurers in other countries. Some service providers also store data outside India. We send data abroad only as the DPDP Act and Government of India rules allow.</p>
<h2>6. How long we keep it</h2>
<p>We keep data while your account is open and for as long as needed for the purposes above, then delete or anonymise it. Booking and invoice records are kept for at least 8 years, as tax law requires. Visa documents are deleted when no longer needed, unless the law requires us to keep them longer.</p>
<h2>7. How we protect it</h2>
<p>We use encryption in transit, access controls, activity logs, nightly backups and regular security reviews. No system is completely secure; if a breach affects your data, we will inform you and the Data Protection Board of India as the law requires.</p>
<h2>8. Your rights</h2>
<p>Under the DPDP Act you can:</p>
<ul>
<li>get a summary of the personal data we hold about you and who we shared it with;</li>
<li>correct, complete or update it;</li>
<li>ask us to erase it, unless we must keep it by law;</li>
<li>withdraw consent;</li>
<li>nominate a person to exercise your rights if you die or cannot act; and</li>
<li>raise a grievance with us, and then with the Data Protection Board of India.</li>
</ul>
<p>You can change most details in My Account. For other requests, write to {{privacy_email}}. We may verify your identity first.</p>
<h2>9. Children</h2>
<p>The Platform is for adults. We process a child's data only for a booking made by a parent or guardian, with their consent, and never for targeted advertising.</p>
<h2>10. Marketing choices</h2>
<p>You can opt out of marketing emails with the unsubscribe link, out of WhatsApp or SMS offers by replying STOP or through My Account, and out of app notifications in your device settings. Service messages about your bookings will continue.</p>
<h2>11. Changes to this policy</h2>
<p>We will post any change here with a new date and, for important changes, tell registered users by email or app notification.</p>
<h2>12. Contact and grievances</h2>
<p>Data protection and grievance contact: {{grievance_name}}, {{grievance_designation}}, {{privacy_email}}, {{grievance_phone}}, {{legal_name}}, {{registered_address}}. We will acknowledge your request within 24 hours and aim to resolve it within 15 days. See our <a href="/grievance-redressal">Grievance Redressal Policy</a> for the full process.</p>
<p>This policy is governed by the laws of India, and the courts at Chennai, Tamil Nadu have jurisdiction.</p>
HTML,
    ],

    'cancellation-policy' => [
        'title' => 'Cancellation Policy',
        'meta_description' => 'How to cancel or change a {{brand}} booking and what it costs, for flights, hotels, buses, cabs, holidays, visas and insurance.',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<p>This policy explains how to change or cancel a booking and what it costs. The exact charges for each booking come from the Supplier's rules and are always shown before you confirm. When your money comes back is set out in our <a href="/refund-policy">Refund Policy</a>.</p>
<h2>1. How to cancel or change</h2>
<ul>
<li>Go to My Trips on the website or app, open the booking and choose Cancel or Change.</li>
<li>Or contact support at {{support_email}} or {{support_phone}}.</li>
<li>For flights within 4 hours of departure, also contact the airline directly, as some airlines allow changes only at their counter.</li>
<li>You will see the charge and the refund amount before you confirm. A cancellation is final once confirmed.</li>
</ul>
<h2>2. Rules by product</h2>
<table>
<thead><tr><th>Product</th><th>When you can cancel</th><th>What you get back</th></tr></thead>
<tbody>
<tr><td>Flights</td><td>Until the airline's cut-off, usually 2 to 4 hours before departure</td><td>Fare minus the airline's charge and our fee. Non-refundable fares return only the taxes the airline refunds.</td></tr>
<tr><td>Hotels and stays</td><td>Free until the deadline shown at booking</td><td>Full amount before the deadline; after it, as per the hotel's rules. A no-show usually means no refund.</td></tr>
<tr><td>Buses</td><td>Until the operator's cut-off before departure</td><td>Fare minus the operator's charge shown on the ticket.</td></tr>
<tr><td>Cabs</td><td>Free until 2 hours before pick-up (24 hours for outstation trips)</td><td>Full fare before that time; after it, fare minus the operator's charge. A no-show may lose the full fare. If the cab is more than 30 minutes late or does not come, you get the full fare back.</td></tr>
<tr><td>Holidays and cruises</td><td>Any time before departure</td><td>As per the cancellation charges shown on the package before you pay; they rise as the departure date gets closer.</td></tr>
<tr><td>Activities</td><td>As shown on the activity</td><td>As per the provider's rules.</td></tr>
<tr><td>Visa services</td><td>Before submission only</td><td>Once submitted, the embassy fee and our service charge are both non-refundable, including if the visa is refused. GST at 18% applies to our service charge only.</td></tr>
<tr><td>Travel insurance</td><td>Within the insurer's free-look period, before travel starts</td><td>As per the policy terms; the insurer decides.</td></tr>
</tbody>
</table>
<h2>3. When the Supplier cancels or changes</h2>
<p>If an airline, hotel or operator cancels, reschedules by more than 2 hours or changes your booking materially, you can choose a full refund of what the Supplier refunds, a change at no fee from us, or a credit, as the Supplier allows. We will tell you as soon as we hear from the Supplier.</p>
<h2>4. Our fees</h2>
<p>Our cancellation service fee, if any, is shown before you confirm. Our convenience fee and payment gateway charges are not refunded, except when a booking fails, or we or the Supplier cancel it.</p>
<h2>5. Agents and partners</h2>
<p>Bookings made by agents and partners follow the same Supplier rules. The refund is credited to the agent's or partner's wallet or account, and the agent or partner is responsible for refunding its customer.</p>
<h2>6. Questions</h2>
<p>Contact support first. If you are not satisfied, see our <a href="/grievance-redressal">Grievance Redressal Policy</a>. Courts at Chennai, Tamil Nadu have jurisdiction, without affecting your rights under the Consumer Protection Act, 2019.</p>
HTML,
    ],

    'refund-policy' => [
        'title' => 'Refund Policy',
        'meta_description' => 'How {{brand}} works out refunds, where they go and how long they take.',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<p>This policy explains how your refund is worked out and when it reaches you. How to cancel, and the rules for each kind of booking, are in our <a href="/cancellation-policy">Cancellation Policy</a>.</p>
<h2>1. How the refund is worked out</h2>
<p>Refund = amount paid, minus the Supplier's cancellation charge, minus our cancellation service fee (if any). Both charges are shown before you confirm the cancellation.</p>
<p>Our convenience fee and payment gateway charges are not refunded, except when a booking fails, or we or the Supplier cancel it.</p>
<h2>2. When the money comes back</h2>
<ul>
<li><strong>Failed bookings:</strong> if money was taken but the booking was not confirmed, we refund it in full within 3 working days, or it comes back automatically if your bank reverses it.</li>
<li><strong>Cancellations:</strong> we start the refund within 1 working day after the airline or Supplier releases the money to us. Most Suppliers release it within 24 hours of the cancellation; some take longer.</li>
<li><strong>Bank time:</strong> banks and card networks usually take 5 to 7 working days to show it, and some take up to 14 working days. UPI and wallet refunds are usually faster.</li>
<li><strong>Where it goes:</strong> to the original payment method. You can choose your wallet instead for a faster refund.</li>
<li><strong>No-show:</strong> if you do not travel and did not cancel, only the taxes and fees the airline refunds come back, minus our fee. Please claim within 90 days of the travel date.</li>
<li><strong>Airline credit shells or vouchers:</strong> these are issued and controlled by the airline; we will help you use them.</li>
</ul>
<p>You can track every refund in My Trips. If a refund has not arrived 10 working days after we said it was sent, contact support with the booking ID and we will give you the bank reference number.</p>
<h2>3. Visa and insurance</h2>
<p>Once a visa application is submitted, the embassy fee and our service charge are both non-refundable, including if the visa is refused. Insurance refunds follow the insurer's free-look and cancellation rules.</p>
<h2>4. Supplier insolvency</h2>
<p>If a Supplier stops trading or becomes insolvent, refunds depend on what can be recovered from that Supplier or its insurer. We will help you claim and pass on whatever we recover.</p>
<h2>5. Questions</h2>
<p>Contact support at {{support_email}} or {{support_phone}}. If you are not satisfied, see our <a href="/grievance-redressal">Grievance Redressal Policy</a>. Courts at Chennai, Tamil Nadu have jurisdiction, without affecting your rights under the Consumer Protection Act, 2019.</p>
HTML,
    ],

    'cookie-policy' => [
        'title' => 'Cookie Policy',
        'meta_description' => 'The cookies and similar tools {{brand}} uses, and how you can control them.',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<p>This policy explains the cookies and similar tools (browser storage and app storage) we use on our websites and apps, and how you can control them. It forms part of our <a href="/privacy-policy">Privacy Policy</a>.</p>
<h2>1. What cookies are</h2>
<p>Cookies are small files a website saves in your browser. Browser storage and app storage work in a similar way. They let the site remember you between pages and visits.</p>
<h2>2. What we use</h2>
<table>
<thead><tr><th>Type</th><th>What it does</th><th>Can you turn it off?</th></tr></thead>
<tbody>
<tr><td>Essential</td><td>Keeps you signed in, remembers your booking as you move through checkout, protects forms and blocks bots (a Cloudflare security check)</td><td>No; the site does not work without them</td></tr>
<tr><td>Payment</td><td>Set by payment gateways on their payment pages to process and secure your payment</td><td>No, while you pay</td></tr>
<tr><td>Preferences</td><td>Remembers your language, currency, recent searches and display choices</td><td>Yes, but you will need to choose them again</td></tr>
<tr><td>Analytics</td><td>Google Analytics and Google Tag Manager count visits and show which pages people use, so we can improve the site</td><td>Yes; they are set only after you press Accept</td></tr>
<tr><td>Advertising</td><td>Google Ads and the Meta Pixel measure our ads on Google, Facebook and Instagram and show our ads to people who visited before</td><td>Yes; they are set only after you press Accept</td></tr>
</tbody>
</table>
<p>Analytics and advertising cookies are set only after you press Accept on the cookie banner. You can change your choice any time with Cookie settings at the bottom of every page. Google and Meta handle the data they collect under their own privacy policies.</p>
<h2>3. Partner websites</h2>
<p>Partner websites running on our platform use the same essential and preference tools. A partner may add its own analytics or marketing tools; its own cookie policy then applies to those.</p>
<h2>4. How to control cookies</h2>
<ul>
<li>Use Cookie settings at the bottom of any page to accept or turn off analytics and advertising cookies.</li>
<li>Clear or block cookies and site data in your browser settings. Blocking essential cookies will stop sign-in and booking from working.</li>
<li>In our apps, sign out or clear the app's data in your phone settings to reset its storage.</li>
</ul>
<h2>5. How long they last</h2>
<p>Session cookies end when you close the browser. Sign-in and preference storage last until you sign out or clear them. Security-check cookies last from a few minutes to a day. Google Analytics cookies last up to 2 years and the Meta Pixel cookie up to 90 days, unless you clear them or turn them off.</p>
<h2>6. Changes and contact</h2>
<p>We will update this policy when the tools we use change. Questions: {{privacy_email}}. This policy is governed by the laws of India, with courts at Chennai, Tamil Nadu having jurisdiction.</p>
HTML,
    ],

    'disclaimer' => [
        'title' => 'Disclaimer',
        'meta_description' => 'What {{brand}} can and cannot promise about supplier information, prices, visas and travel advice.',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<p>Please read this together with our <a href="/terms-and-conditions">Terms of Use</a>. Nothing here limits your rights under the Consumer Protection Act, 2019.</p>
<h2>1. Supplier information</h2>
<p>Prices, schedules, seat and room availability, amenities, photos, ratings and policies come from airlines, hotels, operators and other Suppliers, or from public sources. We show them in good faith, but they can change without notice and we cannot guarantee they are complete or error-free. Photos are for illustration and may not show the exact room, vehicle or view you get.</p>
<h2>2. Prices</h2>
<p>Fares and rates are live and can change until your booking is confirmed. We do not promise that a price is the lowest available anywhere. Offers and discounts have their own conditions.</p>
<h2>3. Our role</h2>
<p>We arrange bookings; the Supplier delivers the service and is responsible for it. We are not responsible for a Supplier's delays, cancellations, overbooking, quality of service, lost baggage, injury or loss, though we will help you take it up with the Supplier.</p>
<h2>4. Visa, health and travel advice</h2>
<p>Visa, passport, health, weather and safety information on the Platform is general guidance, not legal or medical advice. Rules change often. Please check with the embassy, the airline, the Ministry of External Affairs and official health advisories before you travel. Embassies alone decide visas; we cannot promise approval or processing times.</p>
<h2>5. Our assistant</h2>
<p>Our chat and voice assistant uses automated systems, including AI. Its answers may be incomplete or wrong. Always check the booking details shown before you pay; only our written confirmation counts.</p>
<h2>6. Links and third-party content</h2>
<p>Links to other websites, maps and reviews are given for convenience. We do not control them and are not responsible for their content or practices.</p>
<h2>7. Availability and security</h2>
<p>We work to keep the Platform available and secure, but it may sometimes be slow, unavailable or affected by errors or attacks outside our control. Please keep your own copy of tickets and vouchers.</p>
<h2>8. Contact</h2>
<p>Questions: {{support_email}}. {{legal_name}}, {{registered_address}}. Courts at Chennai, Tamil Nadu have jurisdiction.</p>
HTML,
    ],

    'grievance-redressal' => [
        'title' => 'Grievance Redressal Policy',
        'meta_description' => 'How to raise a complaint with {{brand}}, who handles it and how long it takes.',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<p>We want every complaint resolved quickly and fairly. This policy sets out how to raise one, who handles it and how long it takes, as the Consumer Protection (E-Commerce) Rules, 2020 and the Information Technology (Intermediary Guidelines and Digital Media Ethics Code) Rules, 2021 require.</p>
<h2>1. Step 1: customer support</h2>
<p>Most issues are solved here. Contact us with your booking ID:</p>
<ul>
<li><strong>My Trips:</strong> open the booking and choose Help</li>
<li><strong>Email:</strong> {{support_email}}</li>
<li><strong>Phone:</strong> {{support_phone}}</li>
<li><strong>WhatsApp:</strong> {{whatsapp}}</li>
</ul>
<p>We reply to emails and chats within 24 hours and give you a ticket number.</p>
<h2>2. Step 2: Grievance Officer</h2>
<p>If your issue is not resolved within 3 working days, or you are not happy with the answer, write to our Grievance Officer:</p>
<ul>
<li><strong>Name:</strong> {{grievance_name}}</li>
<li><strong>Designation:</strong> {{grievance_designation}}</li>
<li><strong>Email:</strong> {{grievance_email}}</li>
<li><strong>Phone:</strong> {{grievance_phone}}</li>
<li><strong>Address:</strong> {{legal_name}}, {{registered_address}}</li>
</ul>
<p>Please include your name, contact details, booking ID, ticket number, what happened and what you would like us to do, with any screenshots or documents.</p>
<h2>3. Timelines</h2>
<table>
<thead><tr><th>Stage</th><th>Our commitment</th></tr></thead>
<tbody>
<tr><td>Acknowledge your complaint</td><td>Within 24 hours, with a reference number</td></tr>
<tr><td>Resolve or give a final reply</td><td>Within 15 days of receiving it</td></tr>
<tr><td>Remove unlawful content reported to us</td><td>Within 72 hours, or sooner where the law requires</td></tr>
</tbody>
</table>
<p>If a Supplier's reply is needed, we will chase the Supplier and keep you updated, but we will still give you a reasoned reply within 15 days.</p>
<h2>4. What we handle</h2>
<p>Bookings, payments, refunds, wallet, visa and insurance service issues, account and privacy requests, content on the Platform, and staff or partner conduct. Data protection requests also go to the Grievance Officer, as our <a href="/privacy-policy">Privacy Policy</a> explains.</p>
<h2>5. If you are still not satisfied</h2>
<p>You can contact the National Consumer Helpline on 1915, file a complaint with the consumer commission that has jurisdiction under the Consumer Protection Act, 2019, or, for personal data matters, approach the Data Protection Board of India. Other disputes are subject to the courts at Chennai, Tamil Nadu.</p>
<h2>6. Agents and partners</h2>
<p>If you booked through a travel agent or partner website, contact them first. If they cannot resolve it, you can come to us directly at the contacts above.</p>
<h2>7. Records</h2>
<p>We keep a record of every grievance and how it was resolved, and review them regularly to improve our service.</p>
HTML,
    ],

    'about-us' => [
        'title' => 'About Us',
        'body' => <<<'HTML'
<p><em>{{brand_line}}</em></p>
<p>{{brand}} is a travel company based in Chennai, India, offering flights, hotels, buses, cabs, holidays, visas and more to travellers, travel agents and business partners worldwide.</p>
HTML,
    ],
];
