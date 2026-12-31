// Search results the way the big OTAs show them: a date strip to move the
// trip a day either way, sort tabs (Best / Cheapest / Fastest ...) with the
// top price or time under each, a row of quick filters, result cards with
// Best / Cheapest / Fastest badges, and full Sort and Filter pages built
// per service from the results themselves (src/filters.ts). Sort and Filters
// sit in one row at the top of the list; nothing floats over the results.
import React, { useEffect, useMemo, useState } from 'react';
import { FlatList, Image, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { Ionicons, MaterialCommunityIcons } from '@expo/vector-icons';
import { api } from '../src/api';
import { SERVICES, serviceFor, busReturnQuery, defaults, isBusRound, isMulti, isRound } from '../src/services';
import { flow, useApp } from '../src/store';
import { canOfferTestMode, useAskTestMode } from '../src/testMode';
import { money } from '../src/money';
import { saveRecent } from '../src/recent';
import { Button, Empty, SkeletonCards, Tag } from '../src/components/ui';
import { Sheet } from '../src/components/Sheet';
import { RangeSlider } from '../src/components/RangeSlider';
import { ServiceIcon } from '../src/components/ServiceIcon';
import { VisaAskSheet } from '../src/components/VisaAskSheet';
import { useVisaFees, visaServiceFee, visaSplit } from '../src/visaFees';
import { addDays, dateParts, toISO } from '../src/components/pickers';
import { C, SVC_COLOR, elevate, shade } from '../src/theme';
import {
  ChoiceGroup, FilterState, Group, Quick, QUICK, SLOTS, SORT_META, SORT_TABS, SlotGroup, SortKey,
  activeCount, bestScores, emptyState, groupsFor, hrs, options, passes, slotOf, sortOffers, sortsFor,
} from '../src/filters';

const LIST_PREVIEW = 6;
const TAB_LABEL: Partial<Record<SortKey, string>> = { early: 'Earliest', stars: 'Top rated', short: 'Shortest', cover: 'Top cover' };
const mins = (o: any) => Number(o.duration_minutes) || 0;
// "6 visas found", "17 insurance plans found".
const NOUN: Record<string, [string, string]> = {
  flight: ['flight', 'flights'], hotel: ['hotel', 'hotels'], bus: ['bus', 'buses'], cab: ['cab', 'cabs'], holiday: ['holiday', 'holidays'],
  cruise: ['cruise', 'cruises'], activity: ['activity', 'activities'], insurance: ['insurance plan', 'insurance plans'], visa: ['country', 'countries'],
};
const noun = (k: string, n: number) => (NOUN[k] || [k, k])[n === 1 ? 0 : 1];

/**
 * Hotels: the API returns one offer per room rate. Show one card per hotel
 * (its cheapest rate, with every rate under `rates` for the room choice on
 * the next screen) and attach the hotel's content (photos, area, highlights).
 */
function groupHotels(r: any, list: any[]) {
  const props = r?.data?.properties || {};
  const by = new Map<string, any[]>();
  for (const o of list) {
    const k = String(o.property_key || o.carrier_or_provider);
    if (!by.has(k)) by.set(k, []);
    by.get(k)!.push({ ...o, property: props[o.property_key] || null });
  }
  return [...by.values()].map((rates) => {
    rates.sort((a, b) => Number(a.gross_amount) - Number(b.gross_amount));
    return { ...rates[0], rates, is_refundable: rates.some((x) => x.is_refundable) };
  });
}

export default function Results() {
  const { svc: key } = useLocalSearchParams<{ svc: string }>();
  const svc = serviceFor(key);
  const { user, testMode } = useApp();
  const askTestMode = useAskTestMode();
  const groups = groupsFor(svc.key);
  const [q, setQ] = useState<Record<string, any>>(() => flow.query[svc.key] || defaults(svc));
  const [offers, setOffers] = useState<any[] | null>(null);
  const [err, setErr] = useState('');
  const [sort, setSort] = useState<SortKey>('best');
  const [f, setF] = useState<FilterState>(emptyState);
  const [sheet, setSheet] = useState<'' | 'sort' | 'filter'>('');
  const [expanded, setExpanded] = useState<Record<string, boolean>>({});
  // Round-trip flights: pick the onward flight, then the return one.
  const round = svc.key === 'flight' && isRound(q);
  // Multi-city flights: one flight per leg, in order (2 to 6 legs).
  const multi = svc.key === 'flight' && isMulti(q);
  const chained = round || multi;
  // Bus round trip (Dec 25): book the onward bus, then the return bus is offered (as on the website).
  const busRound = svc.key === 'bus' && isBusRound(q);
  const [legs, setLegs] = useState<any[][]>([]);
  const [leg, setLeg] = useState(0);
  const [picks, setPicks] = useState<any[]>([]);
  const onward = picks[0] || null;
  const dateField = svc.fields.find((x) => x.type === 'date');

  const load = () => {
    setOffers(null); setErr(''); setLeg(0); setPicks([]);
    // A new search has new prices and times: keep the choices, reset the sliders.
    setF((s) => ({ ...s, price: null, max: {} }));
    api(svc.method || 'POST', svc.search, svc.body(q))
      .then((r) => {
        const lists = chained && svc.legOffers ? svc.legOffers(r) : [svc.offers(r, q)];
        if (svc.key === 'hotel') lists[0] = groupHotels(r, lists[0]);
        setLegs(lists);
        flow.offers[svc.key] = lists[0]; setOffers(lists[0]);
      })
      .catch((e) => setErr(e.message));
  };
  useEffect(load, [key, q]);

  // Go to leg n, keeping the flights picked for the legs before it.
  const toLeg = (n: number, picked: any) => {
    setPicks((p) => { const next = p.slice(0, n); if (picked && n > 0) next[n - 1] = picked; return next; });
    setLeg(n); setOffers(legs[n] || []);
    setF(emptyState()); setSort('best');
  };
  const [ask, setAsk] = useState<any>(null);
  const choose = (o: any) => {
    if (o.ask) { setAsk(o); return; }
    if (chained && leg < legs.length - 1) { toLeg(leg + 1, o); return; }
    const pick = round ? { ...onward, ret: o } : multi ? { ...picks[0], more: [...picks.slice(1), o] } : o;
    if (chained) flow.offers[svc.key] = [pick];
    flow.busReturn = busRound ? busReturnQuery(q) : svc.key === 'bus' ? null : flow.busReturn;
    router.push({ pathname: '/details', params: { svc: svc.key, id: svc.id(pick) } });
  };

  const moveDate = (d: string) => {
    if (!dateField) return;
    const next = { ...q, [dateField.name]: d };
    // Keep the stay / trip length when the start date moves.
    const end = svc.fields.filter((x) => x.type === 'date')[1];
    if (end && q[end.name]) { const len = Math.max(1, Math.round((new Date(q[end.name]).getTime() - new Date(q[dateField.name]).getTime()) / 864e5)); next[end.name] = addDays(d, len); }
    flow.query[svc.key] = next; saveRecent(svc.key, next).catch(() => {}); setQ(next);
  };

  // Visa countries with fees on request stay after the priced visas, outside sorting and filters.
  const allRows = offers || [], askRows = useMemo(() => allRows.filter((o) => o.ask), [offers]), all = useMemo(() => allRows.filter((o) => !o.ask), [offers]);
  const scores = useMemo(() => bestScores(svc, all), [offers]);
  const prices = useMemo(() => all.map((o) => svc.price(o)).filter((n) => Number.isFinite(n)), [offers]);
  const pMin = prices.length ? Math.min(...prices) : 0;
  const pMax = prices.length ? Math.max(...prices) : 0;
  const pStep = Math.max(1, Math.round((pMax - pMin) / 100));
  const filtered = useMemo(() => all.filter((o) => passes(svc, groups, f, o)), [offers, f]);
  const list = useMemo(() => [...sortOffers(svc, filtered, sort, scores), ...askRows], [filtered, sort, scores, askRows]);
  const n = activeCount(f);
  const sorts = sortsFor(svc.key);

  // Badges: the best, cheapest and fastest of everything found.
  const top = useMemo(() => {
    if (!all.length) return { best: null, cheap: null, fast: null } as any;
    const by = (k: SortKey) => sortOffers(svc, all, k, scores)[0];
    return { best: all.length > 2 ? by('best') : null, cheap: by('price'), fast: all.some(mins) && svc.times ? by('fast') : null };
  }, [offers, scores]);
  const tabs = (SORT_TABS[svc.key] || []).filter((k) => sorts.includes(k));
  const tabInfo = (k: SortKey) => {
    const o = filtered.length ? sortOffers(svc, filtered, k, scores)[0] : null;
    if (!o) return '';
    if (k === 'fast' && mins(o)) return hrs(mins(o));
    if (k === 'early' && svc.times) return svc.times(o).dep;
    if (k === 'stars' && o.star_rating) return `${o.star_rating}★ from ${money(svc.price(o), o.currency)}`;
    if (k === 'short') return `${Number(o.duration_nights ?? o.nights) || '-'} nights`;
    if (k === 'cover' && o.coverage_amount) return `${money(o.coverage_amount, 'INR')} cover`;
    return money(svc.price(o), o.currency);
  };

  // Filter changes.
  const sel = (g: string) => f.sel[g] || [];
  const toggleSel = (g: string, v: string) => setF((s) => { const cur = s.sel[g] || []; return { ...s, sel: { ...s.sel, [g]: cur.includes(v) ? cur.filter((x) => x !== v) : [...cur, v] } }; });
  const toggleOn = (id: string) => setF((s) => ({ ...s, on: { ...s.on, [id]: !s.on[id] } }));
  const clearAll = () => setF(emptyState());
  const quickOn = (x: Quick) => (x.toggle ? !!f.on[x.toggle] : sel(x.group!).includes(x.value!));
  const quickPress = (x: Quick) => (x.toggle ? toggleOn(x.toggle) : toggleSel(x.group!, x.value!));
  // Quick chips only for filters that match something in these results.
  const quick = (QUICK[svc.key] || []).filter((x) => {
    if (x.toggle) return groups.some((g) => g.kind === 'toggles' && g.items.some((t) => t.id === x.toggle && all.some(t.test)));
    const g = groups.find((y) => y.id === x.group);
    return !!g && g.kind === 'slots' && all.some((o) => slotOf(g.get(o)) === x.value);
  });

  const places = svc.fields.filter((x) => x.kind).map((x) => q[x.name]).filter(Boolean).join(round ? ' ⇄ ' : ' → ');
  const pax = svc.pax(q);
  const month = svc.key === 'cruise' ? (svc.fields.find((x) => x.name === 'sail_month')?.options || []).find(([v]) => v === q.sail_month)?.[1] : '';
  const sub = [dateField ? dateParts(q[dateField.name]).short + (round ? ' – ' + dateParts(q.return_date).short : '') : month || '', `${pax} ${svc.key === 'hotel' ? 'guest' : 'traveller'}${pax > 1 ? 's' : ''}`].filter(Boolean).join(' · ');
  const mPlaces = multi ? [q.legs[0].origin, ...q.legs.map((l: any) => l.destination)].join(' → ') : '';
  const mSub = multi ? `${dateParts(q.legs[0].departure_date).short} – ${dateParts(q.legs[q.legs.length - 1].departure_date).short} · ${pax} traveller${pax > 1 ? 's' : ''}` : '';
  const strip = dateField && leg === 0 ? Array.from({ length: 7 }, (_, i) => addDays(q[dateField.name], i - 3)).filter((d) => d >= toISO(new Date())) : [];

  // The team on the live app: no live supplier is connected yet, so an empty
  // list offers the demo site's sample fares straight away (Dec 29).
  const testFaresOffer = canOfferTestMode(user, testMode) && !all.length ? (
    <Button kind="soft" title="Show test fares (demo)" onPress={() => askTestMode(true, load)} testID="empty-test-mode" style={{ marginTop: 8 }} />
  ) : null;

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <Stack.Screen options={{
        headerTitle: () => (
          <View style={{ alignItems: 'flex-start' }}>
            <Text style={{ fontSize: 16, fontWeight: '800', color: C.ink }} numberOfLines={1} testID="results-title">{mPlaces || places || svc.label}</Text>
            <Text style={{ fontSize: 12, color: C.muted }} numberOfLines={1}>{mSub || sub}</Text>
          </View>
        ),
        headerRight: () => <Pressable onPress={() => router.canGoBack() ? router.back() : router.replace({ pathname: '/search', params: { svc: svc.key } })} hitSlop={8} testID="results-edit" style={st.edit}><Ionicons name="create-outline" size={16} color={C.primary} /><Text style={{ color: C.primary, fontWeight: '700' }}>Edit</Text></Pressable>,
      }} />
      {strip.length && !multi ? (
        <View style={st.strip}>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ paddingHorizontal: 10, gap: 6 }}>
            {strip.map((d) => { const on = d === q[dateField!.name]; const p = dateParts(d); return (
              <Pressable key={d} onPress={() => moveDate(d)} testID={`date-${d}`} accessibilityRole="tab" accessibilityState={{ selected: on }} style={[st.day, on && st.dayOn]}>
                <Text style={[{ fontSize: 11, color: C.muted, fontWeight: '600' }, on && { color: C.primary }]}>{p.short.split(',')[0]}</Text>
                <Text style={[{ fontSize: 14, color: C.ink, fontWeight: '700' }, on && { color: C.primary }]}>{p.day}</Text>
              </Pressable>
            ); })}
          </ScrollView>
        </View>
      ) : null}

      {round && offers ? (
        <View style={st.legBar} testID="leg-bar">
          {[0, 1].map((i) => {
            const on = leg === i;
            const from = i === 0 ? q.origin : q.destination, to = i === 0 ? q.destination : q.origin;
            const d = i === 0 ? q.departure_date : q.return_date;
            const chosen = i === 0 && onward && leg === 1;
            return (
              <Pressable key={i} onPress={() => (i === 0 && leg === 1 ? toLeg(0, null) : null)} disabled={!(i === 0 && leg === 1)} testID={`leg-${i}`} accessibilityRole="tab" accessibilityState={{ selected: on }} style={[st.legTab, on && st.legTabOn]}>
                <Text style={[st.legK, on && { color: C.primary }]}>{i === 0 ? 'Onward' : 'Return'} · {dateParts(d).short}</Text>
                <Text style={st.legV} numberOfLines={1}>{from} → {to}</Text>
                {chosen ? <Text style={{ fontSize: 11.5, color: C.ok, fontWeight: '700' }} numberOfLines={1}>✓ {onward.carrier_or_provider} {svc.times?.(onward).dep} · Change</Text> : <Text style={{ fontSize: 11.5, color: C.muted }}>{on ? 'Choose a flight' : i === 1 ? 'Next' : ''}</Text>}
              </Pressable>
            );
          })}
        </View>
      ) : null}
      {busRound && offers ? (
        <View style={[st.legBar, { flexDirection: 'column', alignItems: 'stretch', gap: 2 }]} testID="bus-round-bar">
          <Text style={st.legK}>Round trip · step 1 of 2</Text>
          <Text style={st.legV} numberOfLines={2}>Choose your onward bus, {q.origin} → {q.destination} on {dateParts(q.departure_date).short}.</Text>
          <Text style={{ fontSize: 12, color: C.muted }}>Your return bus, {q.destination} → {q.origin} on {dateParts(q.return_date).short}, comes right after you book this one.</Text>
        </View>
      ) : null}
      {multi && offers ? (
        <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ flexGrow: 0 }} contentContainerStyle={st.legBar} testID="leg-bar">
          {(q.legs || []).map((l: any, i: number) => {
            const on = leg === i, done = i < leg && picks[i];
            return (
              <Pressable key={i} onPress={() => (i < leg ? toLeg(i, null) : null)} disabled={i >= leg} testID={`leg-${i}`} accessibilityRole="tab" accessibilityState={{ selected: on }} style={[st.legTab, { minWidth: 132 }, on && st.legTabOn]}>
                <Text style={[st.legK, on && { color: C.primary }]}>Flight {i + 1} · {dateParts(l.departure_date).short}</Text>
                <Text style={st.legV} numberOfLines={1}>{l.origin} → {l.destination}</Text>
                {done ? <Text style={{ fontSize: 11.5, color: C.ok, fontWeight: '700' }} numberOfLines={1}>✓ {picks[i].carrier_or_provider} {svc.times?.(picks[i]).dep} · Change</Text> : <Text style={{ fontSize: 11.5, color: C.muted }}>{on ? 'Choose a flight' : ''}</Text>}
              </Pressable>
            );
          })}
        </ScrollView>
      ) : null}
      {err ? <Empty icon="cloud-offline-outline" title="We couldn't search right now" text={err}><Button title="Try again" onPress={load} />{testFaresOffer}</Empty>
        : offers === null ? <SkeletonCards testID="results-loading" />
        : (
          <FlatList
            data={list}
            keyExtractor={(o, i) => svc.id(o) + ':' + i}
            contentContainerStyle={{ paddingBottom: 32 }}
            ListHeaderComponent={allRows.length ? (
              <View>
                {tabs.length ? (
                  <View style={st.tabs} accessibilityRole="tablist">
                    {tabs.map((k) => { const on = sort === k; return (
                      <Pressable key={k} onPress={() => setSort(k)} style={[st.tab, on && st.tabOn]} testID={`tab-${k}`} accessibilityRole="tab" accessibilityState={{ selected: on }}>
                        <Text style={[st.tabT, on && { color: C.primary }]} numberOfLines={1}>{TAB_LABEL[k] || SORT_META[k].label}</Text>
                        <Text style={[st.tabS, on && { color: C.ink }]} numberOfLines={1}>{tabInfo(k)}</Text>
                      </Pressable>
                    ); })}
                  </View>
                ) : null}
                <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={st.quickRow} testID="quick-filters">
                  <Pressable onPress={() => setSheet('filter')} style={[st.qchip, n ? st.qchipOn : null]} testID="quick-all" accessibilityRole="button" accessibilityLabel={`All filters${n ? `, ${n} on` : ''}`}>
                    <MaterialCommunityIcons name="tune-variant" size={16} color={n ? C.primary : C.ink} />
                    <Text style={[st.qchipT, n ? { color: C.primary } : null]}>Filters{n ? ` · ${n}` : ''}</Text>
                  </Pressable>
                  {/* Sort sits in the same row as the filters (Dec 23 2026: no floating button over the list). */}
                  <Pressable onPress={() => setSheet('sort')} style={st.qchip} testID="sort-btn" accessibilityRole="button" accessibilityLabel={`Sort, now ${SORT_META[sort].label}`}>
                    <MaterialCommunityIcons name="sort" size={16} color={C.ink} />
                    <Text style={st.qchipT}>Sort</Text>
                  </Pressable>
                  {quick.map((x) => { const on = quickOn(x); return (
                    <Pressable key={x.label} onPress={() => quickPress(x)} style={[st.qchip, on && st.qchipOn]} testID={`quick-${x.toggle || x.group + '-' + x.value}`} accessibilityRole="checkbox" accessibilityState={{ checked: on }}>
                      <MaterialCommunityIcons name={x.icon as any} size={15} color={on ? C.primary : C.muted} />
                      <Text style={[st.qchipT, on && { color: C.primary }]}>{x.label}</Text>
                      {on ? <Ionicons name="close" size={14} color={C.primary} /> : null}
                    </Pressable>
                  ); })}
                </ScrollView>
                <View style={st.countRow}>
                  <Text testID="result-count" style={st.count}>{list.length === (all.length + askRows.length) ? `${list.length} ${noun(svc.key, list.length)} found` : `${list.length} of ${(all.length + askRows.length)} ${noun(svc.key, (all.length + askRows.length))}`}</Text>
                  {n ? <Pressable onPress={clearAll} hitSlop={8} testID="clear-filters"><Text style={{ color: C.primary, fontWeight: '700', fontSize: 13 }}>Clear filters</Text></Pressable>
                    : <Text style={{ color: C.faint, fontSize: 12 }}>{SORT_META[sort].label === 'Best' ? 'Sorted by best' : `Sorted: ${SORT_META[sort].label.toLowerCase()}`}</Text>}
                </View>
              </View>
            ) : undefined}
            ListEmptyComponent={<Empty icon="funnel-outline" title={`No ${svc.label.toLowerCase()} match`} text={all.length ? 'Loosen a filter or two to see more options.' : 'Try another date or place.'}>{n ? <Button kind="soft" title="Clear filters" onPress={clearAll} testID="empty-clear" /> : null}{testFaresOffer}</Empty>}
            renderItem={({ item: o }) => <ResultCard svc={svc} o={o} top={top} onPress={() => choose(o)} extra={chained && leg > 0 ? picks.slice(0, leg).reduce((t, x) => t + Number(x?.gross_amount || 0), 0) : 0} extraLabel={multi ? 'all flights' : 'round trip'} />}
          />
        )}

      <Sheet open={sheet === 'sort'} onClose={() => setSheet('')} title="Sort by" testID="sort-sheet">
        <ScrollView style={{ paddingHorizontal: 16 }} contentContainerStyle={{ paddingBottom: 8 }}>
          {sorts.map((v) => { const m = SORT_META[v]; const on = sort === v; return (
            <Pressable key={v} testID={`sort-${v}`} accessibilityRole="radio" accessibilityState={{ checked: on }} onPress={() => { setSort(v); setSheet(''); }} style={[st.opt, on && st.optOn]}>
              <View style={[st.optIc, on && { backgroundColor: C.primary }]}><MaterialCommunityIcons name={m.icon as any} size={20} color={on ? '#fff' : C.muted} /></View>
              <View style={{ flex: 1 }}>
                <Text style={[{ fontSize: 15, color: C.ink, fontWeight: '600' }, on && { fontWeight: '800' }]}>{m.label}</Text>
                <Text style={{ fontSize: 12.5, color: C.muted, marginTop: 1 }}>{m.hint}</Text>
              </View>
              <Ionicons name={on ? 'radio-button-on' : 'radio-button-off'} size={22} color={on ? C.primary : C.faint} />
            </Pressable>
          ); })}
        </ScrollView>
      </Sheet>

      <Sheet open={sheet === 'filter'} onClose={() => setSheet('')} title={`Filters${n ? ` (${n})` : ''}`} testID="filter-sheet"
        footer={<View style={{ flexDirection: 'row', gap: 10 }}>
          <Button kind="ghost" title="Clear all" onPress={clearAll} style={{ flex: 1 }} testID="filter-clear" disabled={!n} />
          <Button title={list.length ? `Show ${list.length} ${list.length === 1 ? 'result' : 'results'}` : 'No results'} onPress={() => setSheet('')} style={{ flex: 1.6 }} testID="filter-apply" />
        </View>}>
        <ScrollView style={{ paddingHorizontal: 16 }} testID="filter-scroll" contentContainerStyle={{ paddingBottom: 18 }}>
          {pMax > pMin ? (
            <View style={st.section}>
              <View style={st.secHead}><Text style={st.fh}>Price</Text>{f.price ? <Pressable onPress={() => setF((s) => ({ ...s, price: null }))} hitSlop={8}><Text style={st.reset}>Reset</Text></Pressable> : null}</View>
              <View style={st.priceRow}>
                <View style={st.priceBox}><Text style={st.priceL}>Min</Text><Text style={st.priceV} testID="price-low">{money((f.price || [pMin, pMax])[0])}</Text></View>
                <View style={{ width: 12, height: 2, backgroundColor: C.line }} />
                <View style={st.priceBox}><Text style={st.priceL}>Max</Text><Text style={st.priceV} testID="price-high">{money((f.price || [pMin, pMax])[1])}</Text></View>
              </View>
              <Histogram values={prices} lo={pMin} hi={pMax} sel={f.price || [pMin, pMax]} />
              <RangeSlider min={pMin} max={pMax} step={pStep} low={(f.price || [pMin, pMax])[0]} high={(f.price || [pMin, pMax])[1]} testID="price-slider"
                onChange={(lo, hi) => setF((s) => ({ ...s, price: lo <= pMin && hi >= pMax ? null : [lo, hi] }))} />
            </View>
          ) : null}
          {groups.map((g) => <FilterGroup key={g.id} g={g} svc={svc} all={all} groups={groups} f={f} setF={setF} sel={sel(g.id)} toggleSel={toggleSel} toggleOn={toggleOn}
            expanded={!!expanded[g.id]} expand={() => setExpanded((e) => ({ ...e, [g.id]: !e[g.id] }))} />)}
        </ScrollView>
      </Sheet>
      <VisaAskSheet row={ask} onClose={() => setAsk(null)} />
    </View>
  );
}

