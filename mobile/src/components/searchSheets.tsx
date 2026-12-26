// Search card pickers added Dec 25 2026 (Saravanan's list, laid out like
// MakeMyTrip): hotel rooms with adults, children and child ages; a pickup /
// return time; one choice from a list (cruise line, trip length...); and each
// insurance traveller's date of birth. Each opens as its own full screen
// (Sheet), like every other picker in the app.
import React, { useEffect, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Sheet } from './Sheet';
import { Button, Counter, DateField, Muted } from './ui';
import { C, T } from '../theme';
import { Room, ROOM_DEFAULT, roomsLabel } from '../services';
import { toISO } from './pickers';

const MAX_ROOMS = 9, MAX_ADULTS = 8, MAX_CHILDREN = 4;
const AGES = Array.from({ length: 18 }, (_, i) => i);
const ageLabel = (a: number) => (a === 0 ? 'Under 1' : `${a} yr${a > 1 ? 's' : ''}`);

/** Rooms & guests: per room adults and children, each child's age, add or remove rooms. */
export function RoomsSheet({ open, value, onClose, onDone }: { open: boolean; value: Room[]; onClose: () => void; onDone: (v: Room[]) => void }) {
  const [rooms, setRooms] = useState<Room[]>(value);
  const [ageFor, setAgeFor] = useState<[number, number] | null>(null);
  const [err, setErr] = useState('');
  useEffect(() => { if (open) { setRooms(value.map((r) => ({ ...r, ages: [...r.ages] }))); setErr(''); } }, [open]);
  const setRoom = (i: number, patch: Partial<Room>) => setRooms((rs) => rs.map((r, j) => {
    if (j !== i) return r;
    const n = { ...r, ...patch };
    // One age per child: a new child waits for an age (-1 = not chosen yet).
    n.ages = Array.from({ length: n.children }, (_, k) => (r.ages[k] ?? -1));
    return n;
  }));
  const done = () => {
    const missing = rooms.findIndex((r) => r.ages.slice(0, r.children).some((a) => a < 0));
    if (missing >= 0) { setErr(`Please choose the age of every child in room ${missing + 1}.`); return; }
    onDone(rooms);
  };
  return (
    <Sheet open={open} onClose={onClose} title="Rooms & guests" testID="rooms"
      footer={<View style={{ gap: 6 }}>{err ? <Text style={{ color: C.err, fontWeight: '600' }} testID="rooms-err">{err}</Text> : null}<Button title={`Done · ${roomsLabel(rooms)}`} onPress={done} testID="rooms-done" /></View>}>
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }}>
        {rooms.map((r, i) => (
          <View key={i} style={st.room} testID={`room-${i}`}>
            <View style={{ flexDirection: 'row', alignItems: 'center' }}>
              <Text style={[T.h, { flex: 1 }]}>Room {i + 1}</Text>
              {rooms.length > 1 ? <Pressable onPress={() => setRooms((rs) => rs.filter((_, j) => j !== i))} hitSlop={10} accessibilityRole="button" accessibilityLabel={`Remove room ${i + 1}`} testID={`room-${i}-remove`}><Text style={{ color: C.err, fontWeight: '700' }}>Remove</Text></Pressable> : null}
            </View>
            <Counter label="Adults" hint="12 years and above" value={r.adults} min={1} max={MAX_ADULTS} onChange={(n) => setRoom(i, { adults: n })} testID={`room-${i}-adults`} />
            <Counter label="Children" hint="0 to 17 years" value={r.children} min={0} max={MAX_CHILDREN} onChange={(n) => setRoom(i, { children: n })} testID={`room-${i}-children`} />
            {r.children ? (
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 4 }}>
                {r.ages.slice(0, r.children).map((a, k) => (
                  <Pressable key={k} onPress={() => setAgeFor([i, k])} testID={`room-${i}-age-${k}`} accessibilityRole="button" accessibilityLabel={`Child ${k + 1} age, ${a < 0 ? 'choose' : ageLabel(a)}`} style={[st.age, a < 0 && { borderColor: C.primary, borderStyle: 'dashed' }]}>
                    <Text style={T.tiny}>Child {k + 1} age</Text>
                    <Text style={{ fontSize: 15, fontWeight: '800', color: a < 0 ? C.primary : C.ink }}>{a < 0 ? 'Choose' : ageLabel(a)}</Text>
                  </Pressable>
                ))}
              </View>
            ) : null}
          </View>
        ))}
        {rooms.length < MAX_ROOMS ? (
          <Pressable onPress={() => setRooms((rs) => [...rs, { ...ROOM_DEFAULT, ages: [] }])} testID="room-add" accessibilityRole="button" style={({ pressed }) => [st.add, pressed && { backgroundColor: C.hair }]}>
            <Text style={{ color: C.primary, fontWeight: '800' }}>+ Add another room</Text>
          </Pressable>
        ) : <Muted>For more than {MAX_ROOMS} rooms, send us a group request.</Muted>}
      </ScrollView>
      <OptionSheet open={!!ageFor} title={ageFor ? `Room ${ageFor[0] + 1}: child ${ageFor[1] + 1} age` : ''} value={ageFor ? String(rooms[ageFor[0]]?.ages[ageFor[1]] ?? '') : ''}
        options={AGES.map((a) => [String(a), ageLabel(a)])} onClose={() => setAgeFor(null)} testID="age"
        onPick={(v) => { if (ageFor) { const [ri, ci] = ageFor; setRooms((rs) => rs.map((r, j) => (j === ri ? { ...r, ages: r.ages.map((x, k) => (k === ci ? +v : x)) } : r))); setErr(''); } setAgeFor(null); }} />
    </Sheet>
  );
}

