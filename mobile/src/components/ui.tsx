// Shared building blocks: cards, buttons, form fields, tags, empty states.
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, Animated, Platform, Pressable, ScrollView, StyleSheet, Text, TextInput, TextStyle, View, ViewStyle } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { C, R, T, elevate } from '../theme';
import { fmtDate } from '../money';
import { DatePicker } from './DatePicker';
import { Sheet } from './Sheet';
import airports from '../data/airports.json';

export function Card({ children, style, testID, flat }: { children: React.ReactNode; style?: ViewStyle | ViewStyle[]; testID?: string; flat?: boolean }) {
  return <View testID={testID} style={[s.card, !flat && elevate(1), style as any]}>{children}</View>;
}

export function H1({ children, style }: { children: React.ReactNode; style?: TextStyle }) { return <Text accessibilityRole="header" style={[s.h1, style]}>{children}</Text>; }
export function H2({ children, style }: { children: React.ReactNode; style?: TextStyle }) { return <Text accessibilityRole="header" style={[s.h2, style]}>{children}</Text>; }
export function Muted({ children, style, numberOfLines }: { children: React.ReactNode; style?: TextStyle; numberOfLines?: number }) { return <Text numberOfLines={numberOfLines} style={[s.muted, style]}>{children}</Text>; }

export function Button({ title, onPress, kind = 'primary', busy, disabled, icon, testID, style, small }: {
  title: string; onPress?: () => void; kind?: 'primary' | 'ghost' | 'link' | 'danger' | 'soft' | 'dark'; busy?: boolean; disabled?: boolean; icon?: any; testID?: string; style?: ViewStyle; small?: boolean;
}) {
  const off = disabled || busy;
  const fg = kind === 'primary' || kind === 'danger' || kind === 'dark' ? '#fff' : kind === 'link' || kind === 'soft' ? C.primary : C.ink;
  return (
    <Pressable testID={testID} accessibilityRole="button" accessibilityLabel={title} accessibilityState={{ disabled: !!off, busy: !!busy }} disabled={off} onPress={onPress}
      android_ripple={kind === 'link' ? undefined : { color: 'rgba(0,0,0,0.08)' }}
      style={({ pressed }) => [s.btn, small && s.btnSmall, kind === 'primary' && s.btnPrimary, kind === 'dark' && s.btnDark, kind === 'ghost' && s.btnGhost, kind === 'soft' && s.btnSoft, kind === 'link' && s.btnLink, kind === 'danger' && s.btnDanger, off && { opacity: 0.55 }, pressed && { opacity: 0.85, transform: [{ scale: 0.99 }] }, style]}>
      {busy ? <ActivityIndicator color={fg} style={{ marginRight: 8 }} /> : icon ? <Ionicons name={icon} size={small ? 16 : 19} color={fg} style={{ marginRight: 8 }} /> : null}
      <Text style={[s.btnText, small && { fontSize: 14 }, { color: fg }]}>{title}</Text>
    </Pressable>
  );
}

export function Label({ children }: { children: React.ReactNode }) { return <Text style={s.label}>{children}</Text>; }

/** Text field with the label inside the box, like the phone's own forms. */
export function Input({ label, value, onChangeText, testID, icon, ...rest }: { label: string; value: string; onChangeText: (v: string) => void; testID?: string; icon?: any } & React.ComponentProps<typeof TextInput>) {
  const [focus, setFocus] = useState(false);
  // Password fields get an eye to show what was typed (typos are the most
  // common reason a sign-in fails on a phone keyboard).
  const secret = !!rest.secureTextEntry;
  const [shown, setShown] = useState(false);
  return (
    <View style={[s.field, s.inputBox, focus && s.inputFocus]}>
      {icon ? <Ionicons name={icon} size={18} color={focus ? C.primary : C.faint} style={{ marginRight: 10 }} /> : null}
      <View style={{ flex: 1 }}>
        <Text style={[s.inLabel, focus && { color: C.primary }]}>{label}</Text>
        <TextInput testID={testID} accessibilityLabel={label} value={value} onChangeText={onChangeText} placeholderTextColor={C.faint}
          onFocus={(e) => { setFocus(true); rest.onFocus?.(e); }} onBlur={(e) => { setFocus(false); rest.onBlur?.(e); }}
          style={s.inText} {...rest} secureTextEntry={secret && !shown} />
      </View>
      {secret ? (
        <Pressable onPress={() => setShown(!shown)} hitSlop={10} accessibilityRole="button" accessibilityLabel={shown ? 'Hide password' : 'Show password'} testID={testID ? `${testID}-eye` : undefined} style={{ paddingLeft: 10, paddingVertical: 6 }}>
          <Ionicons name={shown ? 'eye-off-outline' : 'eye-outline'} size={20} color={C.muted} />
        </Pressable>
      ) : null}
    </View>
  );
}

