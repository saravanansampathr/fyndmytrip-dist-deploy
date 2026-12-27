<?php

namespace App\Domains\Assistant\Services;

use App\Domains\Automation\Services\AiProvider;
use Illuminate\Support\Facades\Cache;

/**
 * Every fixed sentence the assistant says, with {placeholders}. English,
 * Hindi and Tamil are written here. For other languages the English template
 * (placeholders and all, never the customer's data) is translated once by the
 * connected AI and cached; with no AI connected the English text is used.
 */
class Replies
{
    public const TEXT = [
        'en' => [
            'greeting' => "Hi, I'm the {brand} travel assistant. I can search flights, hotels, buses, holidays and more, check a booking, or answer visa and insurance questions. How can I help?",
            'greeting_named' => "Hi, I'm {name}, the {brand} travel assistant. I can search flights, hotels, buses, holidays and more, check a booking, or answer any travel question. How can I help?",
            'blocked_secret' => "For your safety, please don't share card numbers, CVV, OTPs, PINs or passwords here. I removed it and didn't save it. Our team will never ask for these in chat or on a call.",
            'id_masked' => "I hid the ID number you typed. You won't need it here.",
            'ask_route' => 'Which cities are you travelling from and to? For example: Delhi to Mumbai on 20 Jan.',
            'ask_hotel_city' => 'Which city would you like to stay in?',
            'ask_from' => 'Where are you {service} from, to {to}?',
            'ask_to' => 'Where would you like to go from {from}?',
            'trip_for' => 'For {who}.',
            'trip_return' => 'Return on {date}.',
            'faq_baggage' => 'Baggage depends on the airline and the fare you pick. Each fare shows its cabin and check-in baggage before you pay, and your e-ticket lists it too.',
            'faq_web_checkin' => "Web check-in is done on the airline's own website or app, usually from 48 hours to 1 hour before departure. You'll need your PNR from the e-ticket.",
            'faq_payment_methods' => 'You can pay by UPI, credit or debit card, netbanking or wallet. The payment page shows every option for your booking.',
            'faq_documents' => 'For flights within India, carry a valid government photo ID such as Aadhaar, passport, driving licence or voter ID, plus your e-ticket. International trips need a passport and any visa required.',
            'faq_safety' => 'Yes. Payments go through secure, encrypted payment gateways, and we never ask for your card details, OTP or PIN in chat, on a call or by email.',
            'faq_invoice' => 'For a GST invoice or a copy of your bill, our team will help. Tap Talk to a person and share your booking code.',
            'flights_link' => 'Here are flights from {from} to {to}{date}.',
            'hotels_link' => 'Here are hotels in {city}{date}.',
            'buses_link' => 'Here are buses from {from} to {to}{date}.',
            'service_link' => 'You can search {service} here.',
            'on_date' => ' on {date}',
            'ask_booking_code' => 'Please share your booking code. It starts with FMT (for example FMTFL25122501) and is in your confirmation email.',
            'ask_booking_contact' => 'To keep your booking private, please type the email address or mobile number used for booking {code}.',
            'booking_not_found' => "I couldn't match that booking code with that email or mobile number. Please check and try again, or sign in and open My trips.",
            'booking_locked' => "For your security I can't try more booking lookups in this chat. Please sign in and open My trips, or I can connect you to our team.",
            'booking_status' => 'Booking {code} ({service}) is {status}.{travel}{refund}',
            'travel_on' => ' Travel date: {date}.',
            'refund_line' => ' Refund of {amount}: {refund_status}.',
            'money_handoff' => 'Cancellations, refunds, date changes and payments are handled by our team, so nothing goes wrong with your money. I will pass this to them.',
            'ask_handoff_contact' => 'Please share your name and a mobile number or email, and our team will contact you.',
            'handoff_bad_contact' => "I couldn't find a mobile number or email there. Please type a 10-digit mobile number or an email address.",
            'handoff_done' => "Thank you. I've passed this to our team (request {ref}). They will contact you on {contact}.",
            'handoff_done_ticket' => "Thank you. I've raised request #{ref} on booking {code}. Our team will update you on the email and mobile number on the booking.",
            'human' => "Sure, I'll connect you with our team.",
            'visa_info' => '{country} visa: {types}. Embassy fee {fee}, plus our service charge of {service} and 18% GST on the service charge. Both fees are non-refundable.{processing}',
            'visa_processing' => ' Usual processing time: {processing}.',
            'fee_on_request' => 'on request',
            'visa_ask_country' => 'Which country do you need a visa for?',
            'visa_unknown' => "I don't have visa details for {country} yet. I can connect you with our visa desk.",
            'insurance_info' => 'We offer travel insurance for domestic and international trips. Choose your destination, dates and travellers on the Insurance page to see plans and prices. Claims and policy changes are handled by our team.',
            'thanks' => "You're welcome! Anything else I can help with?",
            'fallback' => 'I can search trips, check a booking, answer visa and insurance questions, or connect you to our team. Try "flights Delhi to Mumbai" or "status of FMTFL25122501".',
            'voice_search' => 'I can tell you more on our website or app, where you can search and book {service}. Shall I connect you to an agent instead?',
            'ai_busy' => "Sorry, I didn't get that. Could you say it another way?",
            'voice_greeting' => 'Hello, this is the {brand} travel assistant. I can check your booking, answer visa questions, or connect you to our team. How can I help?',
            'voice_greeting_named' => 'Hello, this is {name} from {brand}. I can check your booking, answer travel and visa questions, or connect you to our team. How can I help?',
            'voice_no_input' => "Sorry, I didn't hear anything. Please tell me how I can help.",
            'voice_transfer' => 'Please hold while I connect you to our team.',
            'voice_bye' => 'Thank you for calling. Goodbye.',
            'closed' => 'This chat is with our team now. They will reply here or contact you.',
        ],
        'hi' => [
            'greeting' => 'नमस्ते, मैं {brand} का ट्रैवल असिस्टेंट हूँ। मैं फ़्लाइट, होटल, बस, हॉलिडे और बहुत कुछ खोज सकता हूँ, बुकिंग की जानकारी दे सकता हूँ, और वीज़ा व इंश्योरेंस के सवालों के जवाब दे सकता हूँ। बताइए, कैसे मदद करूँ?',
            'greeting_named' => 'नमस्ते, मैं {name} हूँ, {brand} से। फ़्लाइट, होटल, बस, हॉलिडे खोजने, बुकिंग की जानकारी देने और यात्रा के हर सवाल में मदद के लिए यहाँ हूँ। बताइए, कैसे मदद करूँ?',
            'blocked_secret' => 'आपकी सुरक्षा के लिए कृपया यहाँ कार्ड नंबर, CVV, OTP, PIN या पासवर्ड न लिखें। मैंने उसे हटा दिया है और सेव नहीं किया। हमारी टीम चैट या कॉल पर ये कभी नहीं माँगेगी।',
            'id_masked' => 'आपने जो ID नंबर लिखा था, मैंने उसे छिपा दिया है। यहाँ उसकी ज़रूरत नहीं है।',
            'ask_route' => 'आप किस शहर से किस शहर जा रहे हैं? जैसे: दिल्ली से मुंबई, 20 जनवरी।',
            'ask_hotel_city' => 'आप किस शहर में रुकना चाहते हैं?',
            'ask_from' => '{to} के लिए आप कहाँ से जा रहे हैं?',
            'ask_to' => '{from} से आप कहाँ जाना चाहते हैं?',
            'trip_for' => '{who} के लिए।',
            'trip_return' => 'वापसी {date} को।',
            'flights_link' => '{from} से {to}{date} की फ़्लाइट यहाँ हैं।',
            'hotels_link' => '{city} के होटल{date} यहाँ हैं।',
            'buses_link' => '{from} से {to}{date} की बसें यहाँ हैं।',
            'service_link' => '{service} यहाँ खोजें।',
            'on_date' => ' ({date})',
            'ask_booking_code' => 'कृपया अपना बुकिंग कोड बताइए। यह FMT से शुरू होता है (जैसे FMTFL25122501) और आपके कन्फ़र्मेशन ईमेल में है।',
            'ask_booking_contact' => 'आपकी बुकिंग की गोपनीयता के लिए, कृपया बुकिंग {code} में दिया गया ईमेल या मोबाइल नंबर लिखें।',
            'booking_not_found' => 'यह बुकिंग कोड इस ईमेल या मोबाइल नंबर से मेल नहीं खाया। कृपया जाँचकर फिर कोशिश करें, या साइन इन करके My trips खोलें।',
            'booking_locked' => 'आपकी सुरक्षा के लिए इस चैट में और बुकिंग नहीं खोजी जा सकती। कृपया साइन इन करके My trips खोलें, या मैं आपको हमारी टीम से जोड़ सकता हूँ।',
            'booking_status' => 'बुकिंग {code} ({service}) की स्थिति: {status}.{travel}{refund}',
            'travel_on' => ' यात्रा की तारीख: {date}।',
            'refund_line' => ' {amount} का रिफ़ंड: {refund_status}।',
            'money_handoff' => 'कैंसिलेशन, रिफ़ंड, तारीख बदलना और पेमेंट हमारी टीम संभालती है, ताकि आपके पैसे में कोई गड़बड़ न हो। मैं यह उन्हें भेज रहा हूँ।',
            'ask_handoff_contact' => 'कृपया अपना नाम और मोबाइल नंबर या ईमेल लिखें, हमारी टीम आपसे संपर्क करेगी।',
            'handoff_bad_contact' => 'मुझे इसमें मोबाइल नंबर या ईमेल नहीं मिला। कृपया 10 अंकों का मोबाइल नंबर या ईमेल लिखें।',
            'handoff_done' => 'धन्यवाद। मैंने यह हमारी टीम को भेज दिया है (अनुरोध {ref})। वे आपसे {contact} पर संपर्क करेंगे।',
            'handoff_done_ticket' => 'धन्यवाद। मैंने बुकिंग {code} पर अनुरोध #{ref} दर्ज कर दिया है। हमारी टीम बुकिंग के ईमेल और मोबाइल पर जानकारी देगी।',
            'human' => 'ज़रूर, मैं आपको हमारी टीम से जोड़ता हूँ।',
            'visa_info' => '{country} वीज़ा: {types}। दूतावास शुल्क {fee}, साथ में हमारा सर्विस चार्ज {service} और सर्विस चार्ज पर 18% GST। दोनों शुल्क वापस नहीं होते।{processing}',
            'visa_processing' => ' सामान्य प्रोसेसिंग समय: {processing}।',
            'fee_on_request' => 'पूछने पर',
            'visa_ask_country' => 'आपको किस देश का वीज़ा चाहिए?',
            'visa_unknown' => '{country} के वीज़ा की जानकारी अभी मेरे पास नहीं है। मैं आपको हमारे वीज़ा डेस्क से जोड़ सकता हूँ।',
            'insurance_info' => 'हम देश और विदेश की यात्रा के लिए ट्रैवल इंश्योरेंस देते हैं। प्लान और कीमत देखने के लिए Insurance पेज पर गंतव्य, तारीख और यात्री चुनें। क्लेम और पॉलिसी में बदलाव हमारी टीम करती है।',
            'thanks' => 'आपका स्वागत है! और कुछ मदद करूँ?',
            'fallback' => 'मैं यात्रा खोज सकता हूँ, बुकिंग की जानकारी दे सकता हूँ, वीज़ा और इंश्योरेंस के सवालों के जवाब दे सकता हूँ, या आपको हमारी टीम से जोड़ सकता हूँ। लिखकर देखें: "दिल्ली से मुंबई फ़्लाइट"।',
            'voice_search' => '{service} की खोज और बुकिंग हमारी वेबसाइट या ऐप पर हो सकती है। क्या मैं आपको किसी एजेंट से जोड़ दूँ?',
            'ai_busy' => 'माफ़ कीजिए, मैं समझ नहीं पाया। क्या आप दूसरे तरीके से बता सकते हैं?',
            'voice_greeting' => 'नमस्ते, मैं {brand} का ट्रैवल असिस्टेंट हूँ। मैं आपकी बुकिंग की जानकारी दे सकता हूँ, वीज़ा के सवालों के जवाब दे सकता हूँ, या आपको हमारी टीम से जोड़ सकता हूँ। बताइए, कैसे मदद करूँ?',
            'voice_greeting_named' => 'नमस्ते, मैं {name} हूँ, {brand} से। बुकिंग की जानकारी, यात्रा और वीज़ा के सवालों, या हमारी टीम से बात करने में मदद के लिए यहाँ हूँ। बताइए, कैसे मदद करूँ?',
            'voice_no_input' => 'माफ़ कीजिए, मुझे कुछ सुनाई नहीं दिया। कृपया बताइए, कैसे मदद करूँ?',
            'voice_transfer' => 'कृपया लाइन पर बने रहें, मैं आपको हमारी टीम से जोड़ रहा हूँ।',
            'voice_bye' => 'कॉल करने के लिए धन्यवाद।',
            'closed' => 'यह चैट अब हमारी टीम के पास है। वे यहीं जवाब देंगे या आपसे संपर्क करेंगे।',
        ],
        'ta' => [
            'greeting' => 'வணக்கம், நான் {brand} பயண உதவியாளர். விமானம், ஹோட்டல், பேருந்து, சுற்றுலா போன்றவற்றைத் தேடவும், உங்கள் முன்பதிவு நிலையைச் சொல்லவும், விசா மற்றும் காப்பீடு கேள்விகளுக்குப் பதில் சொல்லவும் முடியும். எப்படி உதவலாம்?',
            'greeting_named' => 'வணக்கம், நான் {name}, {brand} பயண உதவியாளர். விமானம், ஹோட்டல், பேருந்து, சுற்றுலா போன்றவற்றைத் தேடவும், உங்கள் முன்பதிவு நிலையைச் சொல்லவும், பயணக் கேள்விகளுக்குப் பதில் சொல்லவும் முடியும். எப்படி உதவலாம்?',
            'blocked_secret' => 'உங்கள் பாதுகாப்புக்காக, கார்டு எண், CVV, OTP, PIN அல்லது கடவுச்சொல்லை இங்கே பகிர வேண்டாம். அதை நீக்கிவிட்டேன், சேமிக்கவில்லை. எங்கள் குழு இவற்றைச் சாட்டிலோ அழைப்பிலோ ஒருபோதும் கேட்காது.',
            'id_masked' => 'நீங்கள் எழுதிய அடையாள எண்ணை மறைத்துவிட்டேன். இங்கே அது தேவையில்லை.',
            'ask_route' => 'எந்த ஊரிலிருந்து எந்த ஊருக்குப் பயணம்? உதாரணம்: சென்னை முதல் மும்பை, ஜனவரி 20.',
            'ask_hotel_city' => 'எந்த நகரத்தில் தங்க விரும்புகிறீர்கள்?',
            'ask_from' => '{to} செல்ல எந்த ஊரிலிருந்து புறப்படுகிறீர்கள்?',
            'ask_to' => '{from} இலிருந்து எங்கு செல்ல விரும்புகிறீர்கள்?',
            'trip_for' => '{who}.',
            'trip_return' => 'திரும்பும் நாள் {date}.',
            'flights_link' => '{from} முதல் {to} வரை{date} விமானங்கள் இங்கே.',
            'hotels_link' => '{city} ஹோட்டல்கள்{date} இங்கே.',
            'buses_link' => '{from} முதல் {to} வரை{date} பேருந்துகள் இங்கே.',
            'service_link' => '{service} இங்கே தேடலாம்.',
            'on_date' => ' ({date})',
            'ask_booking_code' => 'உங்கள் முன்பதிவு குறியீட்டைப் பகிருங்கள். அது FMT என்று தொடங்கும் (உதாரணம் FMTFL25122501), உறுதிப்படுத்தல் மின்னஞ்சலில் இருக்கும்.',
            'ask_booking_contact' => 'உங்கள் முன்பதிவின் தனியுரிமைக்காக, முன்பதிவு {code}-இல் கொடுத்த மின்னஞ்சல் அல்லது மொபைல் எண்ணை எழுதுங்கள்.',
            'booking_not_found' => 'இந்த முன்பதிவு குறியீடு அந்த மின்னஞ்சல் அல்லது மொபைல் எண்ணுடன் பொருந்தவில்லை. சரிபார்த்து மீண்டும் முயலுங்கள், அல்லது உள்நுழைந்து My trips திறக்கவும்.',
            'booking_locked' => 'உங்கள் பாதுகாப்புக்காக இந்தச் சாட்டில் மேலும் தேட முடியாது. உள்நுழைந்து My trips திறக்கவும், அல்லது எங்கள் குழுவுடன் இணைக்கிறேன்.',
            'booking_status' => 'முன்பதிவு {code} ({service}) நிலை: {status}.{travel}{refund}',
            'travel_on' => ' பயணத் தேதி: {date}.',
            'refund_line' => ' {amount} பணத்திருப்பம்: {refund_status}.',
            'money_handoff' => 'ரத்து, பணத்திருப்பம், தேதி மாற்றம் மற்றும் பணம் செலுத்துதலை எங்கள் குழு கவனிக்கும், அதனால் உங்கள் பணத்தில் தவறு நடக்காது. இதை அவர்களுக்கு அனுப்புகிறேன்.',
            'ask_handoff_contact' => 'உங்கள் பெயரும் மொபைல் எண் அல்லது மின்னஞ்சலும் பகிருங்கள், எங்கள் குழு உங்களைத் தொடர்புகொள்ளும்.',
            'handoff_bad_contact' => 'அதில் மொபைல் எண்ணோ மின்னஞ்சலோ இல்லை. 10 இலக்க மொபைல் எண் அல்லது மின்னஞ்சலை எழுதுங்கள்.',
            'handoff_done' => 'நன்றி. இதை எங்கள் குழுவுக்கு அனுப்பிவிட்டேன் (கோரிக்கை {ref}). அவர்கள் {contact}-இல் தொடர்புகொள்வார்கள்.',
            'handoff_done_ticket' => 'நன்றி. முன்பதிவு {code}-இல் கோரிக்கை #{ref} பதிவு செய்தேன். முன்பதிவில் உள்ள மின்னஞ்சல், மொபைல் எண்ணில் எங்கள் குழு தகவல் தரும்.',
            'human' => 'நிச்சயமாக, எங்கள் குழுவுடன் இணைக்கிறேன்.',
            'visa_info' => '{country} விசா: {types}. தூதரகக் கட்டணம் {fee}, எங்கள் சேவைக் கட்டணம் {service}, சேவைக் கட்டணத்துக்கு 18% GST. இரண்டு கட்டணங்களும் திரும்பக் கிடைக்காது.{processing}',
            'visa_processing' => ' வழக்கமான செயலாக்க நேரம்: {processing}.',
            'fee_on_request' => 'கேட்டால் சொல்லப்படும்',
            'visa_ask_country' => 'எந்த நாட்டுக்கு விசா வேண்டும்?',
            'visa_unknown' => '{country} விசா விவரங்கள் இன்னும் என்னிடம் இல்லை. எங்கள் விசா பிரிவுடன் இணைக்கிறேன்.',
            'insurance_info' => 'உள்நாட்டு மற்றும் வெளிநாட்டுப் பயணங்களுக்கு பயணக் காப்பீடு வழங்குகிறோம். திட்டங்களையும் விலைகளையும் பார்க்க Insurance பக்கத்தில் இடம், தேதி, பயணிகளைத் தேர்ந்தெடுங்கள். கோரிக்கைகளையும் பாலிசி மாற்றங்களையும் எங்கள் குழு கவனிக்கும்.',
            'thanks' => 'மகிழ்ச்சி! வேறு ஏதாவது உதவ வேண்டுமா?',
            'fallback' => 'பயணங்களைத் தேடவும், முன்பதிவு நிலையைச் சொல்லவும், விசா, காப்பீடு கேள்விகளுக்குப் பதில் சொல்லவும், எங்கள் குழுவுடன் இணைக்கவும் முடியும். முயற்சி செய்யுங்கள்: "சென்னை முதல் மும்பை விமானம்".',
            'voice_search' => '{service} தேடலும் முன்பதிவும் எங்கள் இணையதளம் அல்லது செயலியில் செய்யலாம். ஒரு முகவருடன் இணைக்கட்டுமா?',
            'ai_busy' => 'மன்னிக்கவும், புரியவில்லை. வேறு விதமாகச் சொல்ல முடியுமா?',
            'voice_greeting' => 'வணக்கம், நான் {brand} பயண உதவியாளர். உங்கள் முன்பதிவு நிலையைச் சொல்லவும், விசா கேள்விகளுக்குப் பதில் சொல்லவும், எங்கள் குழுவுடன் இணைக்கவும் முடியும். எப்படி உதவலாம்?',
            'voice_greeting_named' => 'வணக்கம், நான் {name}, {brand} பயண உதவியாளர். உங்கள் முன்பதிவு நிலையைச் சொல்லவும், பயணம் மற்றும் விசா கேள்விகளுக்குப் பதில் சொல்லவும், எங்கள் குழுவுடன் இணைக்கவும் முடியும். எப்படி உதவலாம்?',
            'voice_no_input' => 'மன்னிக்கவும், எதுவும் கேட்கவில்லை. எப்படி உதவலாம் என்று சொல்லுங்கள்.',
            'voice_transfer' => 'காத்திருங்கள், எங்கள் குழுவுடன் இணைக்கிறேன்.',
            'voice_bye' => 'அழைத்ததற்கு நன்றி.',
            'closed' => 'இந்தச் சாட் இப்போது எங்கள் குழுவிடம் உள்ளது. அவர்கள் இங்கே பதில் அளிப்பார்கள் அல்லது தொடர்புகொள்வார்கள்.',
        ],
    ];

