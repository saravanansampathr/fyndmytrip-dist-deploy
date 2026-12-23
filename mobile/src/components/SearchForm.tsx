// The search card for one service, built from its field list: big tappable
// place tiles with a swap button, date tiles that open a calendar sheet, and
// one travellers (and class) tile that opens a counter sheet.
import React, { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Service, defaults, isRound } from '../services';
import { AirportSheet, Button, Segmented, airportCity } from './ui';
import { CalendarSheet, PaxSheet, PlaceSheet, addDays, dateParts } from './pickers';
import { placesFor } from '../recent';
import { C, T } from '../theme';
import { useApp } from '../store';
import { ctaLabel, ctaShape } from '../brandTheme';

const ICON: Record<string, any> = { origin: 'airplane-outline', destination: 'location-outline' };

export function SearchForm({ svc, initial, onSearch }: { svc: Service; initial?: Record<string, any>; onSearch: (q: Record<string, any>) => void }) {
  const { brand } = useApp();
  const [q, setQ] = useState<Record<string, any>>(() => ({ ...defaults(svc), ...(initial || {}) }));
  const [open, setOpen] = useState<string>('');
  const places = svc.fields.filter((f) => f.kind);
  const dates = svc.fields.filter((f) => f.type === 'date');
  // Options read from the API (a cruise's lines), the field's own options until then.
  const [loaded, setLoaded] = useState<Record<string, [string, string][]>>({});
  useEffect(() => {
    svc.fields.forEach((f) => { if (f.load) f.load().then((o) => setLoaded((p) => ({ ...p, [f.name]: o }))).catch(() => {}); });
  }, [svc.key]);
  const paxFields = svc.fields.filter((f) => f.type === 'number' || f.type === 'select').map((f) => (loaded[f.name] ? { ...f, options: loaded[f.name] } : f));
  // Flights: one way or round trip. The return date tile stays on screen and
  // reads "+ Add return" in one way, as on the big OTAs; tapping it turns the
  // search into a round trip.
  const hasTrip = svc.fields.some((f) => f.name === 'trip_type');
  const round = hasTrip ? isRound(q) : true;
  const set = (patch: Record<string, any>) => setQ((p) => {
    const n = { ...p, ...patch };
    // Keep an end date after its start date (check-out, trip end, return).
    if (dates.length === 2) {
      const [a, b] = dates.map((d) => d.name);
      if (n[b] && n[b] <= n[a]) n[b] = addDays(n[a], svc.key === 'hotel' ? 1 : svc.key === 'flight' ? 2 : 5);
      else if (!n[b] && !dates[1].optional) n[b] = addDays(n[a], svc.key === 'hotel' ? 1 : 5);
    }
    if (hasTrip) n.trip_type = n.return_date ? 'round_trip' : 'one_way';
    return n;
  });
  const setTrip = (t: string) => {
    if (t === 'round_trip') { if (q.return_date) set({ trip_type: t }); else setOpen('return_date'); }
    else set({ return_date: '' });
  };
  const swap = () => { const [a, b] = places.map((f) => f.name); setQ((p) => ({ ...p, [a]: p[b], [b]: p[a] })); };

  const paxSummary = () => {
    if (svc.key === 'flight') {
      const n = (+q.adults || 1) + (+q.children || 0) + (+q.infants || 0);
      const cls = paxFields.filter((f) => f.type === 'select' && f.name !== 'nearby').map((f) => (f.options || []).find(([v]) => v === q[f.name])?.[1]).filter(Boolean);
      return [`${n} Traveller${n > 1 ? 's' : ''}`, ...cls, ...(q.nearby === 'yes' ? ['Nearby airports'] : [])].join(' · ');
    }
    const nums = paxFields.filter((f) => f.type === 'number').map((f) => { const n = +q[f.name] || 1, one = f.label.replace(/s$/, ''); return `${n} ${n > 1 ? one + 's' : one}`; });
    const sel = paxFields.filter((f) => f.type === 'select').map((f) => (f.options || []).find(([v]) => v === q[f.name])?.[1]).filter(Boolean);
    return [...nums, ...sel].join(' · ');
  };

  const placeTile = (f: typeof places[number], i: number) => {
    const v = String(q[f.name] || '');
    const ap = f.kind === 'airport' ? airportCity(v) : null;
    return (
      <Pressable key={f.name} testID={`f-${f.name}`} accessibilityRole="button" accessibilityLabel={`${f.label}: ${ap ? ap[1] : v || 'choose'}`} onPress={() => setOpen(f.name)}
        style={({ pressed }) => [st.place, i > 0 && st.placeLine, pressed && { backgroundColor: C.hair }]}>
        <Ionicons name={f.kind === 'airport' ? (i === 0 ? 'airplane' : 'location') : (ICON[f.name] || 'location-outline')} size={20} color={C.faint} style={{ marginTop: 18 }} />
        <View style={{ flex: 1 }}>
          <Text style={T.tiny}>{f.label}</Text>
          {ap ? (<>
            <Text style={st.big} numberOfLines={1}>{ap[1]} <Text style={st.code}>{ap[0]}</Text></Text>
            <Text style={st.sub} numberOfLines={1}>{ap[2]}</Text>
          </>) : <Text style={[st.big, !v && { color: C.faint }]} numberOfLines={1}>{v || f.placeholder || 'Choose'}</Text>}
        </View>
      </Pressable>
    );
  };

  return (
    <View>
      {hasTrip ? <View style={{ marginBottom: 12 }}><Segmented value={round ? 'round_trip' : 'one_way'} options={[['one_way', 'One way'], ['round_trip', 'Round trip']]} onChange={setTrip} testID="trip-type" /></View> : null}
      {places.length ? (
        <View style={st.box}>
          {places.map(placeTile)}
          {places.length === 2 ? (
            <Pressable onPress={swap} accessibilityRole="button" accessibilityLabel={`Swap ${places[0].label} and ${places[1].label}`} testID="swap" style={st.swap}>
              <Ionicons name="swap-vertical" size={20} color={C.primary} />
            </Pressable>
          ) : null}
        </View>
      ) : null}
      <View style={{ flexDirection: 'row', gap: 10, marginTop: 10 }}>
        {dates.map((f, i) => {
          if (f.optional && !q[f.name]) return (
            <Pressable key={f.name} testID={`f-${f.name}`} accessibilityRole="button" accessibilityLabel={`Add ${f.label.toLowerCase()} date`} onPress={() => setOpen(f.name)} style={({ pressed }) => [st.box, st.tile, { borderStyle: 'dashed' }, pressed && { backgroundColor: C.hair }]}>
              <Text style={T.tiny}>{f.label}</Text>
              <Text style={[st.big, { color: C.primary, fontSize: 16, marginTop: 4 }]}>+ Add {f.label.toLowerCase()}</Text>
              <Text style={st.sub}>Book a round trip</Text>
            </Pressable>
          );
          const p = dateParts(q[f.name]);
          return (
            <Pressable key={f.name} testID={`f-${f.name}`} accessibilityRole="button" accessibilityLabel={`${f.label}, ${p.short}`} onPress={() => setOpen(f.name)} style={({ pressed }) => [st.box, st.tile, pressed && { backgroundColor: C.hair }]}>
              <Text style={T.tiny}>{f.label}</Text>
              <Text style={st.big}>{p.day}</Text>
              <Text style={st.sub}>{p.sub}</Text>
              {f.optional ? <Pressable onPress={() => set({ [f.name]: '' })} hitSlop={10} accessibilityRole="button" accessibilityLabel={`Remove ${f.label.toLowerCase()} date`} testID={`f-${f.name}-clear`} style={st.clear}><Ionicons name="close" size={14} color={C.muted} /></Pressable> : null}
            </Pressable>
          );
        })}
      </View>
      {paxFields.length ? (
        <Pressable testID="f-pax" accessibilityRole="button" accessibilityLabel={paxSummary()} onPress={() => setOpen('pax')} style={({ pressed }) => [st.box, st.tile, { marginTop: 10, flexDirection: 'row', alignItems: 'center' }, pressed && { backgroundColor: C.hair }]}>
          <View style={{ flex: 1 }}>
            <Text style={T.tiny}>{svc.key === 'flight' ? 'Travellers & class' : svc.key === 'hotel' ? 'Rooms & guests' : svc.key === 'cruise' ? 'Month, nights & cruise line' : paxFields[0].label}</Text>
            <Text style={[st.big, { fontSize: 17 }]} testID="pax-summary">{paxSummary()}</Text>
          </View>
          <Ionicons name="chevron-down" size={20} color={C.faint} />
        </Pressable>
      ) : null}
      <Button title={ctaLabel(brand) || `Search ${svc.label.toLowerCase()}`} icon="search" onPress={() => onSearch(q)} testID="search-btn" style={{ marginTop: 16, ...ctaShape(brand) }} />

      {places.map((f, i) => f.kind === 'airport'
        ? <AirportSheet key={f.name} open={open === f.name} title={i === 0 ? 'Flying from' : 'Flying to'} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} testID={`f-${f.name}`} />
        : <PlaceSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name]} placeholder={f.placeholder} popular={placesFor(svc.key, places.length === 2 ? f.name : '')} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} testID={`f-${f.name}`} />)}
      {dates.map((f, i) => (
        <CalendarSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name] || (i === 1 ? addDays(q[dates[0].name], svc.key === 'flight' ? 2 : 1) : '')} min={i === 1 ? addDays(q[dates[0].name], 1) : undefined} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} />
      ))}
      <PaxSheet open={open === 'pax'} svcKey={svc.key} q={q} fields={paxFields as any} onClose={() => setOpen('')} onDone={(patch) => { set(patch); setOpen(''); }} />
    </View>
  );
}

const st = StyleSheet.create({
  box: { borderWidth: 1.5, borderColor: C.line, borderRadius: 16, backgroundColor: '#fff', overflow: 'hidden' },
  place: { flexDirection: 'row', gap: 12, paddingHorizontal: 14, paddingVertical: 12, paddingRight: 64 },
  placeLine: { borderTopWidth: 1, borderTopColor: C.line },
  big: { fontSize: 19, fontWeight: '800', color: C.ink, marginTop: 2 },
  code: { fontSize: 15, fontWeight: '700', color: C.muted },
  sub: { fontSize: 12.5, color: C.muted, marginTop: 1 },
  swap: { position: 'absolute', right: 14, top: '50%', marginTop: -21, width: 42, height: 42, borderRadius: 21, backgroundColor: '#fff', borderWidth: 1.5, borderColor: C.line, alignItems: 'center', justifyContent: 'center' },
  tile: { flex: 1, paddingHorizontal: 14, paddingVertical: 12 },
  clear: { position: 'absolute', top: 10, right: 10, width: 24, height: 24, borderRadius: 12, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
});