/** A small set of choices shown as tappable chips. */
export function Choice({ label, value, options, onChange, testID }: { label: string; value: string; options: [string, string][]; onChange: (v: string) => void; testID?: string }) {
  return (
    <View style={s.field} testID={testID}>
      {label ? <Label>{label}</Label> : null}
      <View style={s.chips}>
        {options.map(([v, l]) => (
          <Pressable key={v} accessibilityRole="radio" accessibilityState={{ checked: v === value }} testID={testID ? `${testID}-${v}` : undefined} onPress={() => onChange(v)} style={[s.chip, v === value && s.chipOn]}>
            {v === value ? <Ionicons name="checkmark" size={14} color={C.primary} style={{ marginRight: 4 }} /> : null}
            <Text style={[s.chipText, v === value && { color: C.primary, fontWeight: '700' }]}>{l}</Text>
          </Pressable>
        ))}
      </View>
    </View>
  );
}

/** Segmented control (two to four options), like iOS / Material tabs. */
export function Segmented({ value, options, onChange, testID, dark }: { value: string; options: [string, string][]; onChange: (v: string) => void; testID?: string; dark?: boolean }) {
  return (
    <View style={[s.seg, dark && { backgroundColor: 'rgba(255,255,255,0.14)' }]} testID={testID} accessibilityRole="tablist">
      {options.map(([v, l]) => (
        <Pressable key={v} accessibilityRole="tab" accessibilityState={{ selected: v === value }} testID={testID ? `${testID}-${v}` : undefined} onPress={() => onChange(v)} style={[s.segItem, v === value && [s.segOn, elevate(1)]]}>
          <Text style={[s.segText, dark && { color: '#e2e8f0' }, v === value && { color: dark ? C.navy : C.ink, fontWeight: '700' }]}>{l}</Text>
        </Pressable>
      ))}
    </View>
  );
}

export function Counter({ label, hint, value, onChange, min = 1, max = 9, testID }: { label: string; hint?: string; value: number; onChange: (v: number) => void; min?: number; max?: number; testID?: string }) {
  return (
    <View style={s.counterRow}>
      <View style={{ flex: 1 }}><Text style={T.h}>{label}</Text>{hint ? <Muted>{hint}</Muted> : null}</View>
      <View style={s.counter}>
        <Pressable accessibilityRole="button" accessibilityLabel={`Fewer ${label.toLowerCase()}`} testID={testID ? testID + '-minus' : undefined} disabled={value <= min} onPress={() => onChange(Math.max(min, value - 1))} style={[s.cBtn, value <= min && { opacity: 0.35 }]}><Ionicons name="remove" size={20} color={C.primary} /></Pressable>
        <Text style={s.cVal} testID={testID}>{value}</Text>
        <Pressable accessibilityRole="button" accessibilityLabel={`More ${label.toLowerCase()}`} testID={testID ? testID + '-plus' : undefined} disabled={value >= max} onPress={() => onChange(Math.min(max, value + 1))} style={[s.cBtn, value >= max && { opacity: 0.35 }]}><Ionicons name="add" size={20} color={C.primary} /></Pressable>
      </View>
    </View>
  );
}

