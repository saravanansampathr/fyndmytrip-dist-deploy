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
    if (hasTrip && n.trip_type !== 'multi_city') n.trip_type = n.return_date ? 'round_trip' : 'one_way';
    return n;
  });
  const setTrip = (t: string) => {
    if (t === 'multi_city') {
      // Start from the trip on the card: this flight, then on from where it lands.
      const legs = Array.isArray(q.legs) && q.legs.length >= 2 ? q.legs : [
        { origin: q.origin, destination: q.destination, departure_date: q.departure_date },
        { origin: q.destination, destination: '', departure_date: addDays(q.departure_date, 3) },
      ];
      setQ((p) => ({ ...p, trip_type: 'multi_city', legs, return_date: '' }));
      return;
    }
    setQ((p) => ({ ...p, trip_type: 'one_way' }));
    if (t === 'round_trip') { if (q.return_date) set({ trip_type: t }); else setOpen('return_date'); }
    else set({ return_date: '' });
  };
  // Multi-city: 2 to 6 flights, each from, to and date (Saravanan, Dec 23 2026).
  const multi = hasTrip && q.trip_type === 'multi_city';
  const legs: any[] = multi && Array.isArray(q.legs) ? q.legs : [];
  const setLeg = (i: number, patch: Record<string, any>) => setQ((p) => {
    const L = (p.legs || []).map((l: any) => ({ ...l }));
    L[i] = { ...L[i], ...patch };
    // The next flight leaves from where this one lands, and not before it.
    if (patch.destination && L[i + 1] && !L[i + 1].origin) L[i + 1].origin = patch.destination;
    for (let k = 1; k < L.length; k++) if (L[k].departure_date < L[k - 1].departure_date) L[k].departure_date = L[k - 1].departure_date;
    return { ...p, legs: L };
  });
  const addLeg = () => setQ((p) => { const L = p.legs || []; const last = L[L.length - 1] || {}; return { ...p, legs: [...L, { origin: last.destination || '', destination: '', departure_date: addDays(last.departure_date || p.departure_date, 3) }] }; });
  const dropLeg = (i: number) => setQ((p) => ({ ...p, legs: (p.legs || []).filter((_: any, k: number) => k !== i) }));
  const go = () => {
    if (multi) {
      const k = legs.findIndex((l) => !l.origin || !l.destination);
      if (k >= 0) { setOpen(`leg-${k}-${legs[k].origin ? 'destination' : 'origin'}`); return; }
      // The card's own from/to/date follow the first flight, for recent searches and Edit.
      onSearch({ ...q, origin: legs[0].origin, destination: legs[0].destination, departure_date: legs[0].departure_date });
      return;
    }
    onSearch(q);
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
      {hasTrip ? <View style={{ marginBottom: 12 }}><Segmented value={multi ? 'multi_city' : round ? 'round_trip' : 'one_way'} options={[['one_way', 'One way'], ['round_trip', 'Round trip'], ['multi_city', 'Multi-city']]} onChange={setTrip} testID="trip-type" /></View> : null}
      {multi ? (
        <View testID="multi-legs">
          {legs.map((l, i) => {
            const a = airportCity(l.origin), b = airportCity(l.destination), p = dateParts(l.departure_date);
            return (
              <View key={i} style={[st.box, { marginBottom: 8, flexDirection: 'row', alignItems: 'stretch' }]} testID={`leg-row-${i}`}>
                <Pressable onPress={() => setOpen(`leg-${i}-origin`)} style={st.legCell} accessibilityRole="button" accessibilityLabel={`Flight ${i + 1} from ${a ? a[1] : 'choose'}`} testID={`leg-${i}-origin`}>
                  <Text style={T.tiny}>Flight {i + 1} · From</Text>
                  <Text style={[st.legBig, !l.origin && { color: C.faint }]} numberOfLines={1}>{l.origin || 'From'}</Text>
                  <Text style={st.sub} numberOfLines={1}>{a ? a[1] : ' '}</Text>
                </Pressable>
                <Pressable onPress={() => setOpen(`leg-${i}-destination`)} style={[st.legCell, st.legLine]} accessibilityRole="button" accessibilityLabel={`Flight ${i + 1} to ${b ? b[1] : 'choose'}`} testID={`leg-${i}-destination`}>
                  <Text style={T.tiny}>To</Text>
                  <Text style={[st.legBig, !l.destination && { color: C.primary }]} numberOfLines={1}>{l.destination || 'Choose'}</Text>
                  <Text style={st.sub} numberOfLines={1}>{b ? b[1] : ' '}</Text>
                </Pressable>
                <Pressable onPress={() => setOpen(`leg-${i}-date`)} style={[st.legCell, st.legLine]} accessibilityRole="button" accessibilityLabel={`Flight ${i + 1} on ${p.short}`} testID={`leg-${i}-date`}>
                  <Text style={T.tiny}>Date</Text>
                  <Text style={st.legBig} numberOfLines={1}>{p.day}</Text>
                  <Text style={st.sub} numberOfLines={1}>{p.sub}</Text>
                </Pressable>
                {legs.length > 2 ? <Pressable onPress={() => dropLeg(i)} hitSlop={10} accessibilityRole="button" accessibilityLabel={`Remove flight ${i + 1}`} testID={`leg-${i}-remove`} style={st.clear}><Ionicons name="close" size={14} color={C.muted} /></Pressable> : null}
              </View>
            );
          })}
          {legs.length < 6 ? (
            <Pressable onPress={addLeg} accessibilityRole="button" testID="leg-add" style={({ pressed }) => [st.box, { borderStyle: 'dashed', padding: 12, alignItems: 'center' }, pressed && { backgroundColor: C.hair }]}>
              <Text style={{ color: C.primary, fontWeight: '800' }}>+ Add another flight</Text>
            </Pressable>
          ) : null}
        </View>
      ) : null}
      {!multi && places.length ? (
        <View style={st.box}>
          {places.map(placeTile)}
          {places.length === 2 ? (
            <Pressable onPress={swap} accessibilityRole="button" accessibilityLabel={`Swap ${places[0].label} and ${places[1].label}`} testID="swap" style={st.swap}>
              <Ionicons name="swap-vertical" size={20} color={C.primary} />
            </Pressable>
          ) : null}
        </View>
      ) : null}
      <View style={{ flexDirection: 'row', gap: 10, marginTop: 10, display: multi ? 'none' : 'flex' }}>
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
      <Button title={ctaLabel(brand) || `Search ${svc.label.toLowerCase()}`} icon="search" onPress={go} testID="search-btn" style={{ marginTop: 16, ...ctaShape(brand) }} />

      {places.map((f, i) => f.kind === 'airport'
        ? <AirportSheet key={f.name} open={open === f.name} title={i === 0 ? 'Flying from' : 'Flying to'} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} testID={`f-${f.name}`} />
        : <PlaceSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name]} placeholder={f.placeholder} popular={placesFor(svc.key, places.length === 2 ? f.name : '')} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} testID={`f-${f.name}`} />)}
      {dates.map((f, i) => (
        <CalendarSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name] || (i === 1 ? addDays(q[dates[0].name], svc.key === 'flight' ? 2 : 1) : '')} min={i === 1 ? addDays(q[dates[0].name], 1) : undefined} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} />
      ))}
      {legs.map((l, i) => (
        <React.Fragment key={`leg-sheets-${i}`}>
          <AirportSheet open={open === `leg-${i}-origin`} title={`Flight ${i + 1}: flying from`} onClose={() => setOpen('')} onPick={(v) => { setLeg(i, { origin: v }); setOpen(''); }} testID={`leg-${i}-origin`} />
          <AirportSheet open={open === `leg-${i}-destination`} title={`Flight ${i + 1}: flying to`} onClose={() => setOpen('')} onPick={(v) => { setLeg(i, { destination: v }); setOpen(''); }} testID={`leg-${i}-destination`} />
          <CalendarSheet open={open === `leg-${i}-date`} title={`Flight ${i + 1} date`} value={l.departure_date} min={i > 0 ? legs[i - 1].departure_date : undefined} onClose={() => setOpen('')} onPick={(v) => { setLeg(i, { departure_date: v }); setOpen(''); }} />
        </React.Fragment>
      ))}
      <PaxSheet open={open === 'pax'} svcKey={svc.key} q={q} fields={paxFields as any} onClose={() => setOpen('')} onDone={(patch) => { set(patch); setOpen(''); }} />
    </View>
  );
}

const st = StyleSheet.create({
  legCell: { flex: 1, paddingHorizontal: 12, paddingVertical: 10 },
  legLine: { borderLeftWidth: 1, borderLeftColor: C.line },
  legBig: { fontSize: 18, fontWeight: '800', color: C.ink, marginTop: 2 },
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
