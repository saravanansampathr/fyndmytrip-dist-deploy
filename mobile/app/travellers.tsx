// Who's travelling, contact details, then hold the booking. Guests book
// without an account (flights, hotels, buses, holidays); a guest session can
// only open its own booking and never signs the guest in.
import React, { useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../src/api';
import { SERVICES, TravellerField } from '../src/services';
import * as paxr from '../src/paxRules';
import { flow, useApp } from '../src/store';
import { money } from '../src/money';
import { Button, Card, Choice, DateField, Empty, H2, Input, Muted, StickyBar, Steps, Trust } from '../src/components/ui';
import { C } from '../src/theme';
import { PassportScan } from '../src/components/PassportScan';
import { ServiceIcon } from '../src/components/ServiceIcon';

const pretty = (v: string) => v.replace(/_/g, ' ');

const TITLE_GENDER: Record<string, string> = { Mr: 'male', Master: 'male', Mrs: 'female', Ms: 'female', Miss: 'female' };

export default function Travellers() {
  const { svc: key } = useLocalSearchParams<{ svc: string }>();
  const svc = SERVICES[key || 'flight'];
  const { user, partner, signIn, toast } = useApp();
  const pick = flow.pick;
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
      if (f[0] === 'title' && f[3]) return [f[0], f[1], f[2], t === 'adult' ? ['Mr', 'Mrs', 'Ms', 'Dr'] : ['Master', 'Miss'], f[4]] as TravellerField;
      if (f[0] === 'dob' && t !== 'adult') return ['dob', 'Date of birth', 'date'] as TravellerField;
      return f;
    });
  };
  const first = q.departure_date || q.travel_date;
  const [people, setPeople] = useState<Record<string, string>[]>(() => Array.from({ length: count }, (_, i) => {
    const p: Record<string, string> = {};
    for (const [name, , type, opts] of fieldsFor(i)) p[name] = type === 'select' && opts ? opts[0] : '';
    for (const name of pp?.hidden || []) if (!(name in p)) p[name] = '';
    if (i === 0 && user && !partner) { p.name = user.name; p.first_name = user.name.split(' ')[0]; p.last_name = user.name.split(' ').slice(1).join(' '); }
    return p;
  }));
  // A partner books for a customer: the ticket goes to the customer's contact.
  const [email, setEmail] = useState(partner ? '' : user?.email || '');
  const [phone, setPhone] = useState(partner ? '' : user?.phone || '');
  const [busy, setBusy] = useState(false);

  if (!pick || pick.svc !== svc.key) return <Empty title="Please start your search again" />;

  // Picking a title also picks the matching gender, as OTA forms do (it can
  // still be changed); Dr says nothing about gender, so it leaves it alone.
  const set = (i: number, k: string, v: string) => setPeople((pp) => pp.map((p, j) => {
    if (j !== i) return p;
    const next = { ...p, [k]: v };
    if (k === 'title' && 'gender' in p && TITLE_GENDER[v]) next.gender = TITLE_GENDER[v];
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

  const submit = async () => {
    const required = (i: number) => fieldsFor(i).filter(([n, , t, , optional]) => t !== 'select' && !optional && !['date_of_birth', 'nationality'].includes(n)).map(([n]) => n);
    if (people.some((p, i) => required(i).some((n) => !String(p[n] || '').trim()))) { toast("Please fill in every traveller's details."); return; }
    for (let i = 0; i < people.length; i++) {
      const t = typeOf(i);
      const why = t && paxr.typeProblem(t, people[i].dob, first, last);
      if (why) { toast(`${heading(i)}: ${why}`); return; }
    }
    const bad = paxr.problem(people, rules);
    if (bad) { toast(bad); return; }
    if (!/^\S+@\S+\.\S+$/.test(email.trim())) { toast('Please enter a valid contact email.'); return; }
    const guest = !user;
    if (guest && !canGuest) { toast(`Please sign in or create an account to book ${svc.label.toLowerCase()}.`); return; }
    setBusy(true);
    const rows = people.map((p) => Object.fromEntries(Object.entries(p).map(([k, v]) => [k, String(v).trim()])));
    const payload: Record<string, any> = { ...svc.hold(pick.offer, pick.query, rows, pick.extra || {}), contact_email: email.trim(), contact_phone: phone.trim() || undefined };
    if (guest) Object.assign(payload, { guest_name: (rows[0].name || `${rows[0].first_name || ''} ${rows[0].last_name || ''}`).trim(), guest_email: email.trim(), guest_phone: phone.trim() || undefined });
    const path = svc.bookPath ? svc.bookPath(pick.offer, guest) : (guest ? (svc.guest as string) : (svc.base as string));
    try {
      const r = await api('POST', path, payload);
      if (r.token) await signIn(r.token, r.user); // guest session for this booking only
      flow.booking = { svc: svc.key, booking: r.data, offer: pick.offer };
      router.push({ pathname: '/payment', params: { svc: svc.key, id: String(r.data.id) } });
    } catch (e: any) { toast(e.message); }
    setBusy(false);
  };

  return (
    <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={90}>
      <Steps at={1} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 130 }} keyboardShouldPersistTaps="handled">
        <Card style={{ flexDirection: 'row', gap: 12, alignItems: 'center' }}>
          <ServiceIcon svc={svc.key} size={42} variant="soft" />
          <View style={{ flex: 1 }}>
            <Text style={{ fontWeight: '700', color: C.ink, fontSize: 15 }}>{svc.title(pick.offer)}</Text>
            <Muted numberOfLines={1}>{[svc.subtitle(pick.offer), pick.extra?.seats?.length ? `Seats ${pick.extra.seats.join(', ')}` : ''].filter(Boolean).join(' · ')}</Muted>
          </View>
        </Card>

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
              onConfirm={(f, scan) => setPeople((all) => all.map((x, j) => (j === i ? { ...x, ...Object.fromEntries(Object.entries(pp.fill(f, scan)).filter(([k, v]) => v != null && k in x).map(([k, v]) => [k, String(v)])) } : x)))}
              onRemove={() => set(i, 'passport_scan_id', '')} /> : null}
            {fieldsFor(i).map(([name, label, type, opts]) => type === 'select' && opts
              ? <Choice key={name} label={label} value={p[name]} options={opts.map((o) => [o, pretty(o)])} onChange={(v) => set(i, name, v)} testID={`p${i}-${name}`} />
              : type === 'date'
                ? <DateField key={name} label={label} value={p[name]} onChange={(v) => set(i, name, v)} testID={`p${i}-${name}`} {...(typeOf(i) && name === 'dob' ? paxr.typeLimits(typeOf(i)!, first, last) : paxr.limits(name, last))} />
                : <Input key={name} label={label} value={p[name]} onChangeText={(v) => set(i, name, v)} testID={`p${i}-${name}`} keyboardType={type === 'number' ? 'number-pad' : 'default'} autoCapitalize={name.includes('passport') || name === 'document_number' ? 'characters' : 'words'} />)}
          </Card>
        ))}

        <Card>
          <H2>{partner ? "Customer's contact details" : 'Contact details'}</H2>
          <Muted style={{ marginBottom: 10 }}>{partner ? 'The ticket and updates are sent here. Use your own email to keep the ticket yourself.' : 'We send your ticket and updates here.'}</Muted>
          <Input label="Email" icon="mail-outline" value={email} onChangeText={setEmail} keyboardType="email-address" autoCapitalize="none" autoComplete="email" testID="c-email" />
          <Input label="Mobile" icon="call-outline" value={phone} onChangeText={setPhone} keyboardType="phone-pad" placeholder="+91" autoComplete="tel" testID="c-phone" />
        </Card>
        <Trust />
      </ScrollView>
      <StickyBar label="Estimated" amount={money(pick.estimate)}>
        <Button title="Continue to payment" icon="arrow-forward" busy={busy} onPress={submit} testID="to-payment" />
      </StickyBar>
    </KeyboardAvoidingView>
  );
}