/** Date of birth and other non-travel dates: the phone's own date picker. */
export function DateField({ label, value, onChange, testID, min, max }: { label: string; value: string; onChange: (v: string) => void; testID?: string; min?: string; max?: string }) {
  const [open, setOpen] = useState(false);
  if (Platform.OS === 'web') return <Input label={label} value={value} onChangeText={onChange} testID={testID} placeholder="YYYY-MM-DD" icon="calendar-outline" />;
  return (
    <View>
      <Pressable testID={testID} accessibilityRole="button" accessibilityLabel={`${label}, ${fmtDate(value)}`} onPress={() => setOpen(true)} style={[s.field, s.inputBox]}>
        <Ionicons name="calendar-outline" size={18} color={C.faint} style={{ marginRight: 10 }} />
        <View style={{ flex: 1 }}><Text style={s.inLabel}>{label}</Text><Text style={[s.inText, !value && { color: C.faint }]}>{value ? fmtDate(value) : 'Choose a date'}</Text></View>
      </Pressable>
      {open ? <DatePicker value={value} min={min} max={max} onClose={() => setOpen(false)} onChange={(v) => { setOpen(false); if (v) onChange(v); }} /> : null}
    </View>
  );
}

type Airport = [string, string, string, string];
export const AIRPORTS = airports as Airport[];
export const airportCity = (code: string) => AIRPORTS.find((a) => a[0] === String(code).toUpperCase());

/** Full-screen airport search: type a city or code, pick from the list. */
export function AirportSheet({ open, title, onClose, onPick, testID }: { open: boolean; title: string; onClose: () => void; onPick: (code: string) => void; testID?: string }) {
  const [q, setQ] = useState('');
  useEffect(() => { if (open) setQ(''); }, [open]);
  const list = useMemo(() => {
    const t = q.trim().toLowerCase();
    if (!t) return AIRPORTS.filter((a) => a[3] === 'India').slice(0, 40);
    const exact = AIRPORTS.filter((a) => a[0].toLowerCase() === t);
    const rest = AIRPORTS.filter((a) => a[0].toLowerCase() !== t && (a[1].toLowerCase().startsWith(t) || a[2].toLowerCase().includes(t) || a[3].toLowerCase().startsWith(t)));
    return [...exact, ...rest].slice(0, 50);
  }, [q]);
  return (
    <Sheet open={open} onClose={onClose} title={title} full>
      <View style={[s.searchBox]}>
        <Ionicons name="search" size={18} color={C.faint} />
        <TextInput testID={testID ? testID + '-search' : undefined} autoFocus value={q} onChangeText={setQ} placeholder="City, airport or code" placeholderTextColor={C.faint} style={s.searchInput} />
      </View>
      <Text style={[T.tiny, { marginHorizontal: 16, marginTop: 14, marginBottom: 4 }]}>{q ? 'Matching airports' : 'Popular in India'}</Text>
      <ScrollView keyboardShouldPersistTaps="handled">
        {list.map((a) => (
          <Pressable key={a[0]} testID={testID ? `${testID}-opt-${a[0]}` : undefined} onPress={() => onPick(a[0])} style={({ pressed }) => [s.apRow, pressed && { backgroundColor: C.hair }]}>
            <View style={s.apIcon}><Ionicons name="airplane" size={16} color={C.muted} /></View>
            <View style={{ flex: 1 }}><Text style={{ fontSize: 15, color: C.ink, fontWeight: '600' }}>{a[1]}, {a[3]}</Text><Text style={s.muted} numberOfLines={1}>{a[2]}</Text></View>
            <Text style={s.apCode}>{a[0]}</Text>
          </Pressable>
        ))}
        {!list.length ? <Text style={[s.muted, { padding: 16 }]}>No airport matches “{q}”.</Text> : null}
      </ScrollView>
    </Sheet>
  );
}

export function Row({ label, value, bold, testID, tone }: { label: string; value: string; bold?: boolean; testID?: string; tone?: 'ok' }) {
  return (
    <View style={[s.row, bold && { borderTopWidth: 1, borderTopColor: C.line, borderStyle: 'dashed', paddingTop: 12, marginTop: 6 }]}>
      <Text style={[s.rowL, bold && { fontWeight: '700', color: C.ink, fontSize: 15 }]}>{label}</Text>
      <Text testID={testID} style={[s.rowV, bold && { fontWeight: '800', fontSize: 18 }, tone === 'ok' && { color: C.ok }]}>{value}</Text>
    </View>
  );
}

