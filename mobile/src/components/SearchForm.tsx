// The search card for one service, built from its field list: big tappable
// place tiles with a swap button, date tiles that open a calendar sheet, and
// one travellers (and class) tile that opens a counter sheet.
// Dec 25 2026 (Saravanan): Round trip only switches the mode and the pickers
// open in order (from, to, departure, return); hotels ask room by room with
// child ages; buses and cabs have round trips; cabs have multi-stop and
// airport transfers with pickup / return times; holidays and cruises ask
// adults, children and infants and show their choices as tiles; insurance
// asks each traveller's date of birth; visas list every country.
import React, { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Field, Service, defaults, dobsOf, mixLabel, roomsLabel, roomsOf, time12 } from '../services';
import { AirportSheet, Button, Segmented, airportCity } from './ui';
import { CalendarSheet, PaxSheet, PlaceSheet, addDays, dateParts } from './pickers';
import { DobsSheet, OptionSheet, RoomsSheet, TimeSheet } from './searchSheets';
import { placesFor } from '../recent';
import { C, T } from '../theme';
import { useApp } from '../store';
import { ctaLabel, ctaShape } from '../brandTheme';

const ICON: Record<string, any> = { origin: 'airplane-outline', destination: 'location-outline' };
const TRIP_OPTS: Record<string, [string, string][]> = {
  flight: [['one_way', 'One way'], ['round_trip', 'Round trip'], ['multi_city', 'Multi-city']],
  bus: [['one_way', 'One way'], ['round_trip', 'Round trip']],
};
const MAX_STOPS = 5;

