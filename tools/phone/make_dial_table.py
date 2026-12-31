#!/usr/bin/env python3
"""Writes tools/phone/dial-table.json: [ISO, dial code, shortest, longest mobile
number] for every country, from Google's libphonenumber data (pip install
phonenumbers). Run again when that data changes; then rebuild with
tools/phone/patch_phone.py."""
import json
import pathlib

import phonenumbers
from phonenumbers import PhoneMetadata

rows = []
for region in sorted(phonenumbers.SUPPORTED_REGIONS):
    md = PhoneMetadata.metadata_for_region(region)
    if not md:
        continue
    mob = md.mobile
    lens = mob.possible_length if mob and mob.possible_length and mob.possible_length[0] != -1 else md.general_desc.possible_length
    rows.append([region, md.country_code, min(lens), max(lens)])
out = pathlib.Path(__file__).with_name('dial-table.json')
out.write_text(json.dumps(rows, separators=(',', ':')), encoding='utf-8')
print(f'{len(rows)} countries -> {out}')