export function Tag({ text, tone = 'ok', icon }: { text: string; tone?: 'ok' | 'warn' | 'err' | 'plain' | 'brand'; icon?: any }) {
  const bg = tone === 'ok' ? C.okBg : tone === 'warn' ? C.warnBg : tone === 'err' ? C.errBg : tone === 'brand' ? C.primarySoft : '#eef1f6';
  const fg = tone === 'ok' ? C.ok : tone === 'warn' ? C.warn : tone === 'err' ? C.err : tone === 'brand' ? C.primaryDark : C.muted;
  return <View style={[s.tag, { backgroundColor: bg }]}>{icon ? <Ionicons name={icon} size={11} color={fg} style={{ marginRight: 3 }} /> : null}<Text style={{ color: fg, fontSize: 11.5, fontWeight: '700' }}>{text}</Text></View>;
}

export function Empty({ icon = 'search', title, text, children }: { icon?: any; title: string; text?: string; children?: React.ReactNode }) {
  return (
    <View style={{ alignItems: 'center', padding: 32, gap: 8 }}>
      <View style={s.emptyIc}><Ionicons name={icon} size={34} color={C.primary} /></View>
      <Text style={[s.h2, { textAlign: 'center', marginTop: 6 }]}>{title}</Text>
      {text ? <Text style={[s.muted, { textAlign: 'center', fontSize: 14, lineHeight: 20 }]}>{text}</Text> : null}
      {children ? <View style={{ marginTop: 8, alignSelf: 'stretch' }}>{children}</View> : null}
    </View>
  );
}

/** Grey placeholder blocks that pulse while content loads. */
export function Skeleton({ h = 16, w = '100%', r = 8, style }: { h?: number; w?: number | string; r?: number; style?: ViewStyle }) {
  const a = useRef(new Animated.Value(0.5)).current;
  useEffect(() => {
    const loop = Animated.loop(Animated.sequence([Animated.timing(a, { toValue: 1, duration: 650, useNativeDriver: Platform.OS !== 'web' }), Animated.timing(a, { toValue: 0.5, duration: 650, useNativeDriver: Platform.OS !== 'web' })]));
    loop.start(); return () => loop.stop();
  }, [a]);
  return <Animated.View style={[{ height: h, width: w as any, borderRadius: r, backgroundColor: '#e5e9f0', opacity: a }, style]} />;
}

export function SkeletonCards({ n = 4, testID }: { n?: number; testID?: string }) {
  return (
    <View style={{ padding: 16, gap: 12 }} testID={testID} accessibilityLabel="Loading">
      {Array.from({ length: n }).map((_, i) => (
        <View key={i} style={[s.card, elevate(1), { gap: 10, marginBottom: 0 }]}>
          <View style={{ flexDirection: 'row', gap: 12 }}><Skeleton h={40} w={40} r={12} /><View style={{ flex: 1, gap: 8 }}><Skeleton w="60%" /><Skeleton w="35%" h={12} /></View><Skeleton w={70} h={20} /></View>
          <Skeleton h={12} w="80%" />
        </View>
      ))}
    </View>
  );
}

/** Booking progress: a slim bar with the step name, Review and book → Payment → Confirmed. */
export function Steps({ at }: { at: number }) {
  const names = ['Review and book', 'Payment', 'Confirmed'];
  return (
    <View style={s.steps} accessibilityLabel={`Step ${at + 1} of ${names.length}: ${names[at]}`}>
      <View style={{ flexDirection: 'row', gap: 4 }}>
        {names.map((n, i) => <View key={n} style={[s.stepBar, i <= at && { backgroundColor: C.primary }]} />)}
      </View>
      <View style={{ flexDirection: 'row', marginTop: 6 }}>
        {names.map((n, i) => <Text key={n} style={[s.stepText, i === at && { color: C.ink, fontWeight: '700' }, i < at && { color: C.primary }]}>{i < at ? '✓ ' : ''}{n}</Text>)}
      </View>
    </View>
  );
}

