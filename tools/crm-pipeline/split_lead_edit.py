#!/usr/bin/env python3
"""Replaces the one big Lead.php edit in edits-crm.json with five small ones.

The servers' Lead.php also carries the WhatsApp lead source (SOURCE_WHATSAPP, from the
WhatsApp releases), which this branch does not have, so the whole-class anchor made by
make_anchored_edits.py does not match there. The small edits fit both versions; on this
branch's file they give exactly the same result as the big edit.
    python3 tools/crm-pipeline/split_lead_edit.py <out-dir>/edits-crm.json
"""
import json
import sys

LEAD = 'app/Domains/Marketing/Models/Lead.php'
path = sys.argv[1]
edits = json.load(open(path, encoding='utf-8'))
idx = [i for i, e in enumerate(edits) if e['file'] == LEAD]
if len(idx) != 1:
    sys.exit(f'expected one {LEAD} edit, found {len(idx)}')
i = idx[0]
big = edits[i]
full = big['text']
stages = full[full.index('    /** CRM stages'):full.index('    public const SOURCE_HOLIDAY_ITINERARY')]
small = [
    {'file': LEAD,
     'anchor': "/** A website lead (see the create_marketing_leads_table migration). */\nclass Lead extends Model\n{\n",
     'text': full[full.index('/**\n * A website lead'):full.index('class Lead extends Model\n{\n')] + "class Lead extends Model\n{\n" + stages,
     'marker': ' * A website lead (see the create_marketing_leads_table migration). Staff work it'},
    {'file': LEAD,
     'anchor': "    /** A chat, WhatsApp or call the travel assistant passed to the team. */\n    public const SOURCE_ASSISTANT = 'assistant';\n",
     'text': "    /** A chat, WhatsApp or call the travel assistant passed to the team. */\n    public const SOURCE_ASSISTANT = 'assistant';\n\n"
             "    /** Added by staff in CRM (a call, a walk-in, a referral). */\n    public const SOURCE_MANUAL = 'manual';\n",
     'marker': "public const SOURCE_MANUAL = 'manual';"},
    {'file': LEAD,
     'anchor': '    public const SOURCES = [self::SOURCE_HOLIDAY_ITINERARY, self::SOURCE_VISA_CHECKLIST, self::SOURCE_VISA_APPLY, self::SOURCE_ASSISTANT',
     'text': '    public const SOURCES = [self::SOURCE_HOLIDAY_ITINERARY, self::SOURCE_VISA_CHECKLIST, self::SOURCE_VISA_APPLY, self::SOURCE_ASSISTANT, self::SOURCE_MANUAL',
     'marker': 'self::SOURCE_ASSISTANT, self::SOURCE_MANUAL'},
    {'file': LEAD,
     'anchor': "        'marketing_consent', 'consent_at', 'user_id', 'ip',\n    ];\n",
     'text': full[full.index("        'marketing_consent', 'consent_at', 'user_id', 'ip',\n"):full.index("    protected $casts")].rstrip('\n') + '\n',
     'marker': "'stage', 'assigned_to', 'follow_up_at'"},
    {'file': LEAD,
     'anchor': "        'consent_at' => 'datetime',\n    ];\n}",
     'text': full[full.index("        'consent_at' => 'datetime',\n"):].rstrip('\n'),
     'marker': 'public function isClosed(): bool'},
]
# Same result as the big edit on the file it was made from.
t = big['anchor']
for e in small:
    assert t.count(e['anchor']) == 1, e['marker']
    t = t.replace(e['anchor'], e['text'], 1)
assert t == big['text'], 'small edits do not give the same Lead.php'
edits[i:i + 1] = small
json.dump(edits, open(path, 'w', encoding='utf-8'), indent=1, ensure_ascii=False)
print(f'{LEAD}: 1 edit split into {len(small)}')