    public function __construct(protected AiProvider $ai) {}

    public function say(string $key, string $lang = 'en', array $vars = []): string
    {
        $template = $this->template($key, $lang);
        foreach ($vars as $k => $v) {
            $template = str_replace('{'.$k.'}', (string) $v, $template);
        }

        return $template;
    }

    public function template(string $key, string $lang): string
    {
        $base = $lang === 'hi-Latn' ? 'en' : $lang;
        if (isset(self::TEXT[$base][$key])) {
            return self::TEXT[$base][$key];
        }
        $english = self::TEXT['en'][$key] ?? $key;
        if ($base === 'en' || ! array_key_exists($lang, LanguageDetector::SUPPORTED) || ! $this->ai->enabled('chat')) {
            return $english;
        }

        // Only our own template goes to the AI, never the customer's data.
        $cacheKey = 'assistant:tpl:'.$lang.':'.md5($english);
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }
        $out = $this->ai->complete(
            'Translate the user text into '.LanguageDetector::name($lang).' for a travel website chat. Keep every {placeholder} exactly as written, keep brand names, codes and the words My trips, Insurance unchanged. Reply with the translation only.',
            [['role' => 'user', 'text' => $english]], 400, 'chat'
        );
        if (! $out || substr_count($out, '{') !== substr_count($english, '{')) {
            return $english;
        }
        Cache::forever($cacheKey, $out);

        return $out;
    }
}