export function Trust() {
  return (
    <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 14, marginTop: 10, justifyContent: 'center' }}>
      {[['shield-checkmark', 'Secure payment'], ['flash', 'Instant confirmation'], ['headset', '24×7 support']].map(([i, t]) => (
        <View key={t} style={{ flexDirection: 'row', alignItems: 'center', gap: 4 }}><Ionicons name={i as any} size={13} color={C.ok} /><Text style={{ fontSize: 12, color: C.muted }}>{t}</Text></View>
      ))}
    </View>
  );
}

export function SectionTitle({ title, action, onAction, testID, style }: { title: string; action?: string; onAction?: () => void; testID?: string; style?: ViewStyle }) {
  return (
    <View style={[{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginTop: 20, marginBottom: 10 }, style]}>
      <Text accessibilityRole="header" style={T.h}>{title}</Text>
      {action ? <Pressable onPress={onAction} testID={testID} hitSlop={10}><Text style={{ color: C.primary, fontWeight: '700', fontSize: 14 }}>{action}</Text></Pressable> : null}
    </View>
  );
}

/** A tappable settings-style row: icon, title, optional detail and chevron. */
export function ListItem({ icon, title, detail, value, onPress, testID, danger, last, tint }: { icon?: any; title: string; detail?: string; value?: string; onPress?: () => void; testID?: string; danger?: boolean; last?: boolean; tint?: string }) {
  return (
    <Pressable testID={testID} onPress={onPress} disabled={!onPress} accessibilityRole={onPress ? 'button' : undefined} style={({ pressed }) => [s.li, !last && s.liLine, pressed && { backgroundColor: C.hair }]}>
      {icon ? <View style={[s.liIc, { backgroundColor: danger ? C.errBg : (tint ? tint + '1a' : C.primaryTint) }]}><Ionicons name={icon} size={18} color={danger ? C.err : tint || C.primary} /></View> : null}
      <View style={{ flex: 1 }}>
        <Text style={[{ fontSize: 15, color: danger ? C.err : C.ink, fontWeight: '600' }]}>{title}</Text>
        {detail ? <Text style={s.muted} numberOfLines={2}>{detail}</Text> : null}
      </View>
      {value ? <Text style={{ color: C.muted, fontSize: 14, marginRight: 4 }}>{value}</Text> : null}
      {onPress ? <Ionicons name="chevron-forward" size={18} color={C.faint} /> : null}
    </Pressable>
  );
}

/** Bar pinned to the bottom of a booking step: total on the left, action on the right. */
export function StickyBar({ label = 'Total', amount, note, children, testID }: { label?: string; amount?: string; note?: string; children: React.ReactNode; testID?: string }) {
  return (
    <View style={[s.foot, elevate(3)]} testID={testID}>
      {amount ? <View style={{ marginRight: 14 }}><Text style={s.muted}>{label}</Text><Text style={{ fontSize: 21, fontWeight: '800', color: C.ink }}>{amount}</Text>{note ? <Text style={[s.muted, { fontSize: 11 }]}>{note}</Text> : null}</View> : null}
      <View style={{ flex: 1 }}>{children}</View>
    </View>
  );
}

