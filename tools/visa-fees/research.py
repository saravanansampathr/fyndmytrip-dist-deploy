# Official visa fees for Indian passport holders, tourist visa (checked 23 Dec 2026).
# Each row: cc -> (status, amount, currency, visa, source_url, note)
# status: fee | free (no visa fee for Indian passports) | unconfirmed
SCHENGEN = ['AT','BE','BG','CH','CZ','DE','DK','EE','ES','FI','FR','GR','HR','HU','IS','IT','LI','LT','LU','LV','MT','NL','NO','PL','PT','RO','SE','SI','SK']
EU_SRC = 'https://home-affairs.ec.europa.eu/policies/schengen/visa-policy/applying-schengen-visa_en'
R = {cc: ('fee', 90, 'EUR', 'Schengen short-stay visa (adult)', EU_SRC, '') for cc in SCHENGEN}
R.update({
 'GB': ('fee', 135, 'GBP', 'Standard Visitor visa (up to 6 months)', 'https://www.gov.uk/government/publications/visa-regulations-revised-table/home-office-immigration-and-nationality-fees-8-october-2026', ''),
 'US': ('fee', 185, 'USD', 'B1/B2 visitor visa application fee', 'https://travel.state.gov/content/travel/en/us-visas/tourism-visit/visitor.html', 'No issuance (reciprocity) fee for Indian nationals.'),
 'CA': ('fee', 185, 'CAD', 'Visitor visa CAD 100 + biometrics CAD 85', 'https://ircc.canada.ca/english/information/fees/fees.asp', ''),
 'IE': ('fee', 60, 'EUR', 'Short stay C visa, single entry', 'https://www.irishimmigration.ie/preclearance-and-entry-visas-fees/', ''),
 'JP': ('fee', 500, 'INR', 'Single or multiple entry visa', 'https://www.in.emb-japan.go.jp/itpr_en/Visa.html', 'From 1 Jul 2026; VFS service fee is extra.'),
 'SG': ('fee', 2100, 'INR', 'Visa processing fee', 'https://new-delhi.mfa.gov.sg/consular-services/visa-information/', ''),
 'AE': ('fee', 315, 'AED', 'Single-entry tourist visa, 30 days (AED 300 + 5% VAT)', 'https://gdrfad.gov.ae/en/services/f9e586fe-0642-11ec-0320-0050569629e8', ''),
 'TH': ('free', 0, 'THB', 'Visa exemption, up to 60 days', 'https://image.mfa.go.th/mfa/0/Ty8J7f4hKr/Thai_new_Visa_Exemption_and_DTV_Visa..pdf', 'Visa on arrival (15 days) is THB 2,000.'),
 'LK': ('free', 0, 'USD', 'Tourist ETA, 30 days, free of charge', 'https://www.eta.gov.lk/slvisa/visainfo/fees.jsp?locale=en_US', ''),
 'CN': ('fee', 2900, 'INR', 'Single entry visa', 'https://in.china-embassy.gov.cn/eng/lsfw/2consularservice/202610/t20261021_12044639.htm', 'Double entry INR 4,400; multiple INR 5,900 (6 months).'),
 'EG': ('fee', 30, 'USD', 'Tourist e-Visa, single entry', 'https://visa2egypt.gov.eg/eVisa/FAQ', 'Multiple entry USD 65.'),
})
R.update({
 'ID': ('fee', 500000, 'IDR', 'Visa on arrival / e-VOA, 30 days', 'https://evisa.imigrasi.go.id/front/info/evoa', ''),
 'MY': ('fee', 155, 'MYR', 'eVISA: visa fee RM 50 + eVISA processing fee RM 105', 'https://www.imi.gov.my/index.php/en/main-services/visa/visa-fees/', 'Processing fee from https://www.kln.gov.my/web/ind_new-delhi/post/evisa-of-indian-nationals'),
 'PH': ('fee', 2840, 'INR', '9(a) tourist visa, single entry', 'https://newdelhipe.dfa.gov.ph/index.php/newsroom/announcements/1117-faqs-for-short-staying-visitors', 'Visa-free for Indians who hold a valid US, UK, Schengen, Japan, Australia, Canada or Singapore visa.'),
 'JO': ('fee', 40, 'JOD', 'Single entry visa (without Jordan Pass)', 'https://www.jordanpass.jo/contents/FAQs.aspx', ''),
 'AZ': ('fee', 20, 'USD', 'ASAN e-visa state fee (USD 9 service fee extra)', 'https://evisa.gov.az/en/information', ''),
 'GE': ('fee', 20, 'USD', 'e-Visa (2% service fee extra)', 'https://www.evisa.gov.ge/GeoVisa/en/Home/FAQ', ''),
 'KZ': ('free', 0, 'KZT', 'Visa-free up to 14 days', 'https://www.gov.kz/org/mfa-delhi/press/news/details/398872?lang=en', '42 days in any 180.'),
})
R.update({
 'RU': ('fee', 52, 'USD', 'Unified e-visa (about USD 52 with bank and check charges)', 'https://washington.mid.ru/en/consular-services/citizens-usa/visa-to-russia/e_visas/', 'The consular fee alone is not stated separately.'),
})
UNCONFIRMED = {
 'AU': 'Home Affairs pages did not show the subclass 600 charge to our reader; check the Visa Pricing Estimator.',
 'NZ': 'Visitor visa fee depends on country; only the NZD 100 visitor levy was confirmed.',
}
