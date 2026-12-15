#!/usr/bin/env python3
"""Bonton Holidays (old white-label, partner.bontonholidays.com) -> staging CSVs
for `php artisan legacy:import`.

Input: the tab-separated files read (read-only) from the Bonton partner
portal: agents.tsv, customers.tsv, air.tsv, bus.tsv, hotel.tsv,
insurance.tsv, receipts.tsv, ledger.tsv (see docs/migration/OLD_PORTAL_IMPORT.md,
"Bonton Holidays").

    python3 -I tools/legacy/bonton_to_staging.py <raw_dir> <staging_dir> [--balance=shown|ledger]

FyndMyTrip's own Bonton account (agent 21053, "Afynd Private Limited") is the
white-label owner: its bookings come over as FyndMyTrip customer/guest
bookings; its own wallet with Bonton is FyndMyTrip's supplier account and is
not imported as a wallet. Every other Bonton agent becomes a FyndMyTrip agent
with its full wallet history.
"""
import csv, os, re, sys
from collections import defaultdict
from decimal import Decimal

OWN = '21053'
MODULES = {'air': 'flight', 'bus': 'bus', 'hotel': 'hotel', 'insurance': 'insurance'}
STATUS = {'confirmed': 'confirmed', 'cancelled': 'cancelled', 'partially cancelled': 'confirmed',
          'payment failed': 'failed', 'booking failed': 'failed', 'rejected': 'rejected'}
REF = re.compile(r'^(FLT|BUS|HTL|INS|VIS)\d+$')


def read(d, name):
    p = os.path.join(d, name + '.tsv')
    if not os.path.exists(p):
        return []
    with open(p, newline='', encoding='utf-8') as f:
        return list(csv.DictReader(f, delimiter='\t', quoting=csv.QUOTE_NONE))


def write(d, name, cols, rows):
    with open(os.path.join(d, name + '.csv'), 'w', newline='', encoding='utf-8') as f:
        w = csv.DictWriter(f, fieldnames=cols, extrasaction='ignore')
        w.writeheader()
        for r in rows:
            w.writerow(r)
    return len(rows)


def day(v):
    return (v or '').replace('T', ' ').split('.')[0]


def phone(code, no):
    no = re.sub(r'[^\d+]', '', no or '')
    code = re.sub(r'\D', '', code or '')
    if not no:
        return ''
    if no.startswith('+') or not code or len(code) > 4 or no.startswith(code) and len(no) > 10:
        return no
    return '+' + code + no.lstrip('0')