export const s = StyleSheet.create({
  card: { backgroundColor: C.card, borderRadius: R, padding: 16, marginBottom: 12 },
  h1: { ...T.title, marginBottom: 4 },
  h2: { ...T.h, marginBottom: 8 },
  muted: { color: C.muted, fontSize: 13, lineHeight: 18 },
  btn: { minHeight: 52, borderRadius: 14, paddingHorizontal: 18, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  btnSmall: { minHeight: 40, borderRadius: 12, paddingHorizontal: 14 },
  btnPrimary: { backgroundColor: C.primary },
  btnDark: { backgroundColor: C.navy },
  btnDanger: { backgroundColor: C.err },
  btnGhost: { backgroundColor: '#fff', borderWidth: 1.5, borderColor: C.line },
  btnSoft: { backgroundColor: C.primarySoft },
  btnLink: { minHeight: 36, paddingHorizontal: 4 },
  btnText: { fontSize: 16, fontWeight: '700', letterSpacing: 0.1 },
  field: { marginBottom: 12 },
  label: { fontSize: 13, color: C.muted, marginBottom: 8, fontWeight: '600' },
  inputBox: { flexDirection: 'row', alignItems: 'center', minHeight: 58, borderWidth: 1.5, borderColor: C.line, borderRadius: 14, paddingHorizontal: 14, paddingVertical: 6, backgroundColor: '#fff' },
  inputFocus: { borderColor: C.primary, backgroundColor: C.primaryTint },
  inLabel: { fontSize: 12, color: C.muted, fontWeight: '600' },
  inText: { fontSize: 16, color: C.ink, paddingVertical: 2, minHeight: 24, ...(Platform.OS === 'web' ? { outlineStyle: 'none' } as any : {}) },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  chip: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 14, paddingVertical: 9, borderRadius: 22, borderWidth: 1.5, borderColor: C.line, backgroundColor: '#fff' },
  chipOn: { backgroundColor: C.primaryTint, borderColor: C.primary },
  chipText: { fontSize: 14, color: C.ink, textTransform: 'capitalize' },
  seg: { flexDirection: 'row', backgroundColor: '#e9edf3', borderRadius: 12, padding: 3 },
  segItem: { flex: 1, alignItems: 'center', justifyContent: 'center', paddingVertical: 9, borderRadius: 10 },
  segOn: { backgroundColor: '#fff' },
  segText: { fontSize: 14, color: C.muted, fontWeight: '600' },
  counterRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12, borderBottomWidth: 1, borderBottomColor: C.hair },
  counter: { flexDirection: 'row', alignItems: 'center', gap: 4 },
  cBtn: { width: 38, height: 38, borderRadius: 19, borderWidth: 1.5, borderColor: C.primarySoft, alignItems: 'center', justifyContent: 'center', backgroundColor: C.primaryTint },
  cVal: { minWidth: 34, textAlign: 'center', fontSize: 18, fontWeight: '800', color: C.ink },
  searchBox: { flexDirection: 'row', alignItems: 'center', gap: 10, marginHorizontal: 16, paddingHorizontal: 14, minHeight: 50, borderRadius: 14, backgroundColor: C.bg },
  searchInput: { flex: 1, fontSize: 16, color: C.ink, minHeight: 44, ...(Platform.OS === 'web' ? { outlineStyle: 'none' } as any : {}) },
  apRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 16, paddingVertical: 12, borderBottomWidth: 1, borderBottomColor: C.hair },
  apIcon: { width: 34, height: 34, borderRadius: 17, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
  apCode: { fontWeight: '800', fontSize: 14, color: C.muted, backgroundColor: C.bg, paddingHorizontal: 8, paddingVertical: 4, borderRadius: 6, overflow: 'hidden' },
  row: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 6, gap: 12 },
  rowL: { color: C.muted, fontSize: 14, flexShrink: 1 },
  rowV: { color: C.ink, fontSize: 14, fontWeight: '600', textAlign: 'right' },
  tag: { flexDirection: 'row', alignItems: 'center', alignSelf: 'flex-start', paddingHorizontal: 8, paddingVertical: 3, borderRadius: 6 },
  emptyIc: { width: 76, height: 76, borderRadius: 38, backgroundColor: C.primaryTint, alignItems: 'center', justifyContent: 'center' },
  steps: { paddingHorizontal: 16, paddingTop: 10, paddingBottom: 10, backgroundColor: '#fff', borderBottomWidth: 1, borderBottomColor: C.hair },
  stepBar: { flex: 1, height: 4, borderRadius: 2, backgroundColor: '#e5e9f0' },
  stepText: { flex: 1, fontSize: 11, color: C.faint, textAlign: 'center' },
  li: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 13, paddingHorizontal: 14, backgroundColor: '#fff' },
  liLine: { borderBottomWidth: 1, borderBottomColor: C.hair },
  liIc: { width: 34, height: 34, borderRadius: 10, alignItems: 'center', justifyContent: 'center' },
  foot: { position: 'absolute', left: 0, right: 0, bottom: 0, flexDirection: 'row', alignItems: 'center', paddingHorizontal: 16, paddingTop: 12, paddingBottom: Platform.OS === 'ios' ? 30 : 14, backgroundColor: '#fff', borderTopLeftRadius: 20, borderTopRightRadius: 20 },
});