/** One choice from a list, shown as a full screen of options. */
export function OptionSheet({ open, title, value, options, onClose, onPick, testID }: {
  open: boolean; title: string; value: string; options: [string, string][]; onClose: () => void; onPick: (v: string) => void; testID?: string;
}) {
  return (
    <Sheet open={open} onClose={onClose} title={title} testID={testID}>
      <ScrollView contentContainerStyle={{ padding: 16, gap: 8 }}>
        {options.map(([v, l]) => (
          <Pressable key={v || '_any'} onPress={() => onPick(v)} testID={testID ? `${testID}-${v || 'any'}` : undefined} accessibilityRole="radio" accessibilityState={{ checked: v === value }} style={[st.opt, v === value && st.optOn]}>
            <Text style={{ flex: 1, fontSize: 15, color: C.ink, fontWeight: v === value ? '700' : '500' }}>{l}</Text>
            <Ionicons name={v === value ? 'radio-button-on' : 'radio-button-off'} size={20} color={v === value ? C.primary : C.faint} />
          </Pressable>
        ))}
      </ScrollView>
    </Sheet>
  );
}

/** Pickup / return time in 15-minute steps, grouped by part of the day. */
export function TimeSheet({ open, title, value, onClose, onPick, min }: { open: boolean; title: string; value: string; onClose: () => void; onPick: (v: string) => void; min?: string }) {
  const slots = Array.from({ length: 96 }, (_, i) => `${String(Math.floor(i / 4)).padStart(2, '0')}:${String((i % 4) * 15).padStart(2, '0')}`).filter((t) => !min || t >= min);
  const parts: [string, (t: string) => boolean][] = [['Early morning', (t) => t < '06:00'], ['Morning', (t) => t >= '06:00' && t < '12:00'], ['Afternoon', (t) => t >= '12:00' && t < '17:00'], ['Evening', (t) => t >= '17:00' && t < '21:00'], ['Night', (t) => t >= '21:00']];
  const fmt = (hm: string) => { const [h, m] = hm.split(':').map(Number); return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`; };
  return (
    <Sheet open={open} onClose={onClose} title={title} testID="time">
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 30 }}>
        {parts.map(([label, test]) => {
          const list = slots.filter(test);
          if (!list.length) return null;
          return (
            <View key={label} style={{ marginBottom: 14 }}>
              <Text style={[T.tiny, { marginBottom: 8 }]}>{label}</Text>
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
                {list.map((t) => (
                  <Pressable key={t} onPress={() => onPick(t)} testID={`time-${t}`} accessibilityRole="button" accessibilityState={{ selected: t === value }} style={[st.slot, t === value && st.optOn]}>
                    <Text style={{ fontSize: 14, color: t === value ? C.primary : C.ink, fontWeight: t === value ? '800' : '600' }}>{fmt(t)}</Text>
                  </Pressable>
                ))}
              </View>
            </View>
          );
        })}
      </ScrollView>
    </Sheet>
  );
}

/** Insurance: how many travellers and each one's date of birth (the premium depends on age). */
export function DobsSheet({ open, count, max, dobs, onClose, onDone }: { open: boolean; count: number; max: number; dobs: string[]; onClose: () => void; onDone: (count: number, dobs: string[]) => void }) {
  const [n, setN] = useState(count);
  const [d, setD] = useState<string[]>(dobs);
  const [err, setErr] = useState('');
  useEffect(() => { if (open) { setN(count); setD(dobs); setErr(''); } }, [open]);
  const today = toISO(new Date());
  const done = () => {
    const list = Array.from({ length: n }, (_, i) => d[i] || '');
    const bad = list.findIndex((x) => !/^\d{4}-\d{2}-\d{2}$/.test(x) || x > today || x < '1900-01-02');
    if (bad >= 0) { setErr(`Please enter traveller ${bad + 1}'s date of birth. The premium depends on each traveller's age.`); return; }
    onDone(n, list);
  };
  return (
    <Sheet open={open} onClose={onClose} title="Travellers" testID="dobs"
      footer={<View style={{ gap: 6 }}>{err ? <Text style={{ color: C.err, fontWeight: '600' }} testID="dobs-err">{err}</Text> : null}<Button title="Done" onPress={done} testID="dobs-done" /></View>}>
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }}>
        <Counter label="Travellers" hint="Everyone on this policy" value={n} min={1} max={max} onChange={setN} testID="dobs-count" />
        <Muted style={{ marginTop: 8, marginBottom: 6 }}>The premium depends on each traveller's age, so we ask every date of birth.</Muted>
        {Array.from({ length: n }, (_, i) => (
          <View key={i} style={{ marginTop: 10 }}>
            <DateField label={`Traveller ${i + 1} date of birth`} value={d[i] || ''} max={today} min="1900-01-02" onChange={(v) => { setD((p) => { const x = [...p]; x[i] = v; return x; }); setErr(''); }} testID={`dob-${i}`} />
          </View>
        ))}
      </ScrollView>
    </Sheet>
  );
}

const st = StyleSheet.create({
  room: { borderWidth: 1.5, borderColor: C.line, borderRadius: 16, padding: 14, marginBottom: 12 },
  age: { borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 8, minWidth: 120 },
  add: { borderWidth: 1.5, borderColor: C.line, borderStyle: 'dashed', borderRadius: 16, padding: 14, alignItems: 'center' },
  opt: { flexDirection: 'row', alignItems: 'center', padding: 14, borderRadius: 14, borderWidth: 1.5, borderColor: C.line },
  optOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  slot: { borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 9, minWidth: 92, alignItems: 'center' },
});