/** A small bar chart of how many results sit at each price, the selected band in colour. */
function Histogram({ values, lo, hi, sel }: { values: number[]; lo: number; hi: number; sel: [number, number] }) {
  const B = 24;
  const bins = Array(B).fill(0);
  for (const v of values) bins[Math.min(B - 1, Math.floor(((v - lo) / Math.max(1, hi - lo)) * B))]++;
  const peak = Math.max(1, ...bins);
  return (
    <View style={{ flexDirection: 'row', alignItems: 'flex-end', height: 34, gap: 2, marginTop: 14, paddingHorizontal: 13 }} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      {bins.map((c, i) => { const at = lo + ((i + 0.5) / B) * (hi - lo); const inside = at >= sel[0] && at <= sel[1]; return <View key={i} style={{ flex: 1, height: c ? 6 + (c / peak) * 28 : 2, borderRadius: 2, backgroundColor: inside ? shade(C.primary, 0.55) : C.line }} />; })}
    </View>
  );
}

function FilterGroup({ g, svc, all, groups, f, setF, sel, toggleSel, toggleOn, expanded, expand }: {
  g: Group; svc: any; all: any[]; groups: Group[]; f: FilterState; setF: React.Dispatch<React.SetStateAction<FilterState>>; sel: string[];
  toggleSel: (g: string, v: string) => void; toggleOn: (id: string) => void; expanded: boolean; expand: () => void;
}) {
  if (g.kind === 'toggles') {
    const items = g.items.filter((t) => all.some(t.test));
    if (!items.length) return null;
    return (
      <View style={st.section}>
        <Text style={st.fh}>{g.title}</Text>
        <View style={st.wrap}>
          {items.map((t) => { const count = all.filter((o) => passes(svc, groups, { ...f, on: { ...f.on, [t.id]: true } }, o)).length; return (
            <Chip key={t.id} on={!!f.on[t.id]} label={t.label} icon={t.icon} count={count} onPress={() => toggleOn(t.id)} testID={`flt-${t.id}`} />
          ); })}
        </View>
      </View>
    );
  }
  if (g.kind === 'max') {
    const vals = all.map(g.get).filter((v) => v > 0);
    if (vals.length < 2) return null;
    const lo = Math.floor(Math.min(...vals) / g.step) * g.step, hi = Math.ceil(Math.max(...vals) / g.step) * g.step;
    if (hi <= lo) return null;
    const cur = f.max[g.id] ?? hi;
    return (
      <View style={st.section}>
        <View style={st.secHead}><Text style={st.fh}>{g.title}</Text><Text style={st.maxV} testID={`max-${g.id}`}>{cur >= hi ? 'Any' : `Up to ${g.fmt(cur)}`}</Text></View>
        <RangeSlider single min={lo} max={hi} step={g.step} low={lo} high={cur} testID={`max-${g.id}-slider`}
          onChange={(_l, h) => setF((s) => { const m = { ...s.max }; if (h >= hi) delete m[g.id]; else m[g.id] = h; return { ...s, max: m }; })} />
        <View style={st.secHead}><Text style={st.edge}>{g.fmt(lo)}</Text><Text style={st.edge}>{g.fmt(hi)}</Text></View>
      </View>
    );
  }
  const opts = options(svc, groups, g as ChoiceGroup | SlotGroup, all, f);
  if (opts.length < 2 && !sel.length) return null;
  if (g.kind === 'slots') {
    return (
      <View style={st.section}>
        <Text style={st.fh}>{g.title}{svc.times ? (g.id === 'arr' ? ` in ${svc.times(all[0]).to}` : ` from ${svc.times(all[0]).from}`) : ''}</Text>
        <View style={st.slots}>
          {SLOTS.map((s) => { const o = opts.find((x) => x.v === s.v); const on = sel.includes(s.v); const off = !o || !o.count; return (
            <Pressable key={s.v} disabled={off && !on} onPress={() => toggleSel(g.id, s.v)} style={[st.slot, on && st.slotOn, off && !on && { opacity: 0.4 }]} testID={`slot-${g.id === 'dep' ? '' : g.id + '-'}${s.v}`} accessibilityRole="checkbox" accessibilityState={{ checked: on, disabled: off && !on }} accessibilityLabel={`${s.label}, ${s.hint}`}>
              <MaterialCommunityIcons name={s.icon as any} size={22} color={on ? C.primary : C.muted} />
              <Text style={[st.slotT, on && { color: C.primary }]} numberOfLines={1}>{s.hint}</Text>
              <Text style={st.slotP} numberOfLines={1}>{o && o.count ? money(o.min) : '—'}</Text>
            </Pressable>
          ); })}
        </View>
      </View>
    );
  }
  const cg = g as ChoiceGroup;
  if (cg.kind === 'chips') {
    return (
      <View style={st.section}>
        <Text style={st.fh}>{g.title}</Text>
        <View style={st.wrap}>
          {opts.map((o) => <Chip key={o.v} on={sel.includes(o.v)} label={o.label} icon={cg.icon ? cg.icon(o.v) : undefined} count={o.count} onPress={() => toggleSel(g.id, o.v)} testID={`fc-${g.id}-${o.v}`} />)}
        </View>
      </View>
    );
  }
  const shown = expanded ? opts : opts.slice(0, LIST_PREVIEW);
  return (
    <View style={st.section}>
      <View style={st.secHead}><Text style={st.fh}>{g.title}</Text>{sel.length ? <Pressable onPress={() => setF((s) => ({ ...s, sel: { ...s.sel, [g.id]: [] } }))} hitSlop={8}><Text style={st.reset}>Reset</Text></Pressable> : null}</View>
      {shown.map((o) => { const on = sel.includes(o.v); const off = !o.count && !on; return (
        <Pressable key={o.v} onPress={() => toggleSel(g.id, o.v)} disabled={off} style={[st.check, off && { opacity: 0.4 }]} testID={g.id === 'carrier' ? 'filter-name' : `fc-${g.id}`} accessibilityRole="checkbox" accessibilityState={{ checked: on, disabled: off }}>
          <Ionicons name={on ? 'checkbox' : 'square-outline'} size={22} color={on ? C.primary : C.faint} />
          {g.id === 'carrier' && svc.key === 'flight' ? <View style={[st.av, { backgroundColor: avatarColour(o.v) }]}><Text style={st.avT}>{initials(o.v)}</Text></View> : null}
          <Text style={{ flex: 1, fontSize: 15, color: C.ink }} numberOfLines={1}>{o.label} <Text style={{ color: C.faint, fontSize: 13 }}>({o.count})</Text></Text>
          {o.count ? <Text style={{ color: C.muted, fontSize: 13 }}>{money(o.min)}</Text> : null}
        </Pressable>
      ); })}
      {opts.length > LIST_PREVIEW ? <Pressable onPress={expand} style={{ paddingVertical: 8 }} testID={`more-${g.id}`}><Text style={{ color: C.primary, fontWeight: '700' }}>{expanded ? 'Show less' : `Show all ${opts.length}`}</Text></Pressable> : null}
    </View>
  );
}

