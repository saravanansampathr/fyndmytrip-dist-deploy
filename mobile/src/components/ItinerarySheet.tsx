// Holiday package: "Email me the itinerary" (Dec 26 2026). The app's version of the
// website's "Download PDF" on a package page: the same POST /packages/{slug}/enquire
// with itinerary_pdf, so the traveller gets the day-wise plan and the PDF by email,
// and the team sees the lead in CRM → Leads (offers box unticked, DPDP Act).
import React, { useEffect, useState } from 'react';
import { Pressable, ScrollView, Text } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Sheet } from './Sheet';
import { Button, Input } from './ui';
import { api } from '../api';
import { useApp } from '../store';
import { C, T } from '../theme';

export function ItinerarySheet({ pkg, open, onClose }: { pkg: { slug: string; name?: string } | null; open: boolean; onClose: () => void }) {
  const { user } = useApp() as any;
  const [name, setName] = useState(''), [email, setEmail] = useState(''), [phone, setPhone] = useState('');
  const [offers, setOffers] = useState(false), [busy, setBusy] = useState(false), [msg, setMsg] = useState(''), [err, setErr] = useState('');
  useEffect(() => {
    if (open) { setName(user?.name || ''); setEmail(user?.email || ''); setPhone(user?.phone || ''); setOffers(false); setMsg(''); setErr(''); }
  }, [open]);
  if (!pkg) return null;
  const send = async () => {
    if (!name.trim() || !/^\S+@\S+\.\S+$/.test(email.trim())) { setErr('Please enter your name and a valid email.'); return; }
    const digits = phone.replace(/\D/g, '');
    setBusy(true); setErr('');
    try {
      const r: any = await api('POST', `/packages/${encodeURIComponent(pkg.slug)}/enquire`, {
        name: name.trim(), email: email.trim(), phone: digits.length > 3 ? phone.trim() : undefined,
        itinerary_pdf: true, marketing_consent: offers,
      });
      setMsg(r?.message || `Itinerary sent to ${email.trim()}.`);
    } catch (e: any) { setErr(e?.message || 'Could not send the itinerary. Please try again.'); } finally { setBusy(false); }
  };
  return (
    <Sheet open={open} onClose={onClose} title="Itinerary by email" testID="itinerary-sheet" full>
      <ScrollView style={{ paddingHorizontal: 16 }} keyboardShouldPersistTaps="handled">
        <Text style={[T.body, { color: C.muted, marginBottom: 12 }]}>
          We'll email the day-wise plan{pkg.name ? ` for ${pkg.name}` : ''}, with the PDF attached.
        </Text>
        {msg ? <Text style={{ color: C.ok, fontWeight: '700', marginBottom: 24 }} testID="itinerary-sent">{msg}</Text> : (<>
          <Input label="Full name" value={name} onChangeText={setName} testID="itinerary-name" autoComplete="name" />
          <Input label="Email" value={email} onChangeText={setEmail} testID="itinerary-email" keyboardType="email-address" autoCapitalize="none" autoComplete="email" />
          <Input label="Mobile with country code (optional)" value={phone} onChangeText={setPhone} testID="itinerary-phone" keyboardType="phone-pad" placeholder="+91 98765 43210" />
          <Pressable onPress={() => setOffers((v) => !v)} accessibilityRole="checkbox" accessibilityState={{ checked: offers }} testID="itinerary-offers" style={{ flexDirection: 'row', alignItems: 'center', gap: 10, marginVertical: 10 }}>
            <Ionicons name={offers ? 'checkbox' : 'square-outline'} size={22} color={offers ? C.primary : C.faint} />
            <Text style={{ flex: 1, color: C.ink }}>Send me deals and offers</Text>
          </Pressable>
          {err ? <Text style={{ color: C.err, marginBottom: 8 }}>{err}</Text> : null}
          <Button title="Email me the itinerary" icon="mail-outline" busy={busy} onPress={send} testID="itinerary-send" style={{ marginBottom: 24 }} />
        </>)}
      </ScrollView>
    </Sheet>
  );
}
