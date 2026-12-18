// Home: a brand top bar (logo, currency, notifications) that stays put while
// the page scrolls, a greeting, a search bar and grid of service tiles, recent
// searches, an offers carousel with dots, photo holiday cards and popular
// routes as cards. Once the service grid scrolls out of view, a compact row of
// the same services slides in under the top bar, as in the big OTA apps, so
// every service stays one tap away.
import React, { useCallback, useEffect, useState } from 'react';
import { Animated, Image, ImageBackground, Pressable, ScrollView, StyleSheet, Text, View, useWindowDimensions } from 'react-native';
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
import { SectionTitle, Skeleton, Trust, airportCity } from '../../src/components/ui';
import { fmtDate } from '../../src/money';
import { C, SVC_COLOR, elevate, grad, shade, shadeBottom } from '../../src/theme';
import { BrandLogo } from '../../src/components/BrandLogo';
import { ServiceIcon } from '../../src/components/ServiceIcon';
import { ServiceStrip, useStickyAfter } from '../../src/components/StickyServices';

const OFFER_BG = [['#2563eb', '#1e3a8a'], ['#9333ea', '#4c1d95'], ['#0d9488', '#134e4a'], ['#e11d48', '#881337'], ['#f59e0b', '#9a3412'], ['#0284c7', '#0c4a6e']];

