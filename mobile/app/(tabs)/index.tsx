// Home: brand header with greeting and notifications, a grid of service
// tiles, recent searches, offers, holiday packages and popular routes.
import React, { useCallback, useEffect, useState } from 'react';
import { Image, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../../src/api';
import { ORDER, POPULAR, SERVICES, defaults } from '../../src/services';
import { flow, useApp } from '../../src/store';
import { openSearch, startSearch } from '../../src/nav';
import { money } from '../../src/money';
import { Recent, describe, loadRecent } from '../../src/recent';
import { loadInbox, offerTitle, seenIds } from '../../src/inbox';
import { IconButton } from '../../src/components/Header';
import { SectionTitle, Skeleton, Trust } from '../../src/components/ui';
import { C, SVC_COLOR, elevate } from '../../src/theme';
import { WHITE_LABEL } from '../../src/config';

const OFFER_BG = ['#1d4ed8', '#7c3aed', '#0f766e', '#be123c', '#b45309', '#0369a1'];

export default function Home() {
  const { brand, currency, services, user, partner } = useApp();
  const ins = useSafeAreaInsets();
  const order = services ? ORDER.filter((k) => services.includes(k)) : ORDER;
  const { s: sParam } = useLocalSearchParams<{ s?: string }>();
  const [pkgs, setPkgs] = useState<any[] | null>(null);
  const [offers, setOffers] = useState<any[] | null>(null);
  const [recent, setRecent] = useState<Recent[]>([]);
  const [unread, setUnread] = useState(0);

  // "Book for a customer" on the partner dashboard opens that service's search.
  useEffect(() => { if (sParam && SERVICES[sParam]) { router.setParams({ s: undefined } as any); openSearch(sParam); } }, [sParam]);
  useEffect(() => {
    api('GET', '/packages', { per_page: 6 }).then((r) => setPkgs(r.data || [])).catch(() => setPkgs([]));
    api('GET', '/coupons/active').then((r) => setOffers((r.data || []).slice(0, 6))).catch(() => setOffers([]));
  }, []);
  useFocusEffect(useCallback(() => {
    loadRecent().then((l) => setRecent(l.filter((r) => order.includes(r.svc))));
    Promise.all([loadInbox(user), seenIds()]).then(([n, seen]) => setUnread(n.filter((x) => !seen.includes(x.id)).length)).catch(() => {});
  }, [user?.id, services]));

  const first = String(user?.name || '').split(' ')[0];
  const hour = new Date().getHours();
  const greet = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening';
  const popular = (POPULAR.flight || []).map((p) => ({ label: p.join(' → '), q: { ...defaults(SERVICES.flight), origin: p[0], destination: p[1] } }));

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <StatusBar style="light" />
      <ScrollView contentContainerStyle={{ paddingBottom: 28 }} showsVerticalScrollIndicator={false}>
        <View style={[st.hero, { paddingTop: ins.top + 10 }]}>
          <View style={{ flexDirection: 'row', alignItems: 'center' }}>
            <View style={{ flex: 1 }}>
              {brand.logo_url ? <View style={st.logoPill}><Image source={{ uri: brand.logo_url }} style={{ width: 120, height: 28 }} resizeMode="contain" accessibilityLabel={brand.name} testID="brand-logo" /></View>
                : WHITE_LABEL ? <Text style={st.brandName} testID="brand-name">{brand.name}</Text>
                : <View style={st.logoPill}><Image source={require('../../assets/logo.png')} style={{ width: 120, height: 28 }} resizeMode="contain" accessibilityLabel={brand.name} /></View>}
            </View>
            <Pressable onPress={() => router.navigate('/account')} style={st.cur} accessibilityRole="button" accessibilityLabel={`Prices in ${currency}. Change currency`} testID="home-currency"><Text style={{ color: '#fff', fontWeight: '700', fontSize: 13 }}>{currency}</Text></Pressable>
            <IconButton icon="notifications-outline" light label="Notifications" badge={unread} onPress={() => router.push('/notifications')} testID="home-bell" />
          </View>
          <Text style={st.greet} testID="home-greeting">{first ? `${greet}, ${first}` : greet}</Text>
          <Text style={st.headline}>{partner ? 'Book for your customers' : 'Where would you like to go?'}</Text>
        </View>

        <View style={[st.grid, elevate(2)]} accessibilityRole="menu">
          {order.map((k) => (
            <Pressable key={k} testID={`svc-${k}`} accessibilityRole="button" accessibilityLabel={`Book ${SERVICES[k].label}`} onPress={() => openSearch(k)} style={({ pressed }) => [st.tile, pressed && { opacity: 0.7 }]}>
              <View style={[st.tileIc, { backgroundColor: SVC_COLOR[k] + '18' }]}><Ionicons name={SERVICES[k].icon as any} size={22} color={SVC_COLOR[k]} /></View>
              <Text style={st.tileT} numberOfLines={1}>{SERVICES[k].label}</Text>
            </Pressable>
          ))}
        </View>

        <View style={{ paddingHorizontal: 16 }}>
          {recent.length ? (<>
            <SectionTitle title="Recent searches" />
            <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginHorizontal: -16 }} contentContainerStyle={{ paddingHorizontal: 16, gap: 10 }}>
              {recent.map((r, i) => { const d = describe(r); return (
                <Pressable key={i} testID="recent-card" accessibilityRole="button" accessibilityLabel={`Search again: ${d.title}, ${d.sub}`} onPress={() => startSearch(r.svc, r.q)} style={[st.recent, elevate(1)]}>
                  <View style={[st.recentIc, { backgroundColor: SVC_COLOR[r.svc] + '18' }]}><Ionicons name={SERVICES[r.svc].icon as any} size={16} color={SVC_COLOR[r.svc]} /></View>
                  <View style={{ flex: 1 }}><Text style={{ fontWeight: '700', color: C.ink }} numberOfLines={1}>{d.title}</Text><Text style={{ fontSize: 12, color: C.muted }} numberOfLines={1}>{d.sub}</Text></View>
                </Pressable>
              ); })}
            </ScrollView>
          </>) : null}

          <SectionTitle title="Offers for you" action={!partner ? 'View all' : undefined} onAction={() => router.navigate('/offers')} testID="home-offers-all" />
          {offers === null ? <Skeleton h={120} r={18} /> : (
            <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginHorizontal: -16 }} contentContainerStyle={{ paddingHorizontal: 16, gap: 12 }}>
              {(offers.length ? offers : [{ code: '', static: 'Book early', text: 'The best fares go first. Book 3+ weeks ahead.' }, { code: '', static: 'Pay your way', text: 'Cards, UPI, net banking or your wallet.' }]).map((o, i) => (
                <View key={o.code || o.static} style={[st.offer, { backgroundColor: OFFER_BG[i % OFFER_BG.length] }]} testID="home-offer">
                  <Ionicons name="pricetag" size={60} color="rgba(255,255,255,0.12)" style={{ position: 'absolute', right: -6, bottom: -8 }} />
                  <Text style={st.offerBig}>{o.static || offerTitle(o)}</Text>
                  <Text style={st.offerText} numberOfLines={2}>{o.text || (Number(o.min_booking_amount) ? `On bookings over ${money(o.min_booking_amount)}` : 'On your next booking')}</Text>
                  {o.code ? <View style={st.code}><Text style={st.codeT}>{o.code}</Text></View> : null}
                </View>
              ))}
            </ScrollView>
          )}

          {!services || services.includes('holiday') ? (<>
            <SectionTitle title="Holiday packages" action="See all" onAction={() => startSearch('holiday', defaults(SERVICES.holiday))} />
            {pkgs === null ? <View style={{ flexDirection: 'row', gap: 12 }}><Skeleton h={190} w={210} r={18} /><Skeleton h={190} w={210} r={18} /></View> : !pkgs.length ? <Text style={{ color: C.muted }}>Packages are unavailable right now.</Text> : (
              <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginHorizontal: -16 }} contentContainerStyle={{ paddingHorizontal: 16, gap: 12, paddingBottom: 6 }}>
                {pkgs.map((p) => (
                  <Pressable key={p.slug} style={[st.pkg, elevate(1)]} testID="home-package" onPress={() => {
                    flow.offers.holiday = pkgs; flow.query.holiday = { ...defaults(SERVICES.holiday) };
                    router.push({ pathname: '/details', params: { svc: 'holiday', id: p.slug } });
                  }}>
                    {p.cover_image_url ? <Image source={{ uri: p.cover_image_url }} style={st.pkgImg} /> : <View style={[st.pkgImg, { backgroundColor: SVC_COLOR.holiday + '22', alignItems: 'center', justifyContent: 'center' }]}><Ionicons name="umbrella" size={34} color={SVC_COLOR.holiday} /></View>}
                    <View style={st.pkgBadge}><Text style={{ color: '#fff', fontSize: 11, fontWeight: '700' }}>{p.duration_nights}N / {p.duration_days}D</Text></View>
                    <View style={{ padding: 12 }}>
                      <Text style={{ fontWeight: '700', color: C.ink, fontSize: 15 }} numberOfLines={1}>{p.name}</Text>
                      <Text style={{ fontSize: 12, color: C.muted }} numberOfLines={1}>{p.destination_city || p.route_summary || ''}</Text>
                      <Text style={{ fontSize: 12, color: C.muted, marginTop: 6 }}>Starting from</Text>
                      <Text style={{ fontWeight: '800', color: C.ink, fontSize: 17 }}>{money(p.sell_price, p.currency)}</Text>
                    </View>
                  </Pressable>
                ))}
              </ScrollView>
            )}
          </>) : null}

          {order.includes('flight') ? (<>
            <SectionTitle title="Popular flight routes" />
            <View style={[st.list, elevate(1)]}>
              {popular.map((p, i) => (
                <Pressable key={p.label} onPress={() => startSearch('flight', p.q)} style={({ pressed }) => [st.route, i > 0 && { borderTopWidth: 1, borderTopColor: C.hair }, pressed && { backgroundColor: C.hair }]} testID="home-route">
                  <Ionicons name="airplane-outline" size={18} color={SVC_COLOR.flight} />
                  <Text style={{ flex: 1, fontWeight: '600', color: C.ink }}>{p.label}</Text>
                  <Ionicons name="chevron-forward" size={18} color={C.faint} />
                </Pressable>
              ))}
            </View>
          </>) : null}
          <View style={{ marginTop: 18 }}><Trust /></View>
        </View>
      </ScrollView>
    </View>
  );
}