def main(raw, out, balance_from='shown'):
    os.makedirs(out, exist_ok=True)
    agents = read(raw, 'agents')
    codes = {a['agent_code'] for a in agents}

    # ---- agents (every Bonton partner except our own white-label account)
    arows = []
    for a in agents:
        if a['agent_code'] == OWN:
            continue
        addr = ', '.join(x for x in [a['address_line1'], a['address_line2'], a['city_name'], a['pincode']] if x.strip())
        arows.append({
            'legacy_id': a['agent_code'], 'agent_code': 'BT' + a['agent_code'], 'type': 'agent',
            'company_name': a['agency_name'], 'legal_name': a['agency_name'], 'email': a['email_address'].strip(),
            'contact_name': a['contact_person'], 'phone': phone(a['mobile_code'], a['mobile_no']),
            'gstin': a['gst_number'], 'pan': a['pan_number'], 'address': addr,
            # Bonton's "Inactive" only means no recent bookings; blocked is the real stop.
            'status': 'suspended' if a['is_blocked'] == 'true' else 'active',
            'created_at': day(a['entry_date_time']),
        })

    # ---- customers (one per email; first sign-up wins)
    crows, by_email, by_phone = [], {}, {}
    for c in sorted(read(raw, 'customers'), key=lambda c: c['entry_date_time']):
        email = c['email_address'].strip().lower()
        if not re.match(r'^[^@\s]+@[^@\s]+\.[a-z]{2,}$', email):
            email = ''
        ph = phone(c['mobile_code'], c['mobile_no'])
        key = email or ph
        if not key or key in by_email:
            continue
        lid = 'btc:' + key
        by_email[key] = lid
        if ph:
            by_phone.setdefault(re.sub(r'\D', '', ph)[-10:], lid)
        crows.append({'legacy_id': lid, 'email': email, 'phone': ph, 'name': c['customer_name'].strip() or c['title'],
                      'status': 'suspended' if c['is_blocked'] == 'true' else 'active', 'created_at': day(c['entry_date_time'])})

    # ---- amounts per booking from the wallet ledgers and receipts (the
    # booking lists show 0 as the price for bus/hotel/insurance).
    ledger = read(raw, 'ledger')
    debit_by_ref = defaultdict(Decimal)
    for l in ledger:
        if REF.match(l['reference_number']) and l['particular'].lower().startswith(('flight booking of', 'bus booking of', 'hotel booking of', 'insurance booking of', 'visa apply')):
            if l['agent'] != OWN or l['reference_number'] not in debit_by_ref:
                debit_by_ref[l['reference_number']] = max(debit_by_ref[l['reference_number']], Decimal(l['debit'] or 0))
    paid_by_ref = defaultdict(Decimal)
    receipts = read(raw, 'receipts')
    for r in receipts:
        if REF.match(r['transaction_ref_no']) and r['receipt_status'] == 'Confirmed':
            paid_by_ref[r['transaction_ref_no']] += Decimal(r['payment_amount'] or 0)

    # ---- bookings + lead passenger
    brows, prows, booked = [], [], set()
    for f, module in MODULES.items():
        for b in read(raw, f):
            ref = b['booking_ref_no']
            code = b.get('r=>code[r.agent_id]||r.agent_id', '')
            agent = code if code in codes and code != OWN else ''
            price = Decimal(b.get('purchase_price') or 0)
            if price == 0:
                price = debit_by_ref.get(ref) or paid_by_ref.get(ref) or Decimal(0)
            contact_phone = re.sub(r'\D', '', b.get('contact_number', ''))
            cust = '' if agent else by_phone.get(contact_phone[-10:], '')
            start = b.get('travelDate') or b.get('boardingDate') or b.get('check_in_date') or b.get('startDate') or ''
            end = b.get('droppingDate') or b.get('check_out_date') or b.get('endDate') or ''
            origin = b.get('from_airport_code') or b.get('sourceCity') or b.get('from_city') or ''
            dest = b.get('to_airport_code') or b.get('destination') or b.get('hotel_name') or ''
            notes = '; '.join(f'{k}: {v}' for k, v in [
                ('Bonton status', b['status']), ('PNR', b.get('pnr')), ('GDS PNR', b.get('gds_pnr')), ('Fare', b.get('fareClass')),
                ('Trip', b.get('tripType')), ('Cabin', b.get('cabin')), ('Pax', ' '.join(x for x in [b.get('adults') and f"{b['adults']}A", b.get('child') and f"{b['child']}C", b.get('infants') and f"{b['infants']}I"] if x) or b.get('pax')),
                ('Seats', b.get('seats')), ('Operator', b.get('travels')), ('Bus type', b.get('bus_type')), ('Hotel', b.get('hotel_name')),
                ('Rooms', b.get('no_of_rooms')), ('Nights', b.get('no_of_nights')), ('Policy', b.get('policyNumber')),
                ('Paid by', b.get('mop')), ('Gateway', b.get('payment_gateway_name') or b.get('payment_gateway')), ('Channel', b.get('user_type')), ('Device', b.get('device')),
                ('Booked for', b.get('customer_name') if agent else None)] if v)
            brows.append({
                'legacy_id': ref, 'booking_code': ref, 'module': module, 'status': STATUS.get(b['status'].lower(), b['status'].lower()),
                'booked_at': day(b['bookingDate']), 'total_amount': str(price), 'currency': 'INR',
                'agent_legacy_id': agent, 'customer_legacy_id': cust,
                'travel_date_start': day(start), 'travel_date_end': day(end), 'origin': origin, 'destination': dest,
                'carrier': b.get('operating_carrier', ''), 'supplier': b.get('supplier_name', ''), 'supplier_ref': b.get('supplier_ref_no', '') or b.get('tin', ''),
                'ticket_numbers': b.get('ticket_no', '') or b.get('pnr', ''), 'is_international': '1' if (b.get('travelType') or '').lower().startswith('int') or b.get('is_domestic') == 'false' else '0',
                'contact_name': b.get('lead_pax_name', ''), 'contact_phone': b.get('contact_number', ''), 'notes': notes,
            })
            booked.add(ref)
            if b.get('lead_pax_name'):
                prows.append({'booking_legacy_id': ref, 'name': b['lead_pax_name'], 'type': 'adult'})

    # ---- payments: receipts that paid for a booking we bring over
    payrows = []
    for r in receipts:
        if r['transaction_ref_no'] in booked:
            payrows.append({'legacy_id': r['receipt_ref_no'], 'booking_legacy_id': r['transaction_ref_no'], 'amount': r['payment_amount'],
                            'status': 'success' if r['receipt_status'] == 'Confirmed' else r['receipt_status'].lower(), 'paid_at': day(r['receipt_request_date']),
                            'gateway': r['pg_name'], 'gateway_txn_id': r['pg_payment_ref_no'], 'currency': r['payment_currency'] or 'INR', 'method': r['mode_of_payment']})

    # ---- wallet history of every partner
    wrows, closing, seq = [], {}, defaultdict(int)
    for l in ledger:
        a = l['agent']
        if a == OWN or a not in codes:
            continue
        if l['particular'] == 'Opening Balance' and Decimal(l['debit'] or 0) == 0 and Decimal(l['credit'] or 0) == 0:
            continue
        seq[a] += 1
        cr, dr = Decimal(l['credit'] or 0), Decimal(l['debit'] or 0)
        p = l['particular'].lower()
        kind = ('topup' if 'topup' in p or 'top-up' in p or 'recharge' in p else
                'refund' if 'refund' in p or 'amendment' in p and cr > 0 else
                'commission' if 'commission' in p else
                'adjustment' if 'withdraw' in p or 'service charge' in p else
                'booking')
        ref = l['reference_number']
        wrows.append({'legacy_id': f'bt:{a}:{seq[a]}', 'owner_type': 'agent', 'owner_legacy_id': a,
                      'entry_type': 'credit' if cr > 0 else 'debit', 'amount': str(cr if cr > 0 else dr), 'created_at': l['datetime'],
                      'balance_after': l['balance'], 'type': kind, 'booking_legacy_id': ref if ref in booked else '',
                      'remarks': ' | '.join(x for x in [l['particular'], l['remark'], l['user_remark']] if x), 'reference': ref})
        closing[a] = l['balance']
    brows_bal = []
    for a in agents:
        c = a['agent_code']
        if c == OWN:
            continue
        bal = a['balance'] if balance_from == 'shown' else closing.get(c, a['balance'])
        brows_bal.append({'owner_type': 'agent', 'owner_legacy_id': c, 'balance': bal, 'currency': a['currency'] or 'INR'})

    n = {
        'agents': write(out, 'agents', ['legacy_id', 'company_name', 'email', 'type', 'contact_name', 'phone', 'gstin', 'pan', 'address', 'status', 'created_at', 'agent_code', 'legal_name'], arows),
        'customers': write(out, 'customers', ['legacy_id', 'email', 'phone', 'name', 'status', 'created_at'], crows),
        'bookings': write(out, 'bookings', ['legacy_id', 'module', 'status', 'booked_at', 'total_amount', 'booking_code', 'agent_legacy_id', 'customer_legacy_id', 'travel_date_start', 'travel_date_end', 'origin', 'destination', 'carrier', 'supplier', 'supplier_ref', 'ticket_numbers', 'is_international', 'currency', 'contact_name', 'contact_phone', 'notes'], brows),
        'passengers': write(out, 'passengers', ['booking_legacy_id', 'name', 'type'], prows),
        'payments': write(out, 'payments', ['legacy_id', 'booking_legacy_id', 'amount', 'status', 'paid_at', 'gateway', 'gateway_txn_id', 'currency', 'method'], payrows),
        'wallet_transactions': write(out, 'wallet_transactions', ['legacy_id', 'owner_type', 'owner_legacy_id', 'entry_type', 'amount', 'created_at', 'balance_after', 'type', 'booking_legacy_id', 'remarks', 'reference'], wrows),
        'wallet_balances': write(out, 'wallet_balances', ['owner_type', 'owner_legacy_id', 'balance', 'currency'], brows_bal),
    }
    print(n)


if __name__ == '__main__':
    args = [a for a in sys.argv[1:] if not a.startswith('--')]
    bal = next((a.split('=', 1)[1] for a in sys.argv[1:] if a.startswith('--balance=')), 'shown')
    main(args[0], args[1], bal)