export default function Home() {
  const { brand, currency, services, user, partner } = useApp();
  const ins = useSafeAreaInsets();
  const order = services ? ORDER.filter((k) => services.includes(k)) : ORDER;
  const { s: sParam } = useLocalSearchParams<{ s?: string }>();
  const [pkgs, setPkgs] = useState<any[] | null>(null);
  const [offers, setOffers] = useState<any[] | null>(null);
  const [recent, setRecent] = useState<Recent[]>([]);
  const [unread, setUnread] = useState(0);
  const [slide, setSlide] = useState(0);
  const { width } = useWindowDimensions();
  const offerW = Math.min(width - 56, 360);
  // Where the service card ends, for the sticky row, and the top bar's height.
  const [gridEnd, setGridEnd] = useState(300);
  const [barH, setBarH] = useState(ins.top + 56);
  const sticky = useStickyAfter(gridEnd);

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

  const lastFlight = recent.find((r) => r.svc === 'flight');
  const fq: Record<string, any> = { ...defaults(SERVICES.flight), ...(lastFlight?.q || {}) };
  if (!fq.departure_date || fq.departure_date < new Date().toISOString().slice(0, 10)) fq.departure_date = defaults(SERVICES.flight).departure_date;
  const first = String(user?.name || '').split(' ')[0];
  const hour = new Date().getHours();
  const greet = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening';
  const popular = (POPULAR.flight || []).map((p) => ({ label: p.join(' → '), from: p[0], to: p[1], q: { ...defaults(SERVICES.flight), origin: p[0], destination: p[1] } }));
  const offerList = offers && offers.length ? offers : [{ code: '', static: 'Book early', text: 'The best fares go first. Book 3+ weeks ahead.' }, { code: '', static: 'Pay your way', text: 'Cards, UPI, net banking or your wallet.' }];

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <StatusBar style="light" />
      <View style={[st.bar, { paddingTop: ins.top + 8 }]} onLayout={(e) => setBarH(e.nativeEvent.layout.height)} testID="home-topbar">
        <View style={{ flex: 1 }}>
          <BrandLogo surface="brand" height={28} />
        </View>
        <Pressable onPress={() => router.navigate('/account')} style={st.cur} accessibilityRole="button" accessibilityLabel={`Prices in ${currency}. Change currency`} testID="home-currency"><Text style={{ color: '#fff', fontWeight: '700', fontSize: 13 }}>{currency}</Text></Pressable>
        <IconButton icon="notifications-outline" light label="Notifications" badge={unread} onPress={() => router.push('/notifications')} testID="home-bell" />
      </View>
      <ServiceStrip services={order} top={barH} show={sticky} onPress={openSearch} testID="home-sticky-services" />
      <Animated.ScrollView contentContainerStyle={{ paddingBottom: 28 }} showsVerticalScrollIndicator={false} onScroll={sticky.onScroll} scrollEventThrottle={16} testID="home-scroll">
        {/* Brand colour above the hero, so an overscroll pull shows no gap under the bar. */}
        <View pointerEvents="none" style={st.overscroll} />
        {/* Approved design D09: holiday photo behind the greeting, search card floating over its edge. */}
        <ImageBackground source={require('../../assets/home-hero.jpg')} style={st.hero} imageStyle={{ borderBottomLeftRadius: 32, borderBottomRightRadius: 32 }} resizeMode="cover" testID="home-hero">
          <View pointerEvents="none" style={[StyleSheet.absoluteFill, st.heroShade]} />
          <Text style={st.greet} testID="home-greeting">{first ? `${greet}, ${first}` : greet}</Text>
          <Text style={st.headline}>{partner ? 'Book for your customers' : 'Explore The World'}</Text>
          <Text style={st.heroSub}>{partner ? 'Your agent fares on every service' : `Book ${order.slice(0, 4).map((k) => SERVICES[k].label).join(', ')} & more`}</Text>
          <Text style={st.credit} accessibilityElementsHidden importantForAccessibility="no">Maldives · Dr. Ondřej Havelka, CC BY-SA 4.0</Text>
        </ImageBackground>

        <View style={[st.card, elevate(3)]} onLayout={(e) => setGridEnd(e.nativeEvent.layout.y + e.nativeEvent.layout.height)}>
        {order[0] === 'flight' ? (<>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8, padding: 4 }} testID="home-pills">
            {order.slice(0, 5).map((k, i) => (
              <Pressable key={k} onPress={() => openSearch(k)} style={[st.pill, i === 0 && st.pillOn]} accessibilityRole="button" accessibilityLabel={`Book ${SERVICES[k].label}`} testID={`svc-${k}`}>
                <ServiceIcon svc={k} size={20} variant="plain" color={i === 0 ? '#fff' : C.primary} />
                <Text style={[st.pillT, i === 0 && { color: '#fff' }]}>{SERVICES[k].label}</Text>
              </Pressable>
            ))}
          </ScrollView>
          <Pressable onPress={() => openSearch('flight')} style={st.fields} accessibilityRole="button" accessibilityLabel={`Flights from ${fq.origin} to ${fq.destination} on ${fmtDate(fq.departure_date)}. Change search`} testID="home-search">
            <View style={st.field}><Ionicons name="airplane-outline" size={20} color={C.muted} /><View style={{ flex: 1 }}><Text style={st.fieldL}>From</Text><Text style={st.fieldV} numberOfLines={1}>{airportCity(fq.origin)?.[1] || fq.origin} ({fq.origin})</Text></View></View>
            <View style={st.swap}><Ionicons name="swap-vertical" size={18} color={C.primary} /></View>
            <View style={[st.field, st.fieldTop]}><Ionicons name="location-outline" size={20} color={C.muted} /><View style={{ flex: 1 }}><Text style={st.fieldL}>To</Text><Text style={st.fieldV} numberOfLines={1}>{airportCity(fq.destination)?.[1] || fq.destination} ({fq.destination})</Text></View></View>
            <View style={{ flexDirection: 'row' }}>
              <View style={[st.field, st.fieldTop, { flex: 1 }]}><Ionicons name="calendar-outline" size={20} color={C.muted} /><View style={{ flex: 1 }}><Text style={st.fieldL}>Depart</Text><Text style={st.fieldV} numberOfLines={1}>{fmtDate(fq.departure_date)}</Text></View></View>
              <View style={[st.field, st.fieldTop, st.fieldLeft, { flex: 1 }]}><Ionicons name="person-outline" size={20} color={C.muted} /><View style={{ flex: 1 }}><Text style={st.fieldL}>Travellers</Text><Text style={st.fieldV} numberOfLines={1}>{fq.adults || 1} Adult{(+fq.adults || 1) > 1 ? 's' : ''}</Text></View></View>
            </View>
          </Pressable>
          <Pressable onPress={() => startSearch('flight', fq)} style={({ pressed }) => [st.cta, pressed && { opacity: 0.85 }]} accessibilityRole="button" testID="home-search-go">
            <Ionicons name="search" size={20} color="#fff" /><Text style={st.ctaT}>Search Flights</Text>
          </Pressable>
        </>) : order.length ? (
          <Pressable testID="home-search" accessibilityRole="search" accessibilityLabel={`Search ${SERVICES[order[0]].label.toLowerCase()}`} onPress={() => openSearch(order[0])} style={({ pressed }) => [st.search, pressed && { backgroundColor: C.hair }]}>
            <View style={[st.searchIc, grad(C.primary, C.primaryDark)]}><Ionicons name="search" size={18} color="#fff" /></View>
            <View style={{ flex: 1 }}>
              <Text style={{ fontWeight: '800', color: C.ink, fontSize: 16 }}>{order[0] === 'flight' ? 'Where are you flying?' : `Search ${SERVICES[order[0]].label.toLowerCase()}`}</Text>
              <Text style={{ color: C.muted, fontSize: 12.5, marginTop: 1 }} numberOfLines={1}>{order[0] === 'flight' ? 'Cities, airports, dates and travellers' : 'Pick where, when and who is going'}</Text>
            </View>
            <Ionicons name="chevron-forward" size={18} color={C.faint} />
          </Pressable>
        ) : null}
        <View style={st.grid} accessibilityRole="menu">
          {(order[0] === 'flight' ? order.slice(5) : order).map((k) => (
            <Pressable key={k} testID={`svc-${k}`} accessibilityRole="button" accessibilityLabel={`Book ${SERVICES[k].label}`} onPress={() => openSearch(k)} style={({ pressed }) => [st.tile, pressed && { opacity: 0.7 }]}>
              <ServiceIcon svc={k} size={50} />
              <Text style={st.tileT} numberOfLines={1}>{SERVICES[k].label}</Text>
            </Pressable>
          ))}
        </View>
        </View>

        <View style={{ paddingHorizontal: 16 }}>
          {recent.length ? (<>
            <SectionTitle title="Recent searches" />
            <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginHorizontal: -16 }} contentContainerStyle={{ paddingHorizontal: 16, gap: 10 }}>
              {recent.map((r, i) => { const d = describe(r); return (
                <Pressable key={i} testID="recent-card" accessibilityRole="button" accessibilityLabel={`Search again: ${d.title}, ${d.sub}`} onPress={() => startSearch(r.svc, r.q)} style={[st.recent, elevate(1)]}>
                  <ServiceIcon svc={r.svc} size={36} variant="soft" />
                  <View style={{ flex: 1 }}><Text style={{ fontWeight: '700', color: C.ink }} numberOfLines={1}>{d.title}</Text><Text style={{ fontSize: 12, color: C.muted }} numberOfLines={1}>{d.sub}</Text></View>
                </Pressable>
              ); })}
            </ScrollView>
          </>) : null}

          <SectionTitle title="Offers for you" action={!partner ? 'View all' : undefined} onAction={() => router.navigate('/offers')} testID="home-offers-all" />
          {offers === null ? <Skeleton h={140} r={20} /> : (<>
            <ScrollView horizontal showsHorizontalScrollIndicator={false} snapToInterval={offerW + 12} decelerationRate="fast" style={{ marginHorizontal: -16 }} contentContainerStyle={{ paddingHorizontal: 16, gap: 12 }}
              onScroll={(e) => setSlide(Math.round(e.nativeEvent.contentOffset.x / (offerW + 12)))} scrollEventThrottle={32} testID="home-offers">
              {offerList.map((o, i) => (
                <View key={o.code || o.static} style={[st.offer, { width: offerW }, grad(OFFER_BG[i % OFFER_BG.length][0], OFFER_BG[i % OFFER_BG.length][1])]} testID="home-offer">
                  <View pointerEvents="none" style={[st.blob, { width: 150, height: 150, right: -40, top: -50 }]} />
                  <Ionicons name="pricetag" size={74} color="rgba(255,255,255,0.13)" style={{ position: 'absolute', right: 10, bottom: -6, transform: [{ rotate: '-12deg' }] }} />
                  <Text style={st.offerKick}>{o.code ? 'Limited offer' : 'Travel tip'}</Text>
                  <Text style={st.offerBig}>{o.static || offerTitle(o)}</Text>
                  <Text style={st.offerText} numberOfLines={2}>{o.text || (Number(o.min_booking_amount) ? `On bookings over ${money(o.min_booking_amount)}` : 'On your next booking')}</Text>
                  {o.code ? <View style={st.code}><Ionicons name="ticket-outline" size={14} color="#fff" /><Text style={st.codeT}>{o.code}</Text></View> : null}
                </View>
              ))}
            </ScrollView>
            {offerList.length > 1 ? (
              <View style={st.dots} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
                {offerList.map((_, i) => <View key={i} style={[st.dot, i === Math.min(slide, offerList.length - 1) && st.dotOn]} />)}
              </View>
            ) : null}
          </>)}

          {!services || services.includes('holiday') ? (<>
            <SectionTitle title="Holiday packages" action="See all" onAction={() => startSearch('holiday', defaults(SERVICES.holiday))} />
            {pkgs === null ? <View style={{ flexDirection: 'row', gap: 12 }}><Skeleton h={230} w={200} r={20} /><Skeleton h={230} w={200} r={20} /></View> : !pkgs.length ? <Text style={{ color: C.muted }}>Packages are unavailable right now.</Text> : (
              <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginHorizontal: -16 }} contentContainerStyle={{ paddingHorizontal: 16, gap: 12, paddingBottom: 6 }}>
                {pkgs.map((p) => (
                  <Pressable key={p.slug} style={({ pressed }) => [st.pkg, elevate(2), pressed && { transform: [{ scale: 0.98 }] }]} testID="home-package" accessibilityRole="button" accessibilityLabel={`${p.name}, from ${money(p.sell_price, p.currency)}`} onPress={() => {
                    flow.offers.holiday = pkgs; flow.query.holiday = { ...defaults(SERVICES.holiday) };
                    router.push({ pathname: '/details', params: { svc: 'holiday', id: p.slug } });
                  }}>
                    {p.cover_image_url ? <Image source={{ uri: p.cover_image_url }} style={StyleSheet.absoluteFill} resizeMode="cover" /> : <View style={[StyleSheet.absoluteFill, grad(shade(SVC_COLOR.holiday, 0.3), shade(SVC_COLOR.holiday, -0.4)), { alignItems: 'center', justifyContent: 'center' }]}><ServiceIcon svc="holiday" variant="plain" size={46} color="rgba(255,255,255,0.55)" /></View>}
                    <View style={[StyleSheet.absoluteFill, shadeBottom]} />
                    <View style={st.pkgBadge}><Ionicons name="moon" size={10} color="#fff" /><Text style={{ color: '#fff', fontSize: 11, fontWeight: '700' }}>{p.duration_nights}N / {p.duration_days}D</Text></View>
                    <View style={st.pkgBody}>
                      <Text style={st.pkgName} numberOfLines={2}>{p.name}</Text>
                      <Text style={st.pkgWhere} numberOfLines={1}><Ionicons name="location" size={11} color="rgba(255,255,255,0.85)" /> {p.destination_city || p.route_summary || ''}</Text>
                      <View style={st.pkgPrice}><Text style={{ fontSize: 11, color: C.muted }}>from </Text><Text style={{ fontWeight: '800', color: C.ink, fontSize: 15 }}>{money(p.sell_price, p.currency)}</Text></View>
                    </View>
                  </Pressable>
                ))}
              </ScrollView>
            )}
          </>) : null}

          {order.includes('flight') ? (<>
            <SectionTitle title="Popular flight routes" />
            <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginHorizontal: -16 }} contentContainerStyle={{ paddingHorizontal: 16, gap: 10, paddingBottom: 4 }}>
              {popular.map((p) => (
                <Pressable key={p.label} onPress={() => startSearch('flight', p.q)} style={({ pressed }) => [st.route, elevate(1), pressed && { backgroundColor: C.hair }]} testID="home-route" accessibilityRole="button" accessibilityLabel={`Flights ${airportCity(p.from)?.[1] || p.from} to ${airportCity(p.to)?.[1] || p.to}`}>
                  <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                    <Text style={st.routeCode}>{p.from}</Text>
                    <View style={st.routeLine}><Ionicons name="airplane" size={14} color={SVC_COLOR.flight} /></View>
                    <Text style={st.routeCode}>{p.to}</Text>
                  </View>
                  <Text style={{ fontSize: 12, color: C.muted, marginTop: 2 }} numberOfLines={1}>{airportCity(p.from)?.[1] || p.from} to {airportCity(p.to)?.[1] || p.to}</Text>
                  <Text style={{ fontSize: 12.5, color: C.primary, fontWeight: '700', marginTop: 8 }}>See fares →</Text>
                </Pressable>
              ))}
            </ScrollView>
          </>) : null}
          <View style={{ marginTop: 18 }}><Trust /></View>
        </View>
      </Animated.ScrollView>
    </View>
  );
}

