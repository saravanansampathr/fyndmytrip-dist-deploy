// Search results: a date strip to move the trip a day either way, result
// cards, and Sort / Filter bottom sheets pinned at the bottom.
import React, { useEffect, useMemo, useState } from 'react';
import { FlatList, Image, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../src/api';
import { SERVICES, defaults } from '../src/services';
import { flow } from '../src/store';
import { money } from '../src/money';
import { saveRecent } from '../src/recent';
import { Button, Empty, SkeletonCards, Tag } from '../src/components/ui';
import { Sheet } from '../src/components/Sheet';
import { addDays, dateParts, toISO } from '../src/components/pickers';
import { C, SVC_COLOR, elevate } from '../src/theme';

type Sort = 'price' | 'price-desc' | 'early' | 'late' | 'fast';
const SLOTS: [string, string, any, number, number][] = [['early', 'Before 6 AM', 'moon-outline', 0, 6], ['morning', '6 AM – 12 PM', 'sunny-outline', 6, 12], ['afternoon', '12 PM – 6 PM', 'partly-sunny-outline', 12, 18], ['night', 'After 6 PM', 'cloudy-night-outline', 18, 24]];
const minutes = (o: any) => Number(o.duration_minutes) || 0;

export default function Results() {
  const { svc: key } = useLocalSearchParams<{ svc: string }>();
  const svc = SERVICES[key || 'flight'];
  const [q, setQ] = useState<Record<string, any>>(() => flow.query[svc.key] || defaults(svc));
  const [offers, setOffers] = useState<any[] | null>(null);
  const [err, setErr] = useState('');
  const [sort, setSort] = useState<Sort>('price');
  const [refundable, setRefundable] = useState(false);
  const [nonstop, setNonstop] = useState(false);
  const [slots, setSlots] = useState<string[]>([]);
  const [names, setNames] = useState<string[]>([]);
  const [sheet, setSheet] = useState<'' | 'sort' | 'filter'>('');
  const dateField = svc.fields.find((f) => f.type === 'date');

  const load = () => {
    setOffers(null); setErr('');
    api(svc.method || 'POST', svc.search, svc.body(q))
      .then((r) => { const list = svc.offers(r); flow.offers[svc.key] = list; setOffers(list); })
      .catch((e) => setErr(e.message));
  };
  useEffect(load, [key, q]);

  const moveDate = (d: string) => {
    if (!dateField) return;
    const next = { ...q, [dateField.name]: d };
    // Keep the stay / trip length when the start date moves.
    const end = svc.fields.filter((f) => f.type === 'date')[1];
    if (end) { const len = Math.max(1, Math.round((new Date(q[end.name]).getTime() - new Date(q[dateField.name]).getTime()) / 864e5)); next[end.name] = addDays(d, len); }
    flow.query[svc.key] = next; saveRecent(svc.key, next).catch(() => {}); setQ(next);
  };

  const dep = (o: any) => (svc.times ? svc.times(o).dep : '');
  const carriers = useMemo(() => Array.from(new Set((offers || []).map((o) => String(svc.title(o))))).sort(), [offers]);
  const list = useMemo(() => {
    let l = (offers || []).filter((o) => (!refundable || svc.refundable(o)) && (!nonstop || !o.stops)
      && (!slots.length || slots.some((s) => { const sl = SLOTS.find((x) => x[0] === s)!; const h = +dep(o).slice(0, 2); return h >= sl[3] && h < sl[4]; }))
      && (!names.length || names.includes(String(svc.title(o)))));
    l = [...l].sort((a, b) => sort === 'price' ? svc.price(a) - svc.price(b) : sort === 'price-desc' ? svc.price(b) - svc.price(a)
      : sort === 'early' ? dep(a).localeCompare(dep(b)) : sort === 'late' ? dep(b).localeCompare(dep(a)) : minutes(a) - minutes(b));
    return l;
  }, [offers, sort, refundable, nonstop, slots, names]);
  const cheapest = useMemo(() => Math.min(...(offers || []).map((o) => svc.price(o))), [offers]);
  const fastest = useMemo(() => Math.min(...(offers || []).map(minutes).filter(Boolean)), [offers]);
  const activeFilters = (refundable ? 1 : 0) + (nonstop ? 1 : 0) + slots.length + names.length;

  const places = svc.fields.filter((f) => f.kind).map((f) => q[f.name]).filter(Boolean).join(' → ');
  const pax = svc.pax(q);
  const sub = [dateField ? dateParts(q[dateField.name]).short : '', `${pax} ${svc.key === 'hotel' ? 'guest' : 'traveller'}${pax > 1 ? 's' : ''}`].filter(Boolean).join(' · ');
  const strip = dateField ? Array.from({ length: 7 }, (_, i) => addDays(q[dateField.name], i - 3)).filter((d) => d >= toISO(new Date())) : [];

  const SORTS: [Sort, string, any][] = [['price', 'Cheapest first', 'trending-down'], ...(svc.times ? [['early', 'Earliest departure', 'sunny'], ['late', 'Latest departure', 'moon']] as [Sort, string, any][] : []), ...(svc.key === 'flight' || svc.key === 'bus' ? [['fast', 'Fastest', 'flash']] as [Sort, string, any][] : []), ['price-desc', 'Highest price', 'trending-up']];
  const toggle = (arr: string[], v: string, set: (x: string[]) => void) => set(arr.includes(v) ? arr.filter((x) => x !== v) : [...arr, v]);

  return (
    <View style={{ flex: 1 }}>
      <Stack.Screen options={{
        headerTitle: () => (
          <View style={{ alignItems: 'flex-start' }}>
            <Text style={{ fontSize: 16, fontWeight: '800', color: C.ink }} numberOfLines={1} testID="results-title">{places || svc.label}</Text>
            <Text style={{ fontSize: 12, color: C.muted }} numberOfLines={1}>{sub}</Text>
          </View>
        ),
        headerRight: () => <Pressable onPress={() => router.canGoBack() ? router.back() : router.replace({ pathname: '/search', params: { svc: svc.key } })} hitSlop={8} testID="results-edit" style={st.edit}><Ionicons name="create-outline" size={16} color={C.primary} /><Text style={{ color: C.primary, fontWeight: '700' }}>Edit</Text></Pressable>,
      }} />
      {strip.length ? (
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

      {err ? <Empty icon="cloud-offline-outline" title="We couldn't search right now" text={err}><Button title="Try again" onPress={load} /></Empty>
        : offers === null ? <SkeletonCards testID="results-loading" />
        : (
          <FlatList
            data={list}
            keyExtractor={(o, i) => svc.id(o) + ':' + i}
            contentContainerStyle={{ padding: 12, paddingBottom: 110 }}
            ListHeaderComponent={<Text testID="result-count" style={{ fontWeight: '700', color: C.muted, marginBottom: 10, marginLeft: 4 }}>{list.length} {svc.label.toLowerCase()} found</Text>}
            ListEmptyComponent={<Empty icon="funnel-outline" title={`No ${svc.label.toLowerCase()} match`} text="Try clearing the filters or another date.">{activeFilters ? <Button kind="soft" title="Clear filters" onPress={() => { setRefundable(false); setNonstop(false); setSlots([]); setNames([]); }} /> : null}</Empty>}
            renderItem={({ item: o }) => {
              const t = svc.times ? svc.times(o) : null;
              const img = svc.image ? svc.image(o) : null;
              const price = svc.price(o);
              const title = String(svc.title(o));
              return (
                <Pressable testID="result-card" accessibilityRole="button" accessibilityLabel={`${title}, ${money(price, o.currency)}`} onPress={() => router.push({ pathname: '/details', params: { svc: svc.key, id: svc.id(o) } })} style={({ pressed }) => [st.card, elevate(1), pressed && { transform: [{ scale: 0.99 }] }]}>
                  {price === cheapest || (minutes(o) && minutes(o) === fastest && list.length > 1) ? (
                    <View style={{ flexDirection: 'row', gap: 6, marginBottom: 10 }}>
                      {price === cheapest ? <Tag text="Cheapest" tone="ok" icon="trending-down" /> : null}
                      {minutes(o) && minutes(o) === fastest && svc.times ? <Tag text="Fastest" tone="brand" icon="flash" /> : null}
                    </View>
                  ) : null}
                  <View style={{ flexDirection: 'row', gap: 12, alignItems: 'center' }}>
                    {img ? <Image source={{ uri: img }} style={st.thumb} /> : <View style={[st.thumb, { backgroundColor: SVC_COLOR[svc.key] + '18' }]}>{svc.key === 'flight' ? <Text style={{ fontWeight: '800', color: SVC_COLOR.flight }}>{title.split(' ').map((w) => w[0]).join('').slice(0, 2)}</Text> : <Ionicons name={svc.icon as any} size={20} color={SVC_COLOR[svc.key]} />}</View>}
                    <View style={{ flex: 1 }}>
                      <Text style={st.title} numberOfLines={2}>{title}</Text>
                      {svc.subtitle(o) ? <Text style={st.sub} numberOfLines={1}>{svc.subtitle(o)}</Text> : null}
                    </View>
                    {!t ? <View style={{ alignItems: 'flex-end' }}><Text style={st.price}>{money(price, o.currency)}</Text><Text style={st.sub}>{svc.perTraveller ? 'per person' : 'total'}</Text></View> : null}
                  </View>
                  {t ? (
                    <View style={st.times}>
                      <View><Text style={st.time}>{t.dep}</Text><Text style={st.sub}>{t.from}</Text></View>
                      <View style={{ flex: 1, alignItems: 'center', paddingHorizontal: 8 }}>
                        <Text style={{ fontSize: 12, color: C.muted }}>{t.dur}</Text>
                        <View style={st.track}><View style={st.dot} /><View style={[st.dot, { marginLeft: 'auto' }]} /></View>
                        <Text style={{ fontSize: 11, color: o.stops ? C.warn : C.ok, fontWeight: '600' }}>{svc.key === 'flight' ? (o.stops ? `${o.stops} stop` : 'Non-stop') : ''}</Text>
                      </View>
                      <View style={{ alignItems: 'flex-end' }}><Text style={st.time}>{t.arr}</Text><Text style={st.sub}>{t.to}</Text></View>
                      <View style={{ alignItems: 'flex-end', marginLeft: 14, minWidth: 82 }}><Text style={st.price}>{money(price, o.currency)}</Text><Text style={st.sub}>{svc.perTraveller ? 'per person' : 'total'}</Text></View>
                    </View>
                  ) : null}
                  <View style={st.facts}>
                    {svc.facts(o).filter((f) => svc.key !== 'flight' || !/^non-stop$|^\d+ stops?/i.test(f)).slice(0, 3).map((f) => <Text key={f} style={st.fact}>{f}</Text>)}
                    {svc.refundable(o) ? <Tag text="Refundable" icon="shield-checkmark" /> : null}
                  </View>
                </Pressable>
              );
            }}
          />
        )}

      {offers && offers.length ? (
        <View style={[st.fab, elevate(3)]}>
          <Pressable onPress={() => setSheet('sort')} style={st.fabBtn} testID="sort-btn" accessibilityRole="button" accessibilityLabel="Sort">
            <Ionicons name="swap-vertical" size={18} color="#fff" /><Text style={st.fabT}>Sort</Text>
          </Pressable>
          <View style={{ width: 1, backgroundColor: 'rgba(255,255,255,0.25)', marginVertical: 10 }} />
          <Pressable onPress={() => setSheet('filter')} style={st.fabBtn} testID="filter-btn" accessibilityRole="button" accessibilityLabel={`Filter${activeFilters ? `, ${activeFilters} on` : ''}`}>
            <Ionicons name="options-outline" size={18} color="#fff" /><Text style={st.fabT}>Filter</Text>
            {activeFilters ? <View style={st.fabBadge}><Text style={{ fontSize: 11, fontWeight: '800', color: C.navy }}>{activeFilters}</Text></View> : null}
          </Pressable>
        </View>
      ) : null}

      <Sheet open={sheet === 'sort'} onClose={() => setSheet('')} title="Sort by" testID="sort-sheet">
        <View style={{ paddingHorizontal: 16, paddingBottom: 8 }}>
          {SORTS.map(([v, l, ic]) => (
            <Pressable key={v} testID={`sort-${v}`} accessibilityRole="radio" accessibilityState={{ checked: sort === v }} onPress={() => { setSort(v); setSheet(''); }} style={st.opt}>
              <Ionicons name={ic} size={20} color={sort === v ? C.primary : C.muted} />
              <Text style={[{ flex: 1, fontSize: 15, color: C.ink }, sort === v && { fontWeight: '700' }]}>{l}</Text>
              <Ionicons name={sort === v ? 'radio-button-on' : 'radio-button-off'} size={20} color={sort === v ? C.primary : C.faint} />
            </Pressable>
          ))}
        </View>
      </Sheet>

      <Sheet open={sheet === 'filter'} onClose={() => setSheet('')} title="Filters" testID="filter-sheet"
        footer={<View style={{ flexDirection: 'row', gap: 10 }}>
          <Button kind="ghost" title="Clear all" onPress={() => { setRefundable(false); setNonstop(false); setSlots([]); setNames([]); }} style={{ flex: 1 }} testID="filter-clear" />
          <Button title={`Show ${list.length}`} onPress={() => setSheet('')} style={{ flex: 1.4 }} testID="filter-apply" />
        </View>}>
        <ScrollView style={{ paddingHorizontal: 16 }}>
          <Text style={st.fh}>Popular</Text>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
            {svc.key === 'flight' ? <Chip on={nonstop} label="Non-stop" icon="git-commit-outline" onPress={() => setNonstop(!nonstop)} testID="flt-nonstop" /> : null}
            <Chip on={refundable} label="Refundable" icon="shield-checkmark-outline" onPress={() => setRefundable(!refundable)} testID="flt-refund" />
          </View>
          {svc.times ? (<>
            <Text style={st.fh}>Departure time</Text>
            <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
              {SLOTS.map(([v, l, ic]) => <Chip key={v} on={slots.includes(v)} label={l} icon={ic} onPress={() => toggle(slots, v, setSlots)} testID={`slot-${v}`} />)}
            </View>
          </>) : null}
          {carriers.length > 1 && carriers.length <= 20 ? (<>
            <Text style={st.fh}>{svc.key === 'flight' ? 'Airlines' : svc.key === 'hotel' ? 'Hotels' : 'Operators'}</Text>
            {carriers.map((n) => (
              <Pressable key={n} onPress={() => toggle(names, n, setNames)} style={st.check} testID="filter-name" accessibilityRole="checkbox" accessibilityState={{ checked: names.includes(n) }}>
                <Ionicons name={names.includes(n) ? 'checkbox' : 'square-outline'} size={22} color={names.includes(n) ? C.primary : C.faint} />
                <Text style={{ flex: 1, fontSize: 15, color: C.ink }}>{n}</Text>
                <Text style={{ color: C.muted, fontSize: 13 }}>from {money(Math.min(...(offers || []).filter((o) => String(svc.title(o)) === n).map((o) => svc.price(o))))}</Text>
              </Pressable>
            ))}
          </>) : null}
          <View style={{ height: 12 }} />
        </ScrollView>
      </Sheet>
    </View>
  );
}

function Chip({ on, label, icon, onPress, testID }: { on: boolean; label: string; icon: any; onPress: () => void; testID?: string }) {
  return (
    <Pressable onPress={onPress} testID={testID} accessibilityRole="checkbox" accessibilityState={{ checked: on }} style={[st.chip, on && st.chipOn]}>
      <Ionicons name={icon} size={16} color={on ? C.primary : C.muted} /><Text style={[{ fontSize: 14, color: C.ink }, on && { color: C.primary, fontWeight: '700' }]}>{label}</Text>
    </Pressable>
  );
}

const st = StyleSheet.create({
  edit: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingHorizontal: 10, paddingVertical: 6, borderRadius: 14, backgroundColor: C.primaryTint },
  strip: { backgroundColor: '#fff', paddingVertical: 8, borderBottomWidth: 1, borderBottomColor: C.hair },
  day: { alignItems: 'center', paddingHorizontal: 12, paddingVertical: 6, borderRadius: 12, minWidth: 64 },
  dayOn: { backgroundColor: C.primaryTint },
  card: { backgroundColor: '#fff', borderRadius: 18, padding: 14, marginBottom: 12 },
  thumb: { width: 44, height: 44, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  title: { fontSize: 15.5, fontWeight: '700', color: C.ink },
  sub: { fontSize: 12, color: C.muted },
  price: { fontSize: 19, fontWeight: '800', color: C.ink },
  times: { flexDirection: 'row', alignItems: 'center', marginTop: 12 },
  time: { fontSize: 19, fontWeight: '800', color: C.ink },
  track: { flexDirection: 'row', alignItems: 'center', height: 2, backgroundColor: C.line, alignSelf: 'stretch', marginVertical: 5 },
  dot: { width: 6, height: 6, borderRadius: 3, backgroundColor: C.faint },
  facts: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 12, paddingTop: 10, borderTopWidth: 1, borderTopColor: C.hair, alignItems: 'center' },
  fact: { fontSize: 11.5, color: C.muted, backgroundColor: C.bg, paddingHorizontal: 8, paddingVertical: 3, borderRadius: 6, overflow: 'hidden' },
  fab: { position: 'absolute', bottom: 24, alignSelf: 'center', flexDirection: 'row', backgroundColor: C.navy, borderRadius: 28, paddingHorizontal: 6 },
  fabBtn: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 18, paddingVertical: 13 },
  fabT: { color: '#fff', fontWeight: '700', fontSize: 15 },
  fabBadge: { minWidth: 18, height: 18, borderRadius: 9, backgroundColor: C.gold, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4 },
  opt: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: C.hair },
  fh: { fontSize: 15, fontWeight: '700', color: C.ink, marginTop: 16, marginBottom: 10 },
  chip: { flexDirection: 'row', alignItems: 'center', gap: 6, borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 10 },
  chipOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  check: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 11 },
});
