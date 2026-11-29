// The search card for one service, built from its field list: big tappable
// place tiles with a swap button, date tiles that open a calendar sheet, and
// one travellers (and class) tile that opens a counter sheet.
import React, { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Service, defaults } from '../services';
import { AirportSheet, Button, airportCity } from './ui';
import { CalendarSheet, PaxSheet, PlaceSheet, addDays, dateParts } from './pickers';
import { placesFor } from '../recent';
import { C, T } from '../theme';

const ICON: Record<string, any> = { origin: 'airplane-outline', destination: 'location-outline' };

export function SearchForm({ svc, initial, onSearch }: { svc: Service; initial?: Record<string, any>; onSearch: (q: Record<string, any>) => void }) {
  const [q, setQ] = useState<Record<string, any>>(() => ({ ...defaults(svc), ...(initial || {}) }));
  const [open, setOpen] = useState<string>('');
  const places = svc.fields.filter((f) => f.kind);
  const dates = svc.fields.filter((f) => f.type === 'date');
  const paxFields = svc.fields.filter((f) => f.type === 'number' || f.type === 'select');
  const set = (patch: Record<string, any>) => setQ((p) => {
    const n = { ...p, ...patch };
    // Keep an end date after its start date (check-out, trip end).
    if (dates.length === 2) { const [a, b] = dates.map((d) => d.name); if (n[b] <= n[a]) n[b] = addDays(n[a], svc.key === 'hotel' ? 1 : 5); }
    return n;
  });
  const swap = () => { const [a, b] = places.map((f) => f.name); setQ((p) => ({ ...p, [a]: p[b], [b]: p[a] })); };

  const paxSummary = () => {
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
          const p = dateParts(q[f.name]);
          return (
            <Pressable key={f.name} testID={`f-${f.name}`} accessibilityRole="button" accessibilityLabel={`${f.label}, ${p.short}`} onPress={() => setOpen(f.name)} style={({ pressed }) => [st.box, st.tile, pressed && { backgroundColor: C.hair }]}>
              <Text style={T.tiny}>{f.label}</Text>
              <Text style={st.big}>{p.day}</Text>
              <Text style={st.sub}>{p.sub}</Text>
            </Pressable>
          );
        })}
      </View>
      {paxFields.length ? (
        <Pressable testID="f-pax" accessibilityRole="button" accessibilityLabel={paxSummary()} onPress={() => setOpen('pax')} style={({ pressed }) => [st.box, st.tile, { marginTop: 10, flexDirection: 'row', alignItems: 'center' }, pressed && { backgroundColor: C.hair }]}>
          <View style={{ flex: 1 }}>
            <Text style={T.tiny}>{svc.key === 'flight' ? 'Travellers & class' : svc.key === 'hotel' ? 'Rooms & guests' : paxFields[0].label}</Text>
            <Text style={[st.big, { fontSize: 17 }]} testID="pax-summary">{paxSummary()}</Text>
          </View>
          <Ionicons name="chevron-down" size={20} color={C.faint} />
        </Pressable>
      ) : null}
      <Button title={`Search ${svc.label.toLowerCase()}`} icon="search" onPress={() => onSearch(q)} testID="search-btn" style={{ marginTop: 16 }} />

      {places.map((f, i) => f.kind === 'airport'
        ? <AirportSheet key={f.name} open={open === f.name} title={i === 0 ? 'Flying from' : 'Flying to'} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} testID={`f-${f.name}`} />
        : <PlaceSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name]} placeholder={f.placeholder} popular={placesFor(svc.key, places.length === 2 ? f.name : '')} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} testID={`f-${f.name}`} />)}
      {dates.map((f, i) => (
        <CalendarSheet key={f.name} open={open === f.name} title={f.label} value={q[f.name]} min={i === 1 ? addDays(q[dates[0].name], 1) : undefined} onClose={() => setOpen('')} onPick={(v) => { set({ [f.name]: v }); setOpen(''); }} />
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
});