export function SearchForm({ svc, initial, onSearch }: { svc: Service; initial?: Record<string, any>; onSearch: (q: Record<string, any>) => void }) {
  const { brand } = useApp();
  const [q, setQ] = useState<Record<string, any>>(() => ({ ...defaults(svc), ...(initial || {}) }));
  const [open, setOpen] = useState<string>('');
  // Options read from the API (a cruise's lines), the field's own options until then.
  const [loaded, setLoaded] = useState<Record<string, [string, string][]>>({});
  useEffect(() => {
    svc.fields.forEach((f) => { if (f.load) f.load().then((o) => setLoaded((p) => ({ ...p, [f.name]: o }))).catch(() => {}); });
  }, [svc.key]);
  const withOpts = (f: Field) => (loaded[f.name] ? { ...f, options: loaded[f.name] } : f);
  // Fields shown for this trip (a cab's return date only on a round trip).
  const vis = svc.fields.filter((f) => !f.show || f.show(q)).map(withOpts);
  const places = vis.filter((f) => f.kind);
  const dates = vis.filter((f) => f.type === 'date');
  const times = vis.filter((f) => f.type === 'time');
  const tiles = vis.filter((f) => f.type === 'select' && f.tile);
  const roomsField = vis.find((f) => f.type === 'rooms');
  const dobsField = vis.find((f) => f.type === 'dobs');
  const stopsField = vis.find((f) => f.type === 'stops');
  // Insurance: the travellers count lives with the dates of birth.
  const paxFields = vis.filter((f) => (f.type === 'number' && !(dobsField && f.name === 'travellers')) || (f.type === 'select' && !f.tile));
  const tripField = svc.fields.find((f) => f.name === 'trip_type');
  const tripOpts: [string, string][] = tripField ? (tripField.options || TRIP_OPTS[svc.key] || TRIP_OPTS.bus) : [];
  const trip = String(q.trip_type || 'one_way');
  const round = trip === 'round_trip';
  const multi = svc.key === 'flight' && trip === 'multi_city';
  // The return date field of a round trip (flight, bus, cab).
  const retField = svc.fields.find((f) => f.name === 'return_date');
  const depField = dates[0];

  const set = (patch: Record<string, any>) => setQ((p) => {
    const n = { ...p, ...patch };
    // Keep an end date after its start date (check-out, trip end, return).
    const ds = svc.fields.filter((f) => f.type === 'date' && (!f.show || f.show(n)));
    if (ds.length === 2) {
      const [a, b] = ds.map((d) => d.name);
      // A hotel stay needs a night; a return or trip end may be the same day.
      const early = n[b] && (svc.key === 'hotel' ? n[b] <= n[a] : n[b] < n[a]);
      if (early) n[b] = svc.key === 'hotel' ? addDays(n[a], 1) : svc.key === 'insurance' ? addDays(n[a], 5) : '';
      else if (!n[b] && !ds[1].optional) n[b] = addDays(n[a], svc.key === 'hotel' ? 1 : 5);
    }
    return n;
  });
  // The next picker that still needs an answer, in card order (from, to, departure, return).
  const nextGap = (n: Record<string, any>) => {
    const f = svc.fields.filter((x) => (!x.show || x.show(n)) && x.kind).find((x) => !String(n[x.name] || '').trim());
    return f ? f.name : '';
  };
  const setTrip = (t: string) => {
    if (t === trip) return;
    if (t === 'multi_city') {
      // Start from the trip on the card: this flight, then on from where it lands.
      const legs = Array.isArray(q.legs) && q.legs.length >= 2 ? q.legs : [
        { origin: q.origin, destination: q.destination, departure_date: q.departure_date },
        { origin: q.destination, destination: '', departure_date: addDays(q.departure_date, 3) },
      ];
      setQ((p) => ({ ...p, trip_type: 'multi_city', legs, return_date: '' }));
      return;
    }
    // Only the mode changes; nothing opens unless From or To is still empty.
    const n = { ...q, trip_type: t, ...(t !== 'round_trip' ? { return_date: '' } : {}) };
    setQ(n);
    if (t === 'round_trip' || t === 'multi_stop') { const g = nextGap(n); if (g) setOpen(g); }
  };
  // After a pick, open the next empty picker so the card fills in order.
  const pickPlace = (name: string, v: string) => {
    const n = { ...q, [name]: v };
    set({ [name]: v });
    const g = nextGap(n);
    setOpen(g && g !== name ? g : '');
  };
  const pickDate = (f: Field, v: string) => {
    const patch: Record<string, any> = { [f.name]: v };
    // "+ Add return" in one way turns the search into a round trip.
    if (retField && f.name === 'return_date' && tripField && trip === 'one_way') patch.trip_type = 'round_trip';
    set(patch);
    // Round trip: the return calendar follows the departure.
    if (round && retField && f === depField && (!q.return_date || q.return_date < v)) { setOpen('return_date'); return; }
    setOpen('');
  };
  // Multi-city: 2 to 6 flights, each from, to and date (Saravanan, Dec 23 2026).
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
  // Cab multi-stop: places on the way, in order.
  const stops: string[] = stopsField ? (Array.isArray(q.stops) ? q.stops : []) : [];
  const setStop = (i: number, v: string) => setQ((p) => { const L = [...(p.stops || [])]; L[i] = v; return { ...p, stops: L }; });
  const dropStop = (i: number) => setQ((p) => ({ ...p, stops: (p.stops || []).filter((_: any, k: number) => k !== i) }));
  const dobCount = dobsField ? Math.max(1, +q.travellers || 1) : 0;
  const dobs = dobsField ? dobsOf(q, dobCount) : [];

  const go = () => {
    if (multi) {
      const k = legs.findIndex((l) => !l.origin || !l.destination);
      if (k >= 0) { setOpen(`leg-${k}-${legs[k].origin ? 'destination' : 'origin'}`); return; }
      // The card's own from/to/date follow the first flight, for recent searches and Edit.
      onSearch({ ...q, origin: legs[0].origin, destination: legs[0].destination, departure_date: legs[0].departure_date });
      return;
    }
    const g = nextGap(q);
    if (g) { setOpen(g); return; }
    if (round && retField && !q.return_date) { setOpen('return_date'); return; }
    if (stopsField && !stops.filter((x) => String(x || '').trim()).length) { setOpen(`stop-${stops.length}`); return; }
    if (dobsField && dobs.some((d) => !d)) { setOpen('dobs'); return; }
    onSearch({ ...q, ...(stopsField ? { stops: stops.filter((x) => String(x || '').trim()) } : {}) });
  };
  const swap = () => { const [a, b] = places.map((f) => f.name); setQ((p) => ({ ...p, [a]: p[b], [b]: p[a] })); };

  const paxSummary = () => {
    if (svc.key === 'flight') {
      const n = (+q.adults || 1) + (+q.children || 0) + (+q.infants || 0);
      const cls = paxFields.filter((f) => f.type === 'select' && f.name !== 'nearby').map((f) => (f.options || []).find(([v]) => v === q[f.name])?.[1]).filter(Boolean);
      return [`${n} Traveller${n > 1 ? 's' : ''}`, ...cls, ...(q.nearby === 'yes' ? ['Nearby airports'] : [])].join(' · ');
    }
    if (paxFields.some((f) => f.name === 'infants')) return mixLabel(q);
    const nums = paxFields.filter((f) => f.type === 'number').map((f) => { const n = +q[f.name] || 1, one = f.label.replace(/s$/, ''); return `${n} ${n > 1 ? one + 's' : one}`; });
    const sel = paxFields.filter((f) => f.type === 'select').map((f) => (f.options || []).find(([v]) => v === q[f.name])?.[1]).filter(Boolean);
    return [...nums, ...sel].join(' · ');
  };

  const placeTile = (f: Field, i: number) => {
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
          </>) : <Text style={[st.big, !v && { color: C.primary }]} numberOfLines={1}>{v || f.placeholder || 'Choose'}</Text>}
        </View>
      </Pressable>
    );
  };
  const stopRows = stopsField ? (
    <View style={[st.placeLine, { paddingHorizontal: 14, paddingVertical: 10, paddingRight: 64 }]} testID="stops">
      <Text style={T.tiny}>{stopsField.label}</Text>
      {stops.map((x, i) => (
        <View key={i} style={{ flexDirection: 'row', alignItems: 'center', marginTop: 6 }}>
          <Pressable onPress={() => setOpen(`stop-${i}`)} style={{ flex: 1 }} accessibilityRole="button" testID={`stop-${i}`}>
            <Text style={[st.big, { fontSize: 16 }, !x && { color: C.primary }]} numberOfLines={1}>{i + 1}. {x || 'Choose a stop'}</Text>
          </Pressable>
          <Pressable onPress={() => dropStop(i)} hitSlop={10} accessibilityRole="button" accessibilityLabel={`Remove stop ${i + 1}`} testID={`stop-${i}-remove`}><Ionicons name="close-circle" size={20} color={C.muted} /></Pressable>
        </View>
      ))}
      {stops.length < MAX_STOPS ? <Pressable onPress={() => setOpen(`stop-${stops.length}`)} accessibilityRole="button" testID="stop-add" style={{ marginTop: 6 }}><Text style={{ color: C.primary, fontWeight: '800' }}>+ Add a stop</Text></Pressable> : null}
    </View>
  ) : null;
  const dateTile = (f: Field) => {
    if (f.optional && !q[f.name]) {
      // One way: "+ Add return" turns on a round trip. Round trip: the return still to choose.
      const isRet = f.name === 'return_date';
      return (
        <Pressable key={f.name} testID={`f-${f.name}`} accessibilityRole="button" accessibilityLabel={round ? `Choose ${f.label.toLowerCase()} date` : `Add ${f.label.toLowerCase()} date`} onPress={() => setOpen(f.name)} style={({ pressed }) => [st.box, st.tile, !round && { borderStyle: 'dashed' }, round && { borderColor: C.primary }, pressed && { backgroundColor: C.hair }]}>
          <Text style={T.tiny}>{f.label}</Text>
          <Text style={[st.big, { color: C.primary, fontSize: 16, marginTop: 4 }]}>{round ? 'Select date' : `+ Add ${f.label.toLowerCase()}`}</Text>
          <Text style={st.sub}>{round ? 'Tap to choose' : isRet ? 'Book a round trip' : 'Optional'}</Text>
        </Pressable>
      );
    }
    const p = dateParts(q[f.name]);
    return (
      <Pressable key={f.name} testID={`f-${f.name}`} accessibilityRole="button" accessibilityLabel={`${f.label}, ${p.short}`} onPress={() => setOpen(f.name)} style={({ pressed }) => [st.box, st.tile, pressed && { backgroundColor: C.hair }]}>
        <Text style={T.tiny}>{f.label}</Text>
        <Text style={st.big}>{p.day}</Text>
        <Text style={st.sub}>{p.sub}</Text>
        {f.optional && tripField && svc.key !== 'cab' ? <Pressable onPress={() => setQ((x) => ({ ...x, [f.name]: '', trip_type: 'one_way' }))} hitSlop={10} accessibilityRole="button" accessibilityLabel={`Remove ${f.label.toLowerCase()} date`} testID={`f-${f.name}-clear`} style={st.clear}><Ionicons name="close" size={14} color={C.muted} /></Pressable> : null}
      </Pressable>
    );
  };
  const smallTile = (key: string, label: string, value: string, onPress: () => void, testID: string) => (
    <Pressable key={key} testID={testID} accessibilityRole="button" accessibilityLabel={`${label}: ${value}`} onPress={onPress} style={({ pressed }) => [st.box, st.tile, st.half, pressed && { backgroundColor: C.hair }]}>
      <Text style={T.tiny}>{label}</Text>
      <Text style={[st.big, { fontSize: 16 }]} numberOfLines={1}>{value}</Text>
    </Pressable>
  );

  return (
    <View>
      {tripField && tripOpts.length ? <View style={{ marginBottom: 12 }}><Segmented value={trip} options={tripOpts} onChange={setTrip} testID="trip-type" /></View> : null}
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
          {places.length === 2 && stopRows ? <>{placeTile(places[0], 0)}{stopRows}{placeTile(places[1], 1)}</> : places.map(placeTile)}
          {places.length === 2 && !stopRows ? (
            <Pressable onPress={swap} accessibilityRole="button" accessibilityLabel={`Swap ${places[0].label} and ${places[1].label}`} testID="swap" style={st.swap}>
              <Ionicons name="swap-vertical" size={20} color={C.primary} />
            </Pressable>
          ) : null}
        </View>
      ) : null}
      {!multi && dates.length ? <View style={{ flexDirection: 'row', gap: 10, marginTop: 10 }}>{dates.map(dateTile)}</View> : null}
      {!multi && times.length ? <View style={{ flexDirection: 'row', gap: 10, marginTop: 10 }}>{times.map((f) => smallTile(f.name, f.label, time12(q[f.name]) || 'Choose', () => setOpen(f.name), `f-${f.name}`))}</View> : null}
      {tiles.length ? (
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginTop: 10 }}>
          {tiles.map((f) => smallTile(f.name, f.label, (f.options || []).find(([v]) => v === String(q[f.name] ?? ''))?.[1] || 'Choose', () => setOpen(`opt-${f.name}`), `f-${f.name}`))}
        </View>
      ) : null}
      {roomsField ? (
        <Pressable testID="f-rooms" accessibilityRole="button" accessibilityLabel={roomsLabel(roomsOf(q))} onPress={() => setOpen('rooms')} style={({ pressed }) => [st.box, st.tile, { marginTop: 10, flexDirection: 'row', alignItems: 'center' }, pressed && { backgroundColor: C.hair }]}>
          <View style={{ flex: 1 }}>
            <Text style={T.tiny}>{roomsField.label}</Text>
            <Text style={[st.big, { fontSize: 17 }]} testID="pax-summary">{roomsLabel(roomsOf(q))}</Text>
            {roomsOf(q).some((r) => r.children) ? <Text style={st.sub} numberOfLines={1}>Child ages: {roomsOf(q).flatMap((r) => r.ages.slice(0, r.children)).map((a) => (a === 0 ? 'under 1' : a)).join(', ')}</Text> : null}
          </View>
          <Ionicons name="chevron-down" size={20} color={C.faint} />
        </Pressable>
      ) : null}
      {dobsField ? (
        <Pressable testID="f-dobs" accessibilityRole="button" onPress={() => setOpen('dobs')} style={({ pressed }) => [st.box, st.tile, { marginTop: 10, flexDirection: 'row', alignItems: 'center' }, dobs.some((d) => !d) && { borderColor: C.primary }, pressed && { backgroundColor: C.hair }]}>
          <View style={{ flex: 1 }}>
            <Text style={T.tiny}>Travellers & dates of birth</Text>
            <Text style={[st.big, { fontSize: 17 }]} testID="pax-summary">{dobCount} Traveller{dobCount > 1 ? 's' : ''}</Text>
            <Text style={[st.sub, dobs.some((d) => !d) && { color: C.primary, fontWeight: '700' }]} numberOfLines={1}>{dobs.some((d) => !d) ? 'Add each date of birth for the price' : dobs.map((d) => dateParts(d).day + ' ' + d.slice(0, 4)).join(', ')}</Text>
          </View>
          <Ionicons name="chevron-down" size={20} color={C.faint} />
        </Pressable>
      ) : null}
      {paxFields.length ? (
        <Pressable testID="f-pax" accessibilityRole="button" accessibilityLabel={paxSummary()} onPress={() => setOpen('pax')} style={({ pressed }) => [st.box, st.tile, { marginTop: 10, flexDirection: 'row', alignItems: 'center' }, pressed && { backgroundColor: C.hair }]}>
          <View style={{ flex: 1 }}>
            <Text style={T.tiny}>{svc.key === 'flight' ? 'Travellers & class' : paxFields.some((f) => f.name === 'infants') ? 'Travellers' : paxFields[0].label}</Text>
            <Text style={[st.big, { fontSize: 17 }]} testID={roomsField || dobsField ? 'pax-summary-2' : 'pax-summary'}>{paxSummary()}</Text>
          </View>
          <Ionicons name="chevron-down" size={20} color={C.faint} />
        </Pressable>
      ) : null}
      <Button title={ctaLabel(brand) || `Search ${svc.label.toLowerCase()}`} icon="search" onPress={go} testID="search-btn" style={{ marginTop: 16, ...ctaShape(brand) }} />

      {places.map((f, i) => f.kind === 'airport'
        ? <AirportSheet key={f.name} open={open === f.name} title={i === 0 ? 'Flying from' : 'Flying to'} onClose={() => setOpen('')} onPick={(v) => pickPlace(f.name, v)} testID={`f-${f.name}`} />
        : <PlaceSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name]} placeholder={f.placeholder} popular={placesFor(svc.key, places.length === 2 ? f.name : '')} listTitle={svc.key === 'visa' ? `All countries (${placesFor('visa', '').length})` : undefined} onClose={() => setOpen('')} onPick={(v) => pickPlace(f.name, v)} testID={`f-${f.name}`} />)}
      {stopsField ? Array.from({ length: Math.min(MAX_STOPS, stops.length + 1) }, (_, i) => (
        <PlaceSheet key={`stop-${i}`} open={open === `stop-${i}`} title={`Stop ${i + 1}`} value={stops[i] || ''} placeholder="Town or place on the way" popular={placesFor(svc.key, 'origin')} onClose={() => setOpen('')} onPick={(v) => { setStop(i, v); setOpen(''); }} testID={`stop-${i}`} />
      )) : null}
      {dates.map((f, i) => (
        <CalendarSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name] || (i === 1 ? addDays(q[dates[0].name], svc.key === 'flight' ? 2 : svc.key === 'cab' || svc.key === 'bus' ? 0 : 1) : '')}
          min={i === 1 ? addDays(q[dates[0].name], svc.key === 'cab' || svc.key === 'bus' ? 0 : 1) : undefined} onClose={() => setOpen('')} onPick={(v) => pickDate(f, v)} />
      ))}
      {times.map((f) => <TimeSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name]} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} />)}
      {tiles.map((f) => <OptionSheet key={f.name} open={open === `opt-${f.name}`} title={f.label} value={String(q[f.name] ?? '')} options={f.options || []} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} testID={`opt-${f.name}`} />)}
      {roomsField ? <RoomsSheet open={open === 'rooms'} value={roomsOf(q)} onClose={() => setOpen('')} onDone={(list) => { set({ room_list: list, rooms: list.length, guests: list.reduce((t, r) => t + r.adults + r.children, 0) }); setOpen(''); }} /> : null}
      {dobsField ? <DobsSheet open={open === 'dobs'} count={dobCount} max={svc.fields.find((f) => f.name === 'travellers')?.max || 9} dobs={dobs} onClose={() => setOpen('')} onDone={(n, d) => { set({ travellers: n, dobs: d }); setOpen(''); }} /> : null}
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
  half: { flexBasis: '46%', flexGrow: 1 },
  clear: { position: 'absolute', top: 10, right: 10, width: 24, height: 24, borderRadius: 12, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
});