function Chip({ on, label, icon, count, onPress, testID }: { on: boolean; label: string; icon?: string; count?: number; onPress: () => void; testID?: string }) {
  const off = !on && count === 0;
  return (
    <Pressable onPress={onPress} disabled={off} testID={testID} accessibilityRole="checkbox" accessibilityState={{ checked: on, disabled: off }} style={[st.chip, on && st.chipOn, off && { opacity: 0.4 }]}>
      {icon ? <MaterialCommunityIcons name={icon as any} size={16} color={on ? C.primary : C.muted} /> : null}
      <Text style={[{ fontSize: 14, color: C.ink, fontWeight: '500' }, on && { color: C.primary, fontWeight: '700' }]}>{label}</Text>
      {count != null ? <Text style={[st.chipN, on && { color: C.primary }]}>{count}</Text> : null}
    </Pressable>
  );
}

const initials = (s: string) => String(s).split(/\s+/).filter((w) => /^[A-Za-z]/.test(w)).map((w) => w[0]).join('').slice(0, 2).toUpperCase();
const AV = ['#2563eb', '#0d9488', '#7c3aed', '#db2777', '#ea580c', '#0891b2', '#4f46e5', '#16a34a'];
const avatarColour = (s: string) => AV[[...String(s)].reduce((a, c) => a + c.charCodeAt(0), 0) % AV.length];

