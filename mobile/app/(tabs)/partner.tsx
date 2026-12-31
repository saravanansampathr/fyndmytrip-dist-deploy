// Partner home for agents, sub-agents, white-label partners, API partners and
// staff: wallet and credit, sales and commission, bookings to pay, quick book.
// Full admin (markups, users, sub-agents, inventory sharing) stays in the
// partner portal on the website. The name bar stays fixed while the page
// scrolls; it picks up the wallet balance once the wallet card has scrolled
// away, and the quick-book services follow as a compact row under it.
import React, { useCallback, useState } from 'react';
import { Animated, Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, useFocusEffect } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../../src/api';
import { flow, useApp } from '../../src/store';
import { fmtDate, money } from '../../src/money';
import { ROLE_LABEL } from '../../src/roles';
import { MODULE_TO_SVC, SERVICES } from '../../src/services';
import { statusText, statusTone } from '../../src/status';
import { WEBSITE_URL } from '../../src/config';
import { Button, Card, Empty, H2, Muted, SectionTitle, Segmented, Skeleton, Tag } from '../../src/components/ui';
import { InlineAuth } from '../../src/components/AuthForm';
import { TabHeader } from '../../src/components/Header';
import { openSearch } from '../../src/nav';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { C, elevate, grad, shade } from '../../src/theme';
import { ServiceIcon } from '../../src/components/ServiceIcon';
import { ServiceStrip, useStickyAfter } from '../../src/components/StickyServices';

// Every service, in the same order as Home, so an agent can book anything
// the account sells for a customer.
const QUICK_SVC = Object.keys(SERVICES);
const RANGES: [string, string][] = [['today', 'Today'], ['week', 'Week'], ['month', 'Month'], ['quarter', 'Quarter']];

