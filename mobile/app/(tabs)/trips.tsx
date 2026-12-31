// My Trips (customers) / Bookings (partners): upcoming and past bookings as
// trip cards, pull to refresh, partners can search their whole account.
import React, { useCallback, useState } from 'react';
import { FlatList, Pressable, RefreshControl, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { router, useFocusEffect } from 'expo-router';
import { openProfile } from '../../src/nav';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../../src/api';
import { MODULE_TO_SVC, SERVICES } from '../../src/services';
import { flow, useApp } from '../../src/store';
import { fmtDate, money } from '../../src/money';
import { Button, Empty, Segmented, SkeletonCards, Tag } from '../../src/components/ui';
import { TabHeader } from '../../src/components/Header';
import { statusText, statusTone } from '../../src/status';
import { C, SVC_COLOR, elevate } from '../../src/theme';
import { MaterialCommunityIcons } from '@expo/vector-icons';
import { SVC_GLYPH } from '../../src/components/ServiceIcon';
import { openDocument } from '../../src/docs';
import { InlineAuth } from '../../src/components/AuthForm';

export default function Trips() {
  const { user, partner, ready, toast } = useApp();
  const [busyDoc, setBusyDoc] = useState('');
  // Icon actions on each trip card (Dec 26): Manage, invoice, ticket. Long-press says what each one does.
  const doc = async (key: string, path: string, name: string) => {
    setBusyDoc(key);
    try { await openDocument(path, name); } catch (e: any) { toast('Download failed: ' + e.message); }
    setBusyDoc('');
  };
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<any[] | null>(null);
  const [err, setErr] = useState('');
  const [refreshing, setRefreshing] = useState(false);
  const [tab, setTab] = useState<'upcoming' | 'past'>('upcoming');

  const load = useCallback(async () => {
    if (!user) return;
    setErr('');
    try { const r = await api('GET', '/my-bookings', { per_page: 100, search: q.trim() || undefined }); setRows(r.data || []); } catch (e: any) { setErr(e.message); }
  }, [user, q]);
  useFocusEffect(useCallback(() => { load(); }, [load]));

  const title = partner ? 'Bookings' : 'My Trips';
  if (!ready) return null;
  if (!user) return (
    <View style={{ flex: 1 }}>
      <TabHeader title={title} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <InlineAuth note="Sign in to see your bookings, download tickets and invoices, pay for held bookings or cancel." testID="trips-login" />
      </ScrollView>
    </View>
  );

  const today = new Date().toISOString().slice(0, 10);
  const past = (r: any) => ['cancelled', 'refunded', 'failed'].includes(r.status) || (r.travel_date_start && r.travel_date_start < today);
  const list = (rows || []).filter((r) => (tab === 'past' ? past(r) : !past(r)));
  const upcoming = (rows || []).filter((r) => !past(r)).length;

  return (
    <View style={{ flex: 1 }}>
      <TabHeader title={title} sub={rows ? `${upcoming} upcoming` : undefined}>
        <View style={{ marginTop: 12 }}>
          <Segmented value={tab} onChange={(v) => setTab(v as any)} options={[['upcoming', 'Upcoming'], ['past', 'Completed & cancelled']]} testID="trips" />
        </View>
        {partner ? (
          <View style={st.search}>
            <Ionicons name="search" size={18} color={C.faint} />
            <TextInput value={q} onChangeText={setQ} onSubmitEditing={load} returnKeyType="search" placeholder="Booking ID, customer email or phone" placeholderTextColor={C.faint} style={st.searchIn} testID="trips-search" />
          </View>
        ) : null}
      </TabHeader>
      {err && !rows ? <Empty icon="cloud-offline-outline" title="Couldn't load your trips" text={err}><Button title="Try again" onPress={load} /></Empty>
        : !rows ? <SkeletonCards n={3} />
        : (
          <FlatList
            data={list}
            keyExtractor={(r) => String(r.id)}
            contentContainerStyle={{ padding: 16, paddingBottom: 32 }}
            refreshControl={<RefreshControl refreshing={refreshing} tintColor={C.primary} colors={[C.primary]} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}
            ListEmptyComponent={<Empty icon="airplane-outline" title={tab === 'upcoming' ? 'No upcoming trips' : 'Nothing here yet'} text={tab === 'upcoming' ? 'Your next adventure starts with a search.' : undefined}>{tab === 'upcoming' ? <Button title="Book a trip" onPress={() => router.navigate('/')} /> : null}</Empty>}
            renderItem={({ item: r }) => {
              const key = MODULE_TO_SVC[r.module] || 'flight';
              const svc = SERVICES[key];
              const days = r.travel_date_start ? Math.round((new Date(r.travel_date_start + 'T00:00:00').getTime() - new Date(today + 'T00:00:00').getTime()) / 864e5) : null;
              return (
                <Pressable testID="trip-row" accessibilityRole="button" onPress={() => { flow.trips[r.id] = r; router.push({ pathname: '/trip', params: { id: String(r.id) } }); }} style={({ pressed }) => [st.card, elevate(1), pressed && { opacity: 0.9 }]}>
                  <View style={[st.band, { backgroundColor: SVC_COLOR[key] + '12' }]}>
                    <MaterialCommunityIcons name={SVC_GLYPH[key] || 'briefcase'} size={16} color={SVC_COLOR[key]} />
                    <Text style={{ fontSize: 12, fontWeight: '700', color: SVC_COLOR[key], flex: 1 }}>{svc?.label}{days != null && days >= 0 && !past(r) ? ` · ${days === 0 ? 'Today' : days === 1 ? 'Tomorrow' : `in ${days} days`}` : ''}</Text>
                    <Tag text={statusText(r.status)} tone={statusTone(r.status)} />
                  </View>
                  <View style={{ padding: 14 }}>
                    <Text style={{ fontWeight: '800', color: C.ink, fontSize: 16 }} numberOfLines={2}>{r.summary}</Text>
                    {r.lead_traveller ? (
                      <View style={{ flexDirection: 'row', alignItems: 'center', marginTop: 6 }} testID="trip-lead">
                        <Ionicons name="person-outline" size={14} color={C.muted} />
                        {partner && r.lead_passenger_id ? (
                          <Pressable onPress={() => openProfile('traveller', r.lead_passenger_id)} accessibilityRole="link" accessibilityLabel={`Open ${r.lead_traveller}'s profile`} hitSlop={6} testID="trip-lead-profile">
                            <Text style={[st.meta, { color: C.primary, fontWeight: '700' }]} numberOfLines={1}> {r.lead_traveller}</Text>
                          </Pressable>
                        ) : <Text style={st.meta} numberOfLines={1}> {r.lead_traveller}</Text>}
                        {r.travellers_count > 1 ? <Text style={st.meta}> +{r.travellers_count - 1}</Text> : null}
                      </View>
                    ) : null}
                    <View style={{ flexDirection: 'row', alignItems: 'center', marginTop: 8 }}>
                      <Ionicons name="calendar-outline" size={14} color={C.muted} />
                      <Text style={st.meta}> {fmtDate(r.travel_date_start) || fmtDate(r.booking_date)}</Text>
                      <Text style={st.meta}>  ·  {r.booking_code || r.booking_reference}</Text>
                      <Text style={{ marginLeft: 'auto', fontWeight: '800', color: C.ink }}>{money(r.total_amount, r.currency)}</Text>
                    </View>
                    <View style={st.acts} testID="trip-actions">
                      <TripIcon icon="create-outline" label="Manage trip" onPress={() => { flow.trips[r.id] = r; router.push({ pathname: '/trip', params: { id: String(r.id) } }); }} toast={toast} testID="trip-manage" />
                      {r.invoice_url ? <TripIcon icon="receipt-outline" label="GST invoice" busy={busyDoc === `inv${r.id}`} onPress={() => doc(`inv${r.id}`, r.invoice_url, `invoice-${r.booking_code || r.id}.pdf`)} toast={toast} testID="trip-invoice" /> : null}
                      {r.pdf_url ? <TripIcon icon="download-outline" label={r.module === 'holiday' ? 'Download itinerary' : 'Download ticket / voucher'} busy={busyDoc === `pdf${r.id}`} onPress={() => doc(`pdf${r.id}`, r.pdf_url, `${r.booking_code || r.id}.pdf`)} toast={toast} testID="trip-download" /> : null}
                    </View>
                    {r.pay_path ? <View style={st.pay}><Ionicons name="time-outline" size={15} color={C.warn} /><Text style={{ color: C.warn, fontWeight: '700', fontSize: 13, flex: 1 }}>Payment pending</Text><Text style={{ color: C.primary, fontWeight: '800', fontSize: 13 }}>Pay now ›</Text></View> : null}
                  </View>
                </Pressable>
              );
            }}
          />
        )}
    </View>
  );
}

function TripIcon({ icon, label, onPress, busy, toast, testID }: { icon: any; label: string; onPress: () => void; busy?: boolean; toast: (m: string) => void; testID?: string }) {
  return (
    <Pressable onPress={onPress} onLongPress={() => toast(label)} disabled={busy} accessibilityRole="button" accessibilityLabel={label} hitSlop={6} testID={testID}
      style={({ pressed }) => [st.ic, (pressed || busy) && { opacity: 0.6 }]}>
      <Ionicons name={busy ? 'hourglass-outline' : icon} size={18} color={C.ink} />
    </Pressable>
  );
}

const st = StyleSheet.create({
  card: { backgroundColor: '#fff', borderRadius: 18, marginBottom: 12, overflow: 'hidden' },
  band: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 14, paddingVertical: 8 },
  meta: { fontSize: 13, color: C.muted },
  acts: { flexDirection: 'row', justifyContent: 'flex-end', gap: 8, marginTop: 10 },
  ic: { width: 36, height: 36, borderRadius: 10, borderWidth: 1, borderColor: '#e2e8f0', alignItems: 'center', justifyContent: 'center', backgroundColor: '#fff' },
  pay: { flexDirection: 'row', alignItems: 'center', gap: 6, marginTop: 12, padding: 10, borderRadius: 10, backgroundColor: C.warnBg },
  search: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 10, paddingHorizontal: 12, minHeight: 44, borderRadius: 12, backgroundColor: C.bg },
  searchIn: { flex: 1, fontSize: 15, color: C.ink, minHeight: 40 },
});
