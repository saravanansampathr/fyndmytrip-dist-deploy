/* fyndmytrip place photos (Dec 22, 2026). From Saravanan: route and destination cards everywhere
   need a proper picture of the place. Every route / destination card (popular flight routes, Plan
   your next getaway, hotel top destinations, bus routes, live route and hotel rows) now asks one
   resolver for the destination of the card ("Chennai → Bengaluru" → Bengaluru):
   1. our own photo of that city, when we have one (/img/places/<city>-800.jpg, FMT_PLACE_OWN,
      filled by tools/place-photos/import_place_photos.py);
   2. for a city abroad, FyndMyTrip's own photo of that country (the visa photos: Bangkok gets
      Wat Arun, London gets Westminster);
   3. otherwise the city's own landmark drawing, never another city's. */
var FMT_PLACE_OWN=[];
var FMT_PLACE_CC={dubai:`AE`,'abu dhabi':`AE`,sharjah:`AE`,singapore:`SG`,bangkok:`TH`,phuket:`TH`,krabi:`TH`,pattaya:`TH`,london:`GB`,bali:`ID`,denpasar:`ID`,'kuala lumpur':`MY`,langkawi:`MY`,penang:`MY`,paris:`FR`,colombo:`LK`,maldives:`MV`,male:`MV`,kathmandu:`NP`,hanoi:`VN`,'ho chi minh city':`VN`,'phu quoc':`VN`,'da nang':`VN`,tokyo:`JP`,osaka:`JP`,'hong kong':`HK`,doha:`QA`,muscat:`OM`,istanbul:`TR`,baku:`AZ`,tbilisi:`GE`,almaty:`KZ`,sydney:`AU`,melbourne:`AU`,'new york':`US`,toronto:`CA`,zurich:`CH`,rome:`IT`,amsterdam:`NL`,frankfurt:`DE`,seoul:`KR`,cairo:`EG`,nairobi:`KE`,mauritius:`MU`,seychelles:`SC`,thimphu:`BT`,riyadh:`SA`,jeddah:`SA`};
function fmtPlaceDest(text){let t=String(text||``).split(/\s*→\s*|\s+to\s+/i).pop();return t.replace(/\(.*?\)/g,``).replace(/\s+/g,` `).trim()}
function fmtPlaceSlug(c){return fmtVisaNorm(c).replace(/ /g,`-`)}
function fmtPlacePhoto(text){let c=fmtPlaceDest(text);if(!c)return null;let slug=fmtPlaceSlug(c);
 if(FMT_PLACE_OWN.indexOf(slug)>=0)return`/img/places/${slug}-800.jpg`;
 let cc=FMT_PLACE_CC[c.toLowerCase()],p=cc?FMT_VISA_PLACES.find(v=>v.cc===cc):fmtVisaPlace(null,c);
 return p&&p.photo&&!p.credit?`${FMT_VISA_IMG}${p.cc.toLowerCase()}-800.jpg`:null}
function fmtPlaceArt(text,fallback){let c=fmtPlaceDest(text),k=typeof FMT_LM_CITY!==`undefined`&&FMT_LM_CITY[c.toLowerCase()];
 return k?fmtArtUrl(`lm-`+k):fmtArtFor(c,fallback&&!/^lm-/.test(fallback)?fallback:`lm-city`)}
function fmtPlaceImg(text,fallback){return fmtPlacePhoto(text)||fmtPlaceArt(text,fallback)}