function ResultCard({ svc, o, top, onPress, extra = 0, extraLabel = 'round trip' }: { svc: any; o: any; top: { best: any; cheap: any; fast: any }; onPress: () => void; extra?: number; extraLabel?: string }) {
  const t = svc.times ? svc.times(o) : null;
  const img = svc.image ? svc.image(o) : null;
  const price = svc.price(o);
  const title = String(svc.title(o));
  const badges: [string, 'brand' | 'ok' | 'plain', string][] = [];
  if (o === top.best) badges.push(['Best', 'brand', 'thumbs-up']);
  if (o === top.cheap) badges.push(['Cheapest', 'ok', 'trending-down']);
  if (o === top.fast && o !== top.cheap) badges.push(['Fastest', 'plain', 'flash']);
  const stars = svc.key === 'hotel' ? Number(o.star_rating) || 0 : 0;
  const vfees = useVisaFees();
  const vq = svc.key === 'visa' ? visaSplit(o, vfees) : null;
  const vsvc = svc.key === 'visa' ? visaServiceFee(vfees, o.cc || o.destination_country) : 0;
  return (
    <Pressable testID="result-card" accessibilityRole="button" accessibilityLabel={`${title}, ${Number.isFinite(price) ? money(price, o.currency) : vq ? money(vq.total) : 'fees on request'}`} onPress={onPress}
      style={({ pressed }) => [st.card, elevate(1), o === top.best && { borderColor: shade(C.primary, 0.6) }, pressed && { transform: [{ scale: 0.99 }] }]}>
      {badges.length ? <View style={{ flexDirection: 'row', gap: 6, marginBottom: 10 }}>{badges.map(([b, tone, ic]) => <Tag key={b} text={b} tone={tone} icon={ic} />)}</View> : null}
      <View style={{ flexDirection: 'row', gap: 12, alignItems: 'center' }}>
        {img ? <Image source={{ uri: img }} style={st.thumb} />
          : svc.key === 'flight' || svc.key === 'bus' ? <View style={[st.thumb, { backgroundColor: avatarColour(title) }]}><Text style={{ fontWeight: '800', color: '#fff', fontSize: 15 }}>{initials(title)}</Text></View>
          : <ServiceIcon svc={svc.key} size={44} variant="soft" />}
        <View style={{ flex: 1 }}>
          <Text style={st.title} numberOfLines={2}>{title}</Text>
          {stars ? <Text style={{ color: C.gold, fontSize: 13, letterSpacing: 1 }} accessibilityLabel={`${stars} star`}>{'★'.repeat(stars)}<Text style={{ color: C.line }}>{'★'.repeat(Math.max(0, 5 - stars))}</Text></Text> : null}
          {svc.subtitle(o) ? <Text style={st.sub} numberOfLines={1}>{svc.subtitle(o)}</Text> : null}
        </View>
        {!t ? <View style={{ alignItems: 'flex-end' }}><Text style={st.price} testID="card-price">{Number.isFinite(price) ? money(price, o.currency) : vq ? money(vq.total) : 'On request'}</Text><Text style={st.sub}>{svc.key === 'visa' ? 'per traveller' : svc.perTraveller ? 'per adult' : svc.key === 'hotel' ? `${o.nights || 1} night${(o.nights || 1) > 1 ? 's' : ''}` : 'total'}</Text></View> : null}
      </View>
      {svc.key === 'visa' ? <Text style={st.vsplit} testID="card-visa-split">{vq ? `${vq.free ? 'No visa fee' : `Visa fee ${money(vq.fee)}`} + FyndMyTrip charge ${money(vq.svc)} + GST ${money(vq.gst)}` : o.ask && vsvc ? `FyndMyTrip charge ${money(vsvc)} + GST, plus the embassy visa fee` : ''}</Text> : null}
      {t ? (
        <View style={st.times}>
          <View><Text style={st.time}>{t.dep}</Text><Text style={st.sub}>{t.from}</Text></View>
          <View style={{ flex: 1, alignItems: 'center', paddingHorizontal: 8 }}>
            <Text style={{ fontSize: 12, color: C.muted }}>{t.dur}</Text>
            <View style={st.track}><View style={st.dot} />{Number(o.stops) ? <View style={[st.dot, { backgroundColor: C.warn, marginHorizontal: 'auto' }]} /> : null}<View style={[st.dot, { marginLeft: 'auto' }]} /></View>
            <Text style={{ fontSize: 11, color: svc.key === 'flight' && o.stops ? C.warn : C.ok, fontWeight: '600' }}>{svc.key === 'flight' ? (o.stops ? `${o.stops} stop${o.layover_city ? ` · ${o.layover_city}` : ''}` : 'Non-stop') : o.bus_type || ''}</Text>
          </View>
          <View style={{ alignItems: 'flex-end' }}><Text style={st.time}>{t.arr}</Text><Text style={st.sub}>{t.to}</Text></View>
          <View style={{ alignItems: 'flex-end', marginLeft: 14, minWidth: 82 }}><Text style={st.price} testID="card-price">{money(price, o.currency)}</Text><Text style={st.sub}>{svc.perTraveller ? 'per adult' : 'per seat'}</Text>{extra ? <Text style={{ fontSize: 11, color: C.ok, fontWeight: '700' }} testID="card-round-total">{money(price + extra, o.currency)} {extraLabel}</Text> : null}</View>
        </View>
      ) : null}
      <View style={st.facts}>
        {svc.facts(o).filter((x: string) => svc.key !== 'flight' || !/^non-stop$|^\d+ stops?/i.test(x)).filter((x: string) => !(svc.key === 'hotel' && (/★ hotel$|^\d+ nights?$/.test(x) || String(svc.subtitle(o)).includes(x)))).slice(0, 3).map((x: string) => <Text key={x} style={st.fact}>{x}</Text>)}
        {svc.refundable(o) ? <Tag text={svc.key === 'flight' ? 'Refundable' : 'Free cancellation'} icon="shield-checkmark" /> : null}
      </View>
    </Pressable>
  );
}