const st = StyleSheet.create({
  bar: { flexDirection: 'row', alignItems: 'center', backgroundColor: C.primary, paddingHorizontal: 16, paddingBottom: 8, zIndex: 3 },
  overscroll: { position: 'absolute', top: -800, left: 0, right: 0, height: 800, backgroundColor: C.primary },
  hero: { backgroundColor: C.navy, paddingHorizontal: 20, paddingTop: 22, paddingBottom: 104, borderBottomLeftRadius: 32, borderBottomRightRadius: 32, overflow: 'hidden' },
  heroShade: { backgroundColor: 'rgba(8,14,40,0.42)', borderBottomLeftRadius: 32, borderBottomRightRadius: 32 },
  heroSub: { color: 'rgba(255,255,255,0.92)', fontSize: 14.5, marginTop: 6, fontWeight: '600', maxWidth: '80%' },
  credit: { position: 'absolute', right: 14, top: 6, color: 'rgba(255,255,255,0.7)', fontSize: 9 },
  pill: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 14, paddingVertical: 9, borderRadius: 999, backgroundColor: C.primaryTint, borderWidth: 1, borderColor: C.line },
  pillOn: { backgroundColor: C.primary, borderColor: C.primary },
  pillT: { fontWeight: '700', color: C.ink, fontSize: 13.5 },
  fields: { borderWidth: 1, borderColor: C.line, borderRadius: 18, marginTop: 8, marginHorizontal: 4, overflow: 'hidden' },
  field: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 14, paddingVertical: 11 },
  fieldTop: { borderTopWidth: 1, borderTopColor: C.line },
  fieldLeft: { borderLeftWidth: 1, borderLeftColor: C.line },
  fieldL: { fontSize: 12, color: C.muted },
  fieldV: { fontSize: 15.5, fontWeight: '800', color: C.ink, marginTop: 1 },
  swap: { position: 'absolute', right: 16, top: 40, zIndex: 2, width: 36, height: 36, borderRadius: 18, backgroundColor: '#fff', borderWidth: 1, borderColor: C.line, alignItems: 'center', justifyContent: 'center' },
  cta: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: C.primary, borderRadius: 16, paddingVertical: 15, marginHorizontal: 4, marginTop: 10, marginBottom: 6 },
  ctaT: { color: '#fff', fontSize: 17, fontWeight: '800' },
  blob: { position: 'absolute', borderRadius: 999, backgroundColor: 'rgba(255,255,255,0.09)' },
  cur: { borderRadius: 16, paddingHorizontal: 12, paddingVertical: 7, backgroundColor: 'rgba(255,255,255,0.18)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.25)' },
  greet: { color: 'rgba(255,255,255,0.88)', fontSize: 14, marginTop: 8, fontWeight: '600' },
  headline: { color: '#fff', fontSize: 27, fontWeight: '800', marginTop: 2, letterSpacing: -0.5, lineHeight: 33 },
  card: { backgroundColor: '#fff', marginHorizontal: 16, marginTop: -70, borderRadius: 24, padding: 10 },
  search: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: C.bg, borderRadius: 18, padding: 10, marginBottom: 4, borderWidth: 1, borderColor: C.line },
  searchIc: { width: 40, height: 40, borderRadius: 14, alignItems: 'center', justifyContent: 'center' },
  grid: { flexDirection: 'row', flexWrap: 'wrap', paddingTop: 4 },
  tile: { width: '20%', alignItems: 'center', paddingVertical: 9 },
  tileIc: { width: 50, height: 50, borderRadius: 17, alignItems: 'center', justifyContent: 'center' },
  tileT: { fontSize: 11.5, fontWeight: '700', color: C.ink, marginTop: 6 },
  recent: { width: 220, flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: '#fff', borderRadius: 16, padding: 12 },
  recentIc: { width: 34, height: 34, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  offer: { height: 148, borderRadius: 22, padding: 18, overflow: 'hidden' },
  offerKick: { color: 'rgba(255,255,255,0.8)', fontSize: 11, fontWeight: '800', letterSpacing: 1, textTransform: 'uppercase' },
  offerBig: { color: '#fff', fontSize: 26, fontWeight: '800', letterSpacing: -0.4, marginTop: 2 },
  offerText: { color: 'rgba(255,255,255,0.92)', fontSize: 13, marginTop: 2, maxWidth: '78%' },
  code: { position: 'absolute', left: 18, bottom: 16, flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: 'rgba(255,255,255,0.18)', borderWidth: 1.5, borderStyle: 'dashed', borderColor: 'rgba(255,255,255,0.75)', borderRadius: 10, paddingHorizontal: 10, paddingVertical: 5 },
  codeT: { color: '#fff', fontWeight: '800', letterSpacing: 1.2 },
  dots: { flexDirection: 'row', justifyContent: 'center', gap: 6, marginTop: 10 },
  dot: { width: 6, height: 6, borderRadius: 3, backgroundColor: C.line },
  dotOn: { width: 18, backgroundColor: C.primary },
  pkg: { width: 200, height: 240, backgroundColor: C.navy, borderRadius: 22, overflow: 'hidden' },
  pkgBadge: { position: 'absolute', top: 12, left: 12, flexDirection: 'row', alignItems: 'center', gap: 4, backgroundColor: 'rgba(15,23,42,0.55)', borderRadius: 999, paddingHorizontal: 9, paddingVertical: 4 },
  pkgBody: { position: 'absolute', left: 12, right: 12, bottom: 12 },
  pkgName: { color: '#fff', fontWeight: '800', fontSize: 16, lineHeight: 20 },
  pkgWhere: { color: 'rgba(255,255,255,0.85)', fontSize: 12, marginTop: 3 },
  pkgPrice: { alignSelf: 'flex-start', flexDirection: 'row', alignItems: 'baseline', backgroundColor: '#fff', borderRadius: 10, paddingHorizontal: 9, paddingVertical: 4, marginTop: 8 },
  route: { width: 158, backgroundColor: '#fff', borderRadius: 18, padding: 14 },
  routeCode: { fontSize: 20, fontWeight: '800', color: C.ink, letterSpacing: -0.3 },
  routeLine: { flex: 1, height: 22, alignItems: 'center', justifyContent: 'center', borderBottomWidth: 1.5, borderStyle: 'dashed', borderColor: C.line },
});
