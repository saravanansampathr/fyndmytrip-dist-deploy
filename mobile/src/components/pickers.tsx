// Search pickers shown as bottom sheets: a month calendar for travel dates,
// travellers & class, and a city / place search with popular picks.
import React, { useEffect, useMemo, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Sheet } from './Sheet';
import { Button, Counter, s as ui } from './ui';
import { C, T } from '../theme';

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const WD = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
export const toISO = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
export const fromISO = (v?: string) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(v || ''); return m ? new Date(+m[1], +m[2] - 1, +m[3]) : new Date(); };
export const addDays = (v: string, n: number) => { const d = fromISO(v); d.setDate(d.getDate() + n); return toISO(d); };
const DOW = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const DAY_NAME = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
/** "22 Nov" + "Sunday" for a date tile ("Sunday, 2027" when it is next year). */
export const dateParts = (v: string) => { const d = fromISO(v); const yr = d.getFullYear() !== new Date().getFullYear() ? `, ${d.getFullYear()}` : ''; return { day: `${d.getDate()} ${MON[d.getMonth()]}`, sub: `${DAY_NAME[d.getDay()]}${yr}`, short: `${DOW[d.getDay()]}, ${d.getDate()} ${MON[d.getMonth()]}` }; };

export function CalendarSheet({ open, title, value, min, onClose, onPick }: { open: boolean; title: string; value: string; min?: string; onClose: () => void; onPick: (v: string) => void }) {
  const today = toISO(new Date());
  const floor = min && min > today ? min : today;
  const [month, setMonth] = useState(() => { const d = fromISO(value || floor); return new Date(d.getFullYear(), d.getMonth(), 1); });
  useEffect(() => { if (open) { const d = fromISO(value || floor); setMonth(new Date(d.getFullYear(), d.getMonth(), 1)); } }, [open]);
  const cells = useMemo(() => {
    const first = month.getDay();
    const days = new Date(month.getFullYear(), month.getMonth() + 1, 0).getDate();
    return [...Array(first).fill(null), ...Array.from({ length: days }, (_, i) => toISO(new Date(month.getFullYear(), month.getMonth(), i + 1)))];
  }, [month]);
  const minMonth = fromISO(floor); const canPrev = month > new Date(minMonth.getFullYear(), minMonth.getMonth(), 1);
  const go = (n: number) => setMonth(new Date(month.getFullYear(), month.getMonth() + n, 1));
  return (
    <Sheet open={open} onClose={onClose} title={title} testID="cal">
      <View style={{ paddingHorizontal: 16 }}>
        <View style={st.calHead}>
          <Pressable onPress={() => go(-1)} disabled={!canPrev} hitSlop={10} accessibilityLabel="Previous month" testID="cal-prev" style={[st.calNav, !canPrev && { opacity: 0.3 }]}><Ionicons name="chevron-back" size={20} color={C.ink} /></Pressable>
          <Text style={[T.h, { flex: 1, textAlign: 'center' }]} testID="cal-month">{MONTHS[month.getMonth()]} {month.getFullYear()}</Text>
          <Pressable onPress={() => go(1)} hitSlop={10} accessibilityLabel="Next month" testID="cal-next" style={st.calNav}><Ionicons name="chevron-forward" size={20} color={C.ink} /></Pressable>
        </View>
        <View style={st.grid}>{WD.map((w, i) => <Text key={i} style={st.wd}>{w}</Text>)}</View>
        <View style={st.grid}>
          {cells.map((d, i) => {
            if (!d) return <View key={'e' + i} style={st.cell} />;
            const off = d < floor; const on = d === value; const isToday = d === today;
            return (
              <Pressable key={d} disabled={off} onPress={() => onPick(d)} testID={`cal-day-${d}`} accessibilityRole="button" accessibilityState={{ selected: on, disabled: off }} accessibilityLabel={dateParts(d).short} style={st.cell}>
                <View style={[st.dayIn, on && { backgroundColor: C.primary }, isToday && !on && { borderWidth: 1.5, borderColor: C.primary }]}>
                  <Text style={[st.dayT, off && { color: '#cbd2dc' }, on && { color: '#fff', fontWeight: '800' }]}>{+d.slice(8)}</Text>
                </View>
              </Pressable>
            );
          })}
        </View>
        <View style={{ flexDirection: 'row', gap: 8, marginTop: 8, marginBottom: 4 }}>
          {[['Today', today], ['Tomorrow', addDays(today, 1)], ['This weekend', (() => { const d = new Date(); d.setDate(d.getDate() + ((6 - d.getDay() + 7) % 7 || 7)); return toISO(d); })()]].filter(([, v]) => v >= floor).map(([l, v]) => (
            <Pressable key={l} onPress={() => onPick(v)} style={[ui.chip, { paddingVertical: 7 }]}><Text style={{ color: C.ink, fontSize: 13 }}>{l}</Text></Pressable>
          ))}
        </View>
      </View>
    </Sheet>
  );
}

