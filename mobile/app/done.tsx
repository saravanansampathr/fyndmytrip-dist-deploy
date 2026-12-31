// Confirmation: reference, PNR / ticket numbers, documents and what happens next.
import React, { useEffect, useRef, useState } from 'react';
import { Animated, Pressable, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import { router, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../src/api';
import { DOCS, SERVICES, serviceFor } from '../src/services';
import { flow, useApp } from '../src/store';
import { startSearch } from '../src/nav';
import { fmtDate, money } from '../src/money';
import { openDocument } from '../src/docs';
import { statusText } from '../src/status';
import { Button, Card, Empty, H2, Muted, Row } from '../src/components/ui';
import { C, grad } from '../src/theme';
import { PointsDone } from '../src/components/Points';
import { AgentPrice, AGENT_PRICE_ROLES } from '../src/components/AgentPrice';
import { ServiceIcon } from '../src/components/ServiceIcon';

const mask = (e?: string) => { const [a, d] = String(e || '').split('@'); return d ? a.slice(0, 2) + '•••@' + d : ''; };

export default function Done() {
  const { svc: key, id } = useLocalSearchParams<{ svc: string; id: string }>();
  const svc = serviceFor(key);
  const { brand, user, hasSession, toast } = useApp();
  const [b, setB] = useState<any>(flow.booking?.booking && String(flow.booking.booking.id) === String(id) ? flow.booking.booking : null);
  const [dl, setDl] = useState('');
  const ins = useSafeAreaInsets();
  const pop = useRef(new Animated.Value(0.4)).current;
  useEffect(() => { Animated.spring(pop, { toValue: 1, friction: 4, useNativeDriver: false }).start(); }, []);

  useEffect(() => {
    if (svc.base && hasSession) api('GET', `${svc.base}/${id}`).then((r) => setB(r.data)).catch(() => {});
  }, []);

  const home = () => { flow.pick = null; router.dismissTo(user ? '/trips' : '/'); };
  if (!b) return <View style={{ flex: 1, paddingTop: ins.top + 40 }}><Empty title="Booking not found"><Button title="Go home" onPress={() => router.dismissTo('/')} /></Empty></View>;
  const ok = ['ticketed', 'confirmed'].includes(b.status);
  const ref = b.booking_code || b.booking_reference || b.id;
  const doc = async (path: string, name: string) => {
    setDl(path);
    try { await openDocument(path, name); } catch (e: any) { toast('Download failed: ' + e.message); }
    setDl('');
  };
  const docName = DOCS[svc.key];

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <StatusBar style="light" />
      <ScrollView contentContainerStyle={{ paddingBottom: 40 }}>
        <View style={[{ paddingTop: ins.top + 8, paddingBottom: 60, paddingHorizontal: 16, alignItems: 'center', borderBottomLeftRadius: 32, borderBottomRightRadius: 32, overflow: 'hidden' }, ok ? grad('#16a34a', '#065f46', 150) : grad('#d97706', '#92400e', 150)]}>
          <View pointerEvents="none" style={{ position: 'absolute', width: 240, height: 240, borderRadius: 120, right: -80, top: -90, backgroundColor: 'rgba(255,255,255,0.08)' }} />
          <View pointerEvents="none" style={{ position: 'absolute', width: 160, height: 160, borderRadius: 80, left: -60, bottom: -50, backgroundColor: 'rgba(255,255,255,0.07)' }} />
          <Pressable onPress={home} accessibilityRole="button" accessibilityLabel="Close" hitSlop={10} style={{ alignSelf: 'flex-end', width: 36, height: 36, borderRadius: 18, backgroundColor: 'rgba(255,255,255,0.2)', alignItems: 'center', justifyContent: 'center' }} testID="done-close"><Ionicons name="close" size={20} color="#fff" /></Pressable>
          <Animated.View style={{ width: 76, height: 76, borderRadius: 38, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center', transform: [{ scale: pop }] }}>
            <Ionicons name={ok ? 'checkmark' : 'time-outline'} size={44} color={ok ? C.ok : C.warn} />
          </Animated.View>
          <Text accessibilityRole="header" style={{ color: '#fff', fontSize: 24, fontWeight: '800', marginTop: 14 }}>{ok ? 'Booking confirmed' : statusText(String(b.status))}</Text>
          <Text style={{ color: 'rgba(255,255,255,0.9)', textAlign: 'center', marginTop: 4 }}>{b.contact_email ? `We've sent the details to ${mask(b.contact_email)}. ` : ''}Thank you for booking with {brand.name}.</Text>
        </View>
        <View style={{ paddingHorizontal: 16, marginTop: -36 }}>
        <Card>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 8 }}>
            <ServiceIcon svc={svc.key} size={40} />
            <H2 style={{ marginBottom: 0, flex: 1 }}>{flow.booking?.offer ? svc.title(flow.booking.offer) : svc.label}</H2>
          </View>
          <Row label="Booking ID" value={String(ref)} testID="done-ref" />
          <Row label="Status" value={statusText(String(b.status))} testID="done-status" />
          {b.supplier_booking_ref ? <Row label={svc.key === 'flight' ? 'Airline PNR' : 'Confirmation no.'} value={b.supplier_booking_ref} /> : null}
          {(b.ticket_numbers || []).length ? <Row label="Ticket / voucher no." value={b.ticket_numbers.join(', ')} /> : null}
          <Row label="Amount paid" value={money(b.total_amount, b.currency)} testID="done-paid" />
          {b.travel_date_start ? <Row label="Travel date" value={fmtDate(b.travel_date_start)} /> : null}
        </Card>
        <PointsDone booking={b} />
        {/* B2B: change the customer's price (your markup and their discount)
            before downloading their ticket; the ticket shows the discount,
            never the markup (Dec 30, as on the website). */}
        {ok && user && AGENT_PRICE_ROLES.includes(String(user.role)) && b.id ? <AgentPrice bookingId={b.id} toast={toast} /> : null}
        {ok ? (
          <View style={{ gap: 10, marginBottom: 12 }}>
            {docName && svc.base ? <Button title={`Download ${docName.replace('.pdf', '')}`} icon="download-outline" busy={dl === 'doc'} onPress={() => doc(`${svc.base}/${b.id}/${docName}`, `${ref}-${docName}`)} testID="dl-doc" /> : null}
            {docName && svc.base && b.can_hide_fare ? <Button kind="ghost" title={`${docName.replace('.pdf', '').replace(/^./, (c) => c.toUpperCase())} without fare`} icon="eye-off-outline" onPress={() => doc(`${svc.base}/${b.id}/${docName}?fare=0`, `${ref}-${docName.replace('.pdf', '')}-no-fare.pdf`)} testID="dl-doc-no-fare" /> : null}
            <Button kind="ghost" title="Download invoice" icon="receipt-outline" onPress={() => doc(`/bookings/${b.id}/invoice.pdf`, `${ref}-invoice.pdf`)} testID="dl-invoice" />
          </View>
        ) : null}
        {ok ? (
          <Card>
            <Text style={{ fontWeight: '700', color: C.ink, marginBottom: 6 }}>What happens next</Text>
            {[
              svc.key === 'flight' ? 'Web check-in opens 48 hours before departure on the airline website.' : `Keep your ${docName ? docName.replace('.pdf', '') : 'booking ID'} handy when you travel.`,
              'Carry a government photo ID that matches the traveller name.',
              user ? 'You can see, download or cancel this booking any time in My Trips.' : 'Save your Booking ID. Sign in with the same email to see future bookings in My Trips.',
            ].map((t) => <View key={t} style={{ flexDirection: 'row', gap: 8, marginBottom: 6 }}><Ionicons name="checkmark-circle" size={16} color={C.ok} /><Text style={{ flex: 1, color: C.text }}>{t}</Text></View>)}
          </Card>
        ) : null}
        {svc.key === 'bus' && flow.busReturn ? (
          <Button title={`Book your return bus · ${flow.busReturn.origin} → ${flow.busReturn.destination}, ${fmtDate(flow.busReturn.departure_date)}`} icon="swap-horizontal" testID="done-bus-return"
            onPress={() => { const rq = flow.busReturn!; flow.busReturn = null; flow.pick = null; router.dismissTo('/'); startSearch('bus', rq); }} style={{ marginBottom: 8 }} />
        ) : null}
        <Button kind="ghost" title={user ? 'Go to My Trips' : 'Book another trip'} onPress={home} testID="done-home" />
        </View>
      </ScrollView>
    </View>
  );
}
