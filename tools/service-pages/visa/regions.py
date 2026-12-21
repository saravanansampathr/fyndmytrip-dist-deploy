"""Region of each country for the Visa page filter chips (ISO 3166 alpha-2)."""
MIDDLE_EAST = set('AE SA QA OM BH KW JO LB IL PS IQ IR SY YE'.split())
EUROPE = set('''AD AL AM AT AX AZ BA BE BG BY CH CY CZ DE DK EE ES FI FO FR GB GE GI GR HR HU IE IM IS IT
 LI LT LU LV MC MD ME MK MT NL NO PL PT RO RS RU SE SI SK SM TR UA VA XK GL'''.split())
AFRICA = set('''AO BF BI BJ BW CD CF CG CI CM CV DJ DZ EG ER ET GA GH GM GN GQ GW KE KM LR LS LY MA MG ML MR
 MU MW MZ NA NE NG RE RW SC SD SH SL SN SO SS ST SZ TD TG TN TZ UG YT ZA ZM ZW EH'''.split())
AMERICAS = set('''AG AI AR AW BB BL BM BO BQ BR BS BZ CA CL CO CR CU CW DM DO EC FK GD GF GP GT GY HN HT JM
 KN KY LC MF MQ MS MX NI PA PE PM PR PY SR SV SX TC TT US UY VC VE VG VI'''.split())
OCEANIA = set('AS AU CK FJ FM GU KI MH MP NC NF NR NU NZ PF PG PN PW SB TK TO TV VU WF WS TF'.split())


def region(cc):
    cc = cc.upper()
    for name, s in (('Middle East', MIDDLE_EAST), ('Europe', EUROPE), ('Africa', AFRICA),
                    ('Americas', AMERICAS), ('Oceania', OCEANIA)):
        if cc in s:
            return name
    return 'Asia'