export default function Partner() {
  const { user, partner, brand, services } = useApp();
  const [range, setRange] = useState('month');
  const [wallet, setWallet] = useState<any>(null);
  const [sum, setSum] = useState<any>(undefined);
  const [recent, setRecent] = useState<any[] | null>(null);
  const [held, setHeld] = useState(0);
  const [refreshing, setRefreshing] = useState(false);
  const ins = useSafeAreaInsets();
  const [barH, setBarH] = useState(ins.top + 60);
  const [heroEnd, setHeroEnd] = useState(120);
  const [bodyY, setBodyY] = useState(0);
  const [quickEnd, setQuickEnd] = useState(300);
  const walletOn = useStickyAfter(heroEnd, 0);
  const strip = useStickyAfter(bodyY + quickEnd);

  const load = useCallback(async (rg = range) => {
    if (!partner) return;
    await Promise.all([
      api('GET', '/wallet').then((r) => setWallet(r.data)).catch(() => setWallet(null)),
      api('GET', '/reports/summary', { range: rg }).then((r) => setSum(r.data)).catch(() => setSum(null)),
      api('GET', '/my-bookings', { per_page: 5 }).then((r) => setRecent(r.data || [])).catch(() => setRecent([])),
      api('GET', '/my-bookings', { per_page: 1, status: 'held' }).then((r) => setHeld(r.total || 0)).catch(() => setHeld(0)),
    ]);
  }, [partner, range]);
  useFocusEffect(useCallback(() => { load(); }, [load]));

  if (!user) return <View style={{ flex: 1 }}><TabHeader title="Dashboard" /><ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }} keyboardShouldPersistTaps="handled"><InlineAuth who="partner" testID="partner-login" /></ScrollView></View>;
  if (!partner) return <View style={{ flex: 1 }}><TabHeader title="Dashboard" /><Empty icon="briefcase-outline" title="Partner area" text="This is for travel agents and partners. Sign out and sign in with your partner account to see your wallet, sales, commission and bookings." /></View>;
  const t = sum?.totals;

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <View style={[st.bar, { paddingTop: ins.top + 10 }]} onLayout={(e) => setBarH(e.nativeEvent.layout.height)} testID="partner-topbar">
        <View style={st.av}><Text style={{ color: C.navy, fontWeight: '800', fontSize: 18 }}>{(user.name || '?').slice(0, 1).toUpperCase()}</Text></View>
        <View style={{ flex: 1 }}>
          <Text style={{ color: 'rgba(255,255,255,0.7)', fontSize: 12 }} numberOfLines={1}>{ROLE_LABEL[String(user.role)] || 'Partner'} · {brand.name}</Text>
          <Text style={{ color: '#fff', fontSize: 19, fontWeight: '800' }} testID="partner-name" numberOfLines={1}>{user.name}</Text>
        </View>
        {wallet ? (
          <Animated.View style={{ alignItems: 'flex-end', opacity: walletOn.shown }} accessibilityElementsHidden={!walletOn.on} importantForAccessibility={walletOn.on ? 'auto' : 'no-hide-descendants'} testID="partner-bar-wallet">
            <Text style={st.kLbl}>Wallet</Text>
            <Text style={{ color: '#fff', fontSize: 15, fontWeight: '800' }}>{money(wallet.balance)}</Text>
          </Animated.View>
        ) : null}
      </View>
      <ServiceStrip services={QUICK_SVC.filter((k) => !services || services.includes(k))} top={barH} show={strip} onPress={openSearch} testID="partner-sticky-services" idPrefix="sticky-quick" />
    <Animated.ScrollView style={{ backgroundColor: C.bg }} onScroll={(e: any) => { walletOn.onScroll(e); strip.onScroll(e); }} scrollEventThrottle={16} contentContainerStyle={{ paddingBottom: 40 }} refreshControl={<RefreshControl refreshing={refreshing} tintColor="#fff" colors={[C.primary]} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}>
      <View pointerEvents="none" style={st.overscroll} />
      <View style={[st.hero, grad(C.navy, shade(C.navy, -0.45), 180)]} onLayout={(e) => setHeroEnd(e.nativeEvent.layout.y + e.nativeEvent.layout.height - 40)}>
        <View style={st.walletBox}>
          <View style={{ flex: 1 }}><Text style={st.kLbl}>Wallet</Text><Text style={st.kVal} testID="partner-wallet">{wallet ? money(wallet.balance) : '—'}</Text></View>
          <View style={{ width: 1, backgroundColor: 'rgba(255,255,255,0.15)', marginHorizontal: 12 }} />
          <View style={{ flex: 1 }}><Text style={st.kLbl}>Credit available</Text><Text style={st.kVal}>{wallet ? money(wallet.credit_available) : '—'}</Text></View>
        </View>
        <View style={{ flexDirection: 'row', alignItems: 'center', marginTop: 10, gap: 10 }}>
          {wallet ? <Text style={{ color: 'rgba(255,255,255,0.75)', fontSize: 12, flex: 1 }}>Available to book {money(wallet.available_to_spend ?? wallet.balance)}{Number(wallet.credit_limit) ? ` · limit ${money(wallet.credit_limit)}` : ''}{wallet.credit_next_due_at ? ` · due ${fmtDate(wallet.credit_next_due_at)}` : ''}</Text> : <View style={{ flex: 1 }} />}
          <Pressable onPress={() => router.push('/topup')} testID="partner-topup" accessibilityRole="button" style={st.topup}>
            <Ionicons name="add" size={16} color={C.navy} /><Text style={{ color: C.navy, fontWeight: '800', fontSize: 13 }}>Add money</Text>
          </Pressable>
        </View>
      </View>

      <View style={{ paddingHorizontal: 16, marginTop: -28 }} onLayout={(e) => setBodyY(e.nativeEvent.layout.y)}>
        <View style={[st.quickWrap, elevate(2)]} onLayout={(e) => setQuickEnd(e.nativeEvent.layout.y + e.nativeEvent.layout.height)}>
          <Text style={{ fontWeight: '700', color: C.ink, marginBottom: 8, marginLeft: 4 }}>Book for a customer</Text>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap' }}>
            {QUICK_SVC.filter((k) => !services || services.includes(k)).map((k) => (
              <Pressable key={k} style={st.quick} onPress={() => openSearch(k)} testID={`quick-${k}`} accessibilityRole="button" accessibilityLabel={`Book ${SERVICES[k].label} for a customer`}>
                <ServiceIcon svc={k} size={44} />
                <Text style={{ fontSize: 11.5, color: C.ink, marginTop: 6, fontWeight: '600' }} numberOfLines={1}>{SERVICES[k].label}</Text>
              </Pressable>
            ))}
          </View>
        </View>

        {held ? (
          <Pressable onPress={() => router.navigate('/trips')} style={st.alert} testID="partner-held">
            <Ionicons name="time-outline" size={20} color={C.warn} />
            <Text style={{ flex: 1, color: C.warn, fontWeight: '700' }}>{held} booking{held > 1 ? 's' : ''} on hold, waiting for payment</Text>
            <Ionicons name="chevron-forward" size={18} color={C.warn} />
          </Pressable>
        ) : null}

        <SectionTitle title="Performance" />
        <Segmented value={range} options={RANGES} onChange={(v) => { setRange(v); load(v); }} testID="partner-range" />
        {t ? (
          <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginTop: 12 }}>
            {[['Bookings', String(t.bookings_count), 'partner-count', 'receipt-outline'], ['Sales', money(t.total_amount), 'partner-sales', 'trending-up-outline'], ['Commission earned', money(t.commission_amount), 'partner-comm', 'cash-outline'], ['Markup earned', money(t.markup_amount), 'partner-markup', 'pricetag-outline']].map(([l, v, id, ic]) => (
              <View key={l} style={[st.kpi, elevate(1)]}>
                <Ionicons name={ic as any} size={18} color={C.primary} />
                <Text style={st.kpiV} testID={id} numberOfLines={1}>{v}</Text>
                <Muted>{l}</Muted>
              </View>
            ))}
          </View>
        ) : sum === undefined ? <View style={{ flexDirection: 'row', gap: 10, marginTop: 12 }}><Skeleton h={86} w="48%" r={16} /><Skeleton h={86} w="48%" r={16} /></View> : <Muted style={{ marginTop: 10 }}>Sales figures are not available for this login.</Muted>}
        {sum?.range ? <Muted style={{ marginTop: 8 }}>{fmtDate(sum.range.from)} – {fmtDate(sum.range.to)}</Muted> : null}

        <SectionTitle title="Recent bookings" action="See all" onAction={() => router.navigate('/trips')} />
        {recent === null ? <Skeleton h={64} r={14} /> : !recent.length ? <Muted>No bookings yet.</Muted> : (
          <View style={[{ backgroundColor: '#fff', borderRadius: 16, overflow: 'hidden' }, elevate(1)]}>
            {recent.map((r, i) => { const k = MODULE_TO_SVC[r.module] || 'flight'; return (
              <Pressable key={r.id} testID="partner-recent" onPress={() => { flow.trips[r.id] = r; router.push({ pathname: '/trip', params: { id: String(r.id) } }); }} style={({ pressed }) => [st.row, i > 0 && { borderTopWidth: 1, borderTopColor: C.hair }, pressed && { backgroundColor: C.hair }]}>
                <ServiceIcon svc={k} size={38} variant="soft" />
                <View style={{ flex: 1 }}><Text style={{ fontWeight: '700', color: C.ink }} numberOfLines={1}>{r.summary}</Text><Muted numberOfLines={1}>{r.lead_traveller ? `${r.lead_traveller} · ` : ''}{r.booking_code} · {fmtDate(r.booking_date)}</Muted></View>
                <View style={{ alignItems: 'flex-end', gap: 4 }}><Text style={{ fontWeight: '800', color: C.ink }}>{money(r.total_amount, r.currency)}</Text><Tag text={statusText(r.status)} tone={statusTone(r.status)} /></View>
              </Pressable>
            ); })}
          </View>
        )}

        <Card style={{ marginTop: 18 }}>
          <H2>Manage your business</H2>
          <Muted style={{ marginBottom: 12 }}>Markups, sub-agents and staff, reports, your website and the services shared with you are in the partner portal.</Muted>
          <Button kind="dark" title="Open partner portal" icon="open-outline" onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/login`)} />
        </Card>
      </View>
    </Animated.ScrollView>
    </View>
  );
}

const st = StyleSheet.create({
  bar: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: C.navy, paddingHorizontal: 16, paddingBottom: 10, zIndex: 3 },
  overscroll: { position: 'absolute', top: -800, left: 0, right: 0, height: 800, backgroundColor: C.navy },
  hero: { backgroundColor: C.navy, paddingHorizontal: 16, paddingTop: 2, paddingBottom: 44, borderBottomLeftRadius: 28, borderBottomRightRadius: 28 },
  av: { width: 44, height: 44, borderRadius: 22, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' },
  walletBox: { flexDirection: 'row', marginTop: 6, backgroundColor: 'rgba(255,255,255,0.08)', borderRadius: 16, padding: 14 },
  kLbl: { color: 'rgba(255,255,255,0.7)', fontSize: 12 },
  kVal: { color: '#fff', fontSize: 21, fontWeight: '800', marginTop: 2 },
  quickWrap: { backgroundColor: '#fff', borderRadius: 20, padding: 12 },
  quick: { width: '20%', alignItems: 'center', paddingVertical: 8 },
  topup: { flexDirection: 'row', alignItems: 'center', gap: 4, backgroundColor: '#fff', borderRadius: 18, paddingHorizontal: 12, paddingVertical: 7 },
  quickIc: { width: 50, height: 50, borderRadius: 16, alignItems: 'center', justifyContent: 'center' },
  alert: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: C.warnBg, borderRadius: 14, padding: 14, marginTop: 14 },
  kpi: { width: '48%', flexGrow: 1, backgroundColor: '#fff', borderRadius: 16, padding: 14, gap: 4 },
  kpiV: { fontSize: 19, fontWeight: '800', color: C.ink, marginTop: 4 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, padding: 12 },
});
