// Who's travelling and the contact details, shown on the same page as the trip
// itself (Dec 23 2026: one booking page instead of Review → Travellers).
// submit() checks the form and holds the booking, then opens payment.
// Guests book without an account (flights, hotels, buses, holidays); a guest
// session can only open its own booking and never signs the guest in.
import React, { forwardRef, useImperativeHandle, useState } from 'react';
import { Text, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../api';
import { Service, TravellerField } from '../services';
import * as paxr from '../paxRules';
import { flow, useApp } from '../store';
import { Button, Card, Choice, DateField, H2, Input, Muted } from './ui';
import { C } from '../theme';
import { PassportScan } from './PassportScan';
import { PhoneField } from './PhoneField';
import { SingleNameBox, lockedBox } from './SingleNameBox';
import * as single from '../singleName';

const pretty = (v: string) => v.replace(/_/g, ' ');

// No gender question on the booking page (Saravanan, Dec 29: "Prefix is
// sufficient"). The title decides it, the same list and mapping as the
// website: adults Mr, Mrs, Ms; children Master, Miss. Mr and Master are
// male, Mrs, Ms and Miss female.
export const TITLE_GENDER: Record<string, string> = { Mr: 'male', Master: 'male', Mrs: 'female', Ms: 'female', Miss: 'female' };
export const genderFromTitle = (title?: string) => TITLE_GENDER[String(title || '')] || '';
const SHOWN = (f: TravellerField) => f[0] !== 'gender';

export type TravellerFormHandle = { submit: () => Promise<boolean> };

export const TravellerForm = forwardRef<TravellerFormHandle, { svc: Service; pick: any }>(function TravellerForm({ svc, pick }, ref) {

  const { user, partner, signIn, toast } = useApp();
  const count = pick ? svc.pax(pick.query) : 1;
  const base: TravellerField[] = typeof svc.traveller === 'function' ? svc.traveller(pick?.offer, pick?.query) : svc.traveller;
  // International flights, insurance abroad and visas: optional passport upload
  // that fills the traveller's own fields (rules below still apply).
  const pp = pick && svc.passport && svc.passport.when(pick.offer, pick.query) ? svc.passport : null;
  const fields: TravellerField[] = pp ? [...base, ...pp.fields] : base;
  const q = pick?.query || {};
  const rules: paxr.PaxRules = svc.paxRules && pick ? svc.paxRules(pick.offer, q) : {};
  const last = rules.last || q.trip_end_date || q.departure_date || q.travel_date || q.check_out_date;
  // Flights with children/infants: each passenger has a type (adult, child,
  // infant) with its own titles and date-of-birth rules.
  const typeOf = (i: number): paxr.PaxType | null => (svc.paxType && pick ? svc.paxType(pick.query, i) : null);
  const fieldsFor = (i: number): TravellerField[] => {
    const t = typeOf(i);
    if (!t) return fields;
    return fields.map((f) => {
      if (f[0] === 'title' && f[3]) return [f[0], f[1], f[2], t === 'adult' ? ['Mr', 'Mrs', 'Ms'] : ['Master', 'Miss'], f[4]] as TravellerField;
      if (f[0] === 'dob' && t !== 'adult') return ['dob', 'Date of birth', 'date'] as TravellerField;
      return f;
    });
  };
  const first = q.departure_date || q.travel_date;
  const [people, setPeople] = useState<Record<string, string>[]>(() => Array.from({ length: count }, (_, i) => {
    const p: Record<string, string> = {};
    for (const [name, , type, opts] of fieldsFor(i)) p[name] = type === 'select' && opts ? opts[0] : '';
    for (const name of pp?.hidden || []) if (!(name in p)) p[name] = '';
    // What the search card already knows (a child's age, a date of birth, room sharing).
    Object.assign(p, (pick && svc.prefill ? svc.prefill(q, i) : null) || {});
    if ('gender' in p) p.gender = genderFromTitle(p.title);
    if (i === 0 && user && !partner) { p.name = user.name; p.first_name = user.name.split(' ')[0]; p.last_name = user.name.split(' ').slice(1).join(' '); }
    return p;
  }));
  // A partner books for a customer: the ticket goes to the customer's contact.
  const [email, setEmail] = useState(partner ? '' : user?.email || '');
  const [phone, setPhone] = useState(partner ? '' : user?.phone || '');


  // Picking a title sets the (hidden) gender the supplier needs.
  const set = (i: number, k: string, v: string) => setPeople((pp) => pp.map((p, j) => {
    if (j !== i) return p;
    const next = { ...p, [k]: v };
    if (k === 'title' && 'gender' in p) next.gender = genderFromTitle(v);
    return next;
  }));
  const canGuest = !!svc.guest;
  // "Adult 1 (lead)", "Child 1", "Infant 1"; other services number everyone.
  const heading = (i: number) => {
    const t = typeOf(i);
    if (!t) return `${svc.key === 'hotel' ? 'Guest' : svc.key === 'visa' ? 'Applicant' : 'Traveller'} ${i + 1}`;
    return `${paxr.TYPE_LABEL[t]} ${people.slice(0, i + 1).filter((_, j) => typeOf(j) === t).length}`;
  };
  const typeNote: Record<string, string> = { child: '2 to 11 years on the travel date', infant: 'Under 2 for the whole trip, travels on an adult\'s lap' };

  const submit = async (): Promise<boolean> => {
    const required = (i: number) => fieldsFor(i).filter(([n, , t, , optional]) => t !== 'select' && !optional && !['date_of_birth', 'nationality'].includes(n)).map(([n]) => n);
    if (people.some((p, i) => required(i).some((n) => !String(p[n] || '').trim()))) { toast("Please fill in every traveller's details."); return false; }
    for (let i = 0; i < people.length; i++) {
      const t = typeOf(i);
      const why = t && paxr.typeProblem(t, people[i].dob, first, last);
      if (why) { toast(`${heading(i)}: ${why}`); return false; }
    }
    const bad = (svc.key === 'flight' ? single.problem(people) : null) || paxr.problem(people, rules);
    if (bad) { toast(bad); return false; }
    if (!/^\S+@\S+\.\S+$/.test(email.trim())) { toast('Please enter a valid contact email.'); return false; }
    const guest = !user;
    if (guest && !canGuest) { toast(`Please sign in or create an account to book ${svc.label.toLowerCase()}.`); return false; }
    const rows = people.map((p) => Object.fromEntries(Object.entries(p).map(([k, v]) => [k, String(v).trim()])));
    const payload: Record<string, any> = { ...svc.hold(pick.offer, pick.query, rows, pick.extra || {}), contact_email: email.trim(), contact_phone: phone.trim() || undefined };
    if (guest) Object.assign(payload, { guest_name: (rows[0].name || `${rows[0].first_name || ''} ${rows[0].last_name || ''}`).trim(), guest_email: email.trim(), guest_phone: phone.trim() || undefined });
    const path = svc.bookPath ? svc.bookPath(pick.offer, guest) : (guest ? (svc.guest as string) : (svc.base as string));
    try {
      const r = await api('POST', path, payload);
      if (r.token) await signIn(r.token, r.user); // guest session for this booking only
      flow.booking = { svc: svc.key, booking: r.data, offer: pick.offer };
      router.push({ pathname: '/payment', params: { svc: svc.key, id: String(r.data.id) } });
      return true;
    } catch (e: any) { toast(e.message); return false; }
  };
  useImperativeHandle(ref, () => ({ submit }));

  return (
    <View testID="traveller-form">
        {user ? (
          <Card><View style={{ flexDirection: 'row', gap: 8, alignItems: 'center' }}><Ionicons name="person-circle" size={22} color={C.ok} /><Text style={{ flex: 1 }} testID="booking-as">{partner ? 'Booking for a customer as ' : 'Booking as '}<Text style={{ fontWeight: '700' }}>{user.name}</Text>{partner ? '. Paid from your wallet or credit; the ticket goes to the customer contact below.' : ''}</Text></View></Card>
        ) : (
          <Card>
            <H2>{canGuest ? 'Sign in or continue as a guest' : 'Sign in to continue'}</H2>
            <Muted>{canGuest ? 'Sign in to use your wallet and see this trip in My Trips. Or just fill in the details below: no account or password needed.' : `${svc.label} need an account. Sign in or create one in seconds.`}</Muted>
            <Button kind="ghost" title={canGuest ? 'Sign in' : 'Sign in or create account'} icon="log-in-outline" onPress={() => router.push({ pathname: '/login', params: { back: '1' } })} style={{ marginTop: 10 }} testID="trav-login" />
          </Card>
        )}

        {people.map((p, i) => (
          <Card key={i}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 12 }}>
              <View style={{ width: 30, height: 30, borderRadius: 15, backgroundColor: C.primarySoft, alignItems: 'center', justifyContent: 'center' }}><Ionicons name="person" size={16} color={C.primaryDark} /></View>
              <View style={{ flex: 1 }} testID={`p${i}-heading`}>
                <H2 style={{ marginBottom: 0 }}>{heading(i)}{i === 0 ? ' (lead)' : ''}</H2>
                {typeNote[typeOf(i) || ''] ? <Muted style={{ fontSize: 12 }}>{typeNote[typeOf(i) || '']}</Muted> : null}
              </View>
            </View>
            {i === 0 && rules.passport ? <Muted style={{ marginBottom: 10, color: '#92400e' }}>{paxr.passportNote(last)}</Muted> : null}
            {pp ? <PassportScan module={svc.key} travelDate={pp.date(pick.query)} testID={`p${i}-passport`}
              onConfirm={(f, scan) => setPeople((all) => all.map((x, j) => (j === i ? { ...x, ...Object.fromEntries(Object.entries(pp.fill(f, scan)).filter(([k, v]) => v != null && k in x && k !== 'gender').map(([k, v]) => [k, String(v)])) } : x)))}
              onRemove={() => set(i, 'passport_scan_id', '')} /> : null}
            {fieldsFor(i).filter(SHOWN).map(([name, label, type, opts]) => type === 'select' && opts
              ? <Choice key={name} label={label} value={p[name]} options={opts.map((o) => [o, pretty(o)])} onChange={(v) => set(i, name, v)} testID={`p${i}-${name}`} />
              : type === 'date'
                ? <DateField key={name} label={label} value={p[name]} onChange={(v) => set(i, name, v)} testID={`p${i}-${name}`} {...(typeOf(i) && name === 'dob' ? paxr.typeLimits(typeOf(i)!, first, last) : paxr.limits(name, last))} />
                : <Input key={name} label={label} value={p[name]} onChangeText={(v) => set(i, name, v)} testID={`p${i}-${name}`} keyboardType={type === 'number' ? 'number-pad' : 'default'} autoCapitalize={name.includes('passport') || name === 'document_number' ? 'characters' : 'words'}
                  editable={!(svc.key === 'flight' && (name === 'first_name' || name === 'last_name') && lockedBox(p, pick?.offer, name === 'first_name' ? 'first' : 'last'))} />)}
            {svc.key === 'flight' && pick ? <SingleNameBox p={p} i={i} offer={pick.offer} onChange={(patch) => setPeople((all) => all.map((x, j) => (j === i ? { ...x, ...patch } : x)))} /> : null}
          </Card>
        ))}

        <Card>
          <H2>{partner ? "Customer's contact details" : 'Contact details'}</H2>
          <Muted style={{ marginBottom: 10 }}>{partner ? 'The ticket and updates are sent here. Use your own email to keep the ticket yourself.' : 'We send your ticket and updates here.'}</Muted>
          <Input label="Email" icon="mail-outline" value={email} onChangeText={setEmail} keyboardType="email-address" autoCapitalize="none" autoComplete="email" testID="c-email" />
          <PhoneField label="Mobile" value={phone} onChange={setPhone} testID="c-phone" />
        </Card>
    </View>
  );
});