export function PaxSheet({ open, svcKey, q, onClose, onDone, fields }: {
  open: boolean; svcKey: string; q: Record<string, any>; onClose: () => void; onDone: (patch: Record<string, any>) => void;
  fields: { name: string; label: string; min?: number; max?: number; type?: string; hint?: string; options?: [string, string][] }[];
}) {
  const [v, setV] = useState<Record<string, any>>({});
  useEffect(() => { if (open) setV(Object.fromEntries(fields.map((f) => [f.name, q[f.name]]))); }, [open]);
  const hints: Record<string, string> = { adults: '12 years and above', guests: 'Adults and children', rooms: '', passengers: '', travellers: '' };
  const num = (f: { name: string; min?: number }) => { const n = Number(v[f.name]); return Number.isFinite(n) && v[f.name] !== '' && v[f.name] != null ? n : (f.min ?? 1); };
  // Each lap infant needs an adult: fewer adults also lowers the infants.
  const change = (name: string, n: number) => setV((p) => { const next = { ...p, [name]: n }; if (name === 'adults' && 'infants' in p && +p.infants > n) next.infants = n; return next; });
  return (
    <Sheet open={open} onClose={onClose} title={svcKey === 'flight' ? 'Travellers & class' : svcKey === 'hotel' ? 'Rooms & guests' : svcKey === 'cruise' ? 'Your cruise' : 'Travellers'} testID="pax"
      footer={<Button title="Done" onPress={() => onDone(v)} testID="pax-done" />}>
      <ScrollView style={{ paddingHorizontal: 16 }}>
        {fields.filter((f) => f.type === 'number').map((f) => (
          <Counter key={f.name} label={f.label} hint={f.hint ?? hints[f.name]} value={num(f)} min={f.min} max={f.name === 'infants' ? Math.min(f.max ?? 9, num({ name: 'adults' })) : f.max} onChange={(n) => change(f.name, n)} testID={`f-${f.name}`} />
        ))}
        {fields.filter((f) => f.type === 'select').map((f) => (
          <View key={f.name} style={{ marginTop: 16 }}>
            <Text style={[T.h, { marginBottom: 10 }]}>{f.label}</Text>
            <View style={{ gap: 8, marginBottom: 12 }}>
              {(f.options || []).map(([ov, ol]) => (
                <Pressable key={ov} testID={`f-${f.name}-${ov}`} accessibilityRole="radio" accessibilityState={{ checked: v[f.name] === ov }} onPress={() => setV((p) => ({ ...p, [f.name]: ov }))} style={[st.opt, v[f.name] === ov && st.optOn]}>
                  <Text style={{ flex: 1, fontSize: 15, color: C.ink, fontWeight: v[f.name] === ov ? '700' : '500' }}>{ol}</Text>
                  <Ionicons name={v[f.name] === ov ? 'radio-button-on' : 'radio-button-off'} size={20} color={v[f.name] === ov ? C.primary : C.faint} />
                </Pressable>
              ))}
            </View>
          </View>
        ))}
        <View style={{ height: 8 }} />
      </ScrollView>
    </Sheet>
  );
}

export function PlaceSheet({ open, title, value, popular, onClose, onPick, testID, placeholder, listTitle }: {
  open: boolean; title: string; value: string; popular: string[]; onClose: () => void; onPick: (v: string) => void; testID?: string; placeholder?: string; listTitle?: string;
}) {
  const [q, setQ] = useState(value);
  useEffect(() => { if (open) setQ(''); }, [open]);
  const list = popular.filter((p) => !q || p.toLowerCase().includes(q.trim().toLowerCase()));
  const submit = () => { if (q.trim()) onPick(q.trim()); };
  return (
    <Sheet open={open} onClose={onClose} title={title} full>
      <View style={ui.searchBox}>
        <Ionicons name="search" size={18} color={C.faint} />
        <TextInput testID={testID ? testID + '-search' : undefined} autoFocus value={q} onChangeText={setQ} onSubmitEditing={submit} returnKeyType="done" placeholder={placeholder || 'Type a city'} placeholderTextColor={C.faint} style={ui.searchInput} />
      </View>
      <ScrollView keyboardShouldPersistTaps="handled" style={{ marginTop: 10 }}>
        {q.trim() && !popular.some((p) => p.toLowerCase() === q.trim().toLowerCase()) ? (
          <Pressable testID={testID ? testID + '-use' : undefined} onPress={submit} style={ui.apRow}>
            <View style={ui.apIcon}><Ionicons name="location" size={16} color={C.primary} /></View>
            <Text style={{ flex: 1, fontSize: 15, color: C.ink }}>Use “<Text style={{ fontWeight: '700' }}>{q.trim()}</Text>”</Text>
          </Pressable>
        ) : null}
        <Text style={[T.tiny, { marginHorizontal: 16, marginTop: 8, marginBottom: 4 }]}>{listTitle || 'Popular'}</Text>
        {list.map((p) => (
          <Pressable key={p} testID={testID ? `${testID}-opt-${p}` : undefined} onPress={() => onPick(p)} style={({ pressed }) => [ui.apRow, pressed && { backgroundColor: C.hair }]}>
            <View style={ui.apIcon}><Ionicons name="location-outline" size={16} color={C.muted} /></View>
            <Text style={{ flex: 1, fontSize: 15, color: C.ink, fontWeight: '600' }}>{p}</Text>
          </Pressable>
        ))}
      </ScrollView>
    </Sheet>
  );
}

const st = StyleSheet.create({
  calHead: { flexDirection: 'row', alignItems: 'center', marginBottom: 10 },
  calNav: { width: 36, height: 36, borderRadius: 18, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
  grid: { flexDirection: 'row', flexWrap: 'wrap' },
  wd: { width: `${100 / 7}%`, textAlign: 'center', fontSize: 12, color: C.muted, fontWeight: '700', marginBottom: 6 },
  cell: { width: `${100 / 7}%`, aspectRatio: 1, alignItems: 'center', justifyContent: 'center', maxHeight: 48 },
  dayIn: { width: 40, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center' },
  dayT: { fontSize: 15, color: C.ink, fontWeight: '500' },
  opt: { flexDirection: 'row', alignItems: 'center', padding: 14, borderRadius: 14, borderWidth: 1.5, borderColor: C.line },
  optOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
});
