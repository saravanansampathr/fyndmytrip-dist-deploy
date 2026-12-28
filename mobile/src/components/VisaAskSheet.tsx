// A country we help with but have no visa price for yet (Dec 22): what it needs, the
// documents checklist by email (a lead in CRM → Leads, offers box unticked), and our visa desk.
import React, { useEffect, useState } from 'react';
import { Pressable, ScrollView, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import * as WebBrowser from 'expo-web-browser';
import { Sheet } from './Sheet';
import { Button, Input } from './ui';
import { api } from '../api';
import { useApp } from '../store';
import { WEBSITE_URL } from '../config';
import { C, T } from '../theme';
import { money } from '../money';
import { useVisaFees, visaServiceFee, visaSplit } from '../visaFees';

export function VisaAskSheet({ row, onClose }: { row: any | null; onClose: () => void }) {
  const { user } = useApp() as any;
  const fees = useVisaFees();
  const [name, setName] = useState(''), [email, setEmail] = useState(''), [phone, setPhone] = useState('');
  const [offers, setOffers] = useState(false), [busy, setBusy] = useState(false), [msg, setMsg] = useState(''), [err, setErr] = useState('');
  useEffect(() => { if (row) { setName(user?.name || ''); setEmail(user?.email || ''); setPhone(user?.phone || ''); setOffers(false); setMsg(''); setErr(''); } }, [row]);
  if (!row) return null;
  const country = String(row.short || row.destination_country_name || '').replace(/ \(.*/, '');
  const send = async () => {
    if (!name.trim() || !/^\S+@\S+\.\S+$/.test(email.trim())) { setErr('Please enter your name and a valid email.'); return; }
    setBusy(true); setErr('');
    try {
      const r: any = await api('POST', `/visa-checklists/${row.cc}`, { name: name.trim(), email: email.trim(), phone: phone.trim() || undefined, marketing_consent: offers });
      setMsg(r?.message || `We have emailed the ${country} checklist to ${email.trim()}.`);
    } catch (e: any) { setErr(e?.message || 'Could not send the checklist. Please try again.'); } finally { setBusy(false); }
  };
  return (
    <Sheet open={!!row} onClose={onClose} title={`${country} visa`} testID="visa-ask" full>
      <ScrollView style={{ paddingHorizontal: 16 }} keyboardShouldPersistTaps="handled">
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 12 }}>
          {[row.visa_type, row.processing_time_label, row.region].filter(Boolean).map((t: string) => (
            <View key={t} style={{ backgroundColor: C.bg, borderRadius: 20, paddingHorizontal: 12, paddingVertical: 6 }}><Text style={{ color: C.ink, fontWeight: '600' }}>{t}</Text></View>
          ))}
        </View>
        <VisaFeeLine q={visaSplit(row, fees)} svc={visaServiceFee(fees, row.cc)} country={country} />
        <Text style={[T.h, { marginBottom: 8 }]}>Email me the documents checklist</Text>
        {msg ? <Text style={{ color: C.ok, fontWeight: '700', marginBottom: 12 }} testID="visa-ask-sent">{msg}</Text> : (<>
          <Input label="Full name" value={name} onChangeText={setName} testID="visa-ask-name" autoComplete="name" />
          <Input label="Email" value={email} onChangeText={setEmail} testID="visa-ask-email" keyboardType="email-address" autoCapitalize="none" autoComplete="email" />
          <Input label="Mobile with country code (optional)" value={phone} onChangeText={setPhone} testID="visa-ask-phone" keyboardType="phone-pad" placeholder="+91 98765 43210" />
          <Pressable onPress={() => setOffers((v) => !v)} accessibilityRole="checkbox" accessibilityState={{ checked: offers }} testID="visa-ask-offers" style={{ flexDirection: 'row', alignItems: 'center', gap: 10, marginVertical: 10 }}>
            <Ionicons name={offers ? 'checkbox' : 'square-outline'} size={22} color={offers ? C.primary : C.faint} />
            <Text style={{ flex: 1, color: C.ink }}>Send me deals and offers</Text>
          </Pressable>
          {err ? <Text style={{ color: C.err, marginBottom: 8 }}>{err}</Text> : null}
          <Button title="Email me the checklist" icon="mail-outline" busy={busy} onPress={send} testID="visa-ask-send" />
        </>)}
        <Button kind="ghost" title="Ask our visa desk" icon="chatbubbles-outline" style={{ marginTop: 10, marginBottom: 24 }}
          onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/contact-us?topic=visa&country=${encodeURIComponent(country)}`)} testID="visa-ask-desk" />
      </ScrollView>
    </Sheet>
  );
}

// Per traveller: the embassy fee where it is confirmed, else our charge with the embassy fee on top.
function VisaFeeLine({ q, svc, country }: { q: ReturnType<typeof visaSplit>; svc: number; country: string }) {
  if (q) return (
    <View style={{ backgroundColor: C.bg, borderRadius: 12, padding: 12, marginBottom: 14 }} testID="visa-ask-split">
      <Text style={{ color: C.ink, fontWeight: '800', fontSize: 16 }}>{money(q.total)} <Text style={{ color: C.muted, fontWeight: '500', fontSize: 13 }}>per traveller</Text></Text>
      <Text style={{ color: C.muted, marginTop: 4 }}>{q.free ? 'No visa fee' : `Visa fee ${money(q.fee)}`} + FyndMyTrip charge {money(q.svc)} + GST {money(q.gst)}</Text>
      <Text style={{ color: C.muted, marginTop: 6, fontSize: 12 }}>We check your documents and file the application for you.</Text>
    </View>
  );
  return <Text style={[T.body, { color: C.muted, marginBottom: 14 }]}>{svc ? `FyndMyTrip charge ${money(svc)} + GST, plus the embassy visa fee for ${country}.` : `Fees for ${country} are on request: our service charge plus the embassy fee.`} We check your documents and file the application for you.</Text>;
}