const st = StyleSheet.create({
  legBar: { flexDirection: 'row', gap: 8, paddingHorizontal: 12, paddingVertical: 8, backgroundColor: '#fff', borderBottomWidth: 1, borderBottomColor: C.hair },
  legTab: { flex: 1, borderWidth: 1.5, borderColor: C.line, borderRadius: 14, paddingHorizontal: 10, paddingVertical: 7 },
  legTabOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  legK: { fontSize: 11, fontWeight: '700', color: C.muted },
  legV: { fontSize: 14.5, fontWeight: '800', color: C.ink, marginTop: 1 },
  edit: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 10, paddingVertical: 6, borderRadius: 14, backgroundColor: C.primaryTint },
  strip: { backgroundColor: '#fff', paddingVertical: 8, borderBottomWidth: 1, borderBottomColor: C.hair },
  day: { alignItems: 'center', paddingHorizontal: 12, paddingVertical: 6, borderRadius: 12, minWidth: 64 },
  dayOn: { backgroundColor: C.primaryTint },
  tabs: { flexDirection: 'row', backgroundColor: '#fff', marginHorizontal: 12, marginTop: 12, borderRadius: 16, padding: 4, gap: 4, borderWidth: 1, borderColor: C.line },
  tab: { flex: 1, paddingVertical: 8, paddingHorizontal: 6, borderRadius: 12, alignItems: 'center' },
  tabOn: { backgroundColor: C.primaryTint },
  tabT: { fontSize: 13, fontWeight: '800', color: C.text },
  tabS: { fontSize: 11.5, color: C.muted, marginTop: 1, fontWeight: '600' },
  quickRow: { paddingHorizontal: 12, gap: 8, paddingTop: 12 },
  qchip: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#fff', borderWidth: 1, borderColor: C.line, borderRadius: 999, paddingHorizontal: 12, paddingVertical: 8 },
  qchipOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  qchipT: { fontSize: 13, fontWeight: '700', color: C.ink },
  countRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginHorizontal: 16, marginTop: 14, marginBottom: 10 },
  count: { fontWeight: '700', color: C.muted },
  card: { backgroundColor: '#fff', borderRadius: 18, padding: 14, marginBottom: 12, marginHorizontal: 12, borderWidth: 1, borderColor: 'transparent' },
  thumb: { width: 44, height: 44, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  title: { fontSize: 15.5, fontWeight: '700', color: C.ink },
  sub: { fontSize: 12, color: C.muted },
  vsplit: { fontSize: 11.5, color: C.muted, marginTop: 8, lineHeight: 16 },
  price: { fontSize: 19, fontWeight: '800', color: C.ink },
  times: { flexDirection: 'row', alignItems: 'center', marginTop: 12 },
  time: { fontSize: 19, fontWeight: '800', color: C.ink },
  track: { flexDirection: 'row', alignItems: 'center', height: 2, backgroundColor: C.line, alignSelf: 'stretch', marginVertical: 5 },
  dot: { width: 6, height: 6, borderRadius: 3, backgroundColor: C.faint },
  facts: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 12, paddingTop: 10, borderTopWidth: 1, borderTopColor: C.hair, alignItems: 'center' },
  fact: { fontSize: 11.5, color: C.muted, backgroundColor: C.bg, paddingHorizontal: 8, paddingVertical: 3, borderRadius: 6, overflow: 'hidden' },
  opt: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 11, paddingHorizontal: 10, borderRadius: 14, marginBottom: 4 },
  optOn: { backgroundColor: C.primaryTint },
  optIc: { width: 38, height: 38, borderRadius: 12, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
  section: { paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: C.hair },
  secHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  fh: { fontSize: 15.5, fontWeight: '800', color: C.ink, marginBottom: 10 },
  reset: { color: C.primary, fontWeight: '700', fontSize: 13, marginBottom: 10 },
  maxV: { fontSize: 13.5, fontWeight: '700', color: C.primary, marginBottom: 10 },
  edge: { fontSize: 12, color: C.muted },
  wrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  priceRow: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  priceBox: { flex: 1, borderWidth: 1, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 8 },
  priceL: { fontSize: 11, color: C.muted, fontWeight: '600' },
  priceV: { fontSize: 15, color: C.ink, fontWeight: '800', marginTop: 1 },
  slots: { flexDirection: 'row', gap: 8 },
  slot: { flex: 1, alignItems: 'center', borderWidth: 1.5, borderColor: C.line, borderRadius: 14, paddingVertical: 10, paddingHorizontal: 4, gap: 3 },
  slotOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  slotT: { fontSize: 11, fontWeight: '700', color: C.ink },
  slotP: { fontSize: 11, color: C.muted },
  chip: { flexDirection: 'row', alignItems: 'center', gap: 6, borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 9 },
  chipOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  chipN: { fontSize: 12, color: C.faint, fontWeight: '700' },
  check: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 10 },
  av: { width: 26, height: 26, borderRadius: 8, alignItems: 'center', justifyContent: 'center' },
  avT: { color: '#fff', fontSize: 10.5, fontWeight: '800' },
});