const st = StyleSheet.create({
  hero: { backgroundColor: C.primary, paddingHorizontal: 16, paddingBottom: 64, borderBottomLeftRadius: 28, borderBottomRightRadius: 28 },
  logoPill: { alignSelf: 'flex-start', backgroundColor: '#fff', borderRadius: 12, paddingHorizontal: 10, paddingVertical: 6 },
  brandName: { fontSize: 22, fontWeight: '800', color: '#fff' },
  cur: { borderRadius: 16, paddingHorizontal: 12, paddingVertical: 7, backgroundColor: 'rgba(255,255,255,0.18)' },
  greet: { color: 'rgba(255,255,255,0.88)', fontSize: 14, marginTop: 18 },
  headline: { color: '#fff', fontSize: 24, fontWeight: '800', marginTop: 2, letterSpacing: -0.3 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', backgroundColor: '#fff', marginHorizontal: 16, marginTop: -44, borderRadius: 22, paddingVertical: 10, paddingHorizontal: 4 },
  tile: { width: '20%', alignItems: 'center', paddingVertical: 9 },
  tileIc: { width: 48, height: 48, borderRadius: 16, alignItems: 'center', justifyContent: 'center' },
  tileT: { fontSize: 11.5, fontWeight: '600', color: C.ink, marginTop: 6 },
  recent: { width: 220, flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: '#fff', borderRadius: 16, padding: 12 },
  recentIc: { width: 34, height: 34, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  offer: { width: 260, height: 132, borderRadius: 20, padding: 16, overflow: 'hidden' },
  offerBig: { color: '#fff', fontSize: 22, fontWeight: '800' },
  offerText: { color: 'rgba(255,255,255,0.9)', fontSize: 13, marginTop: 4 },
  code: { position: 'absolute', left: 16, bottom: 14, borderWidth: 1.5, borderStyle: 'dashed', borderColor: 'rgba(255,255,255,0.7)', borderRadius: 8, paddingHorizontal: 10, paddingVertical: 4 },
  codeT: { color: '#fff', fontWeight: '800', letterSpacing: 1 },
  pkg: { width: 210, backgroundColor: '#fff', borderRadius: 18, overflow: 'hidden' },
  pkgImg: { width: '100%', height: 116 },
  pkgBadge: { position: 'absolute', top: 10, left: 10, backgroundColor: 'rgba(15,23,42,0.7)', borderRadius: 8, paddingHorizontal: 8, paddingVertical: 3 },
  list: { backgroundColor: '#fff', borderRadius: 18, overflow: 'hidden' },
  route: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 14, paddingVertical: 14 },
});
