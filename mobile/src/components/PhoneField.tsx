// Mobile number in two parts, as on the website (Saravanan, Dec 29): a
// country picker (flag, ISO code and dial code; India first) and then the
// number. The value stays one string, the dial code and the digits
// ("+919876543210"), the same as the website sends.
import React, { useEffect, useMemo, useState } from 'react';
import { FlatList, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { Sheet } from './Sheet';
import { C } from '../theme';
import CODES from '../data/country-codes.json';

export type Country = { name: string; iso2: string; dial_code: string; flag: string };
export const COUNTRIES = CODES as Country[];
const INDIA = COUNTRIES.find((c) => c.iso2 === 'IN') || COUNTRIES[0];
// Longest dial code first, so "+1264" (Anguilla) wins over "+1"; for "+1"
// itself the US comes before the other +1 countries.
const BY_LENGTH = [...COUNTRIES].sort((a, b) => b.dial_code.length - a.dial_code.length || (a.iso2 === 'US' ? -1 : b.iso2 === 'US' ? 1 : 0));

/** Splits a stored number into its country and the digits after the code. */
export function splitPhone(value: string, fallback: Country = INDIA): { country: Country; digits: string } {
  const v = String(value || '').replace(/[^\d+]/g, '');
  if (v.startsWith('+')) {
    const c = BY_LENGTH.find((x) => v.startsWith(x.dial_code));
    if (c) return { country: c, digits: v.slice(c.dial_code.length) };
  }
  // A bare 10-digit Indian number (older saved profiles).
  return { country: fallback, digits: v.replace(/\D/g, '') };
}

// Full international form with no spaces, e.g. +919876543210 (the same as the
// website); a leading 0 typed out of habit (098...) is the local trunk prefix
// and is dropped.
export const joinPhone = (c: Country, digits: string) => { const d = digits.replace(/\D/g, '').replace(/^0+/, ''); return d ? c.dial_code + d : ''; };

export function PhoneField({ label = 'Mobile number', value, onChange, testID = 'phone', optional }: {
  label?: string; value: string; onChange: (v: string) => void; testID?: string; optional?: boolean;
}) {
  const start = useMemo(() => splitPhone(value), []); // eslint-disable-line react-hooks/exhaustive-deps
  const [country, setCountry] = useState<Country>(start.country);
  const [digits, setDigits] = useState(start.digits);
  const [open, setOpen] = useState(false);
  // A value set from outside (a profile that loads later, a reset form).
  useEffect(() => {
    if ((value || '') === joinPhone(country, digits)) return;
    const sp = splitPhone(value, country); setCountry(sp.country); setDigits(sp.digits);
  }, [value]); // eslint-disable-line react-hooks/exhaustive-deps
  const [q, setQ] = useState('');
  const [focus, setFocus] = useState(false);
  const list = useMemo(() => {
    const t = q.trim().toLowerCase().replace(/^\+/, '');
    const all = t ? COUNTRIES.filter((c) => c.name.toLowerCase().includes(t) || c.iso2.toLowerCase() === t || c.dial_code.slice(1).startsWith(t)) : COUNTRIES;
    return [INDIA, ...all.filter((c) => c !== INDIA)].filter((c) => !t || all.includes(c));
  }, [q]);

  const pick = (c: Country) => { setCountry(c); setOpen(false); setQ(''); onChange(joinPhone(c, digits)); };
  const type = (v: string) => {
    // A whole number pasted with its code ("+44 20...") picks the country too.
    if (v.trim().startsWith('+')) { const sp = splitPhone(v.trim(), country); setCountry(sp.country); setDigits(sp.digits.slice(0, 15)); onChange(joinPhone(sp.country, sp.digits.slice(0, 15))); return; }
    const d = v.replace(/\D/g, '').slice(0, 15); setDigits(d); onChange(joinPhone(country, d));
  };

  return (
    <View style={st.field}>
      <View style={st.row}>
        <Pressable onPress={() => setOpen(true)} style={st.code} accessibilityRole="button" accessibilityLabel={`Country code ${country.name} ${country.dial_code}. Change`} testID={`${testID}-country`}>
          <Text style={st.inLabel}>Code</Text>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 4 }}>
            <Text style={{ fontSize: 16 }}>{country.flag}</Text>
            <Text style={st.codeText} testID={`${testID}-dial`}>{country.iso2} {country.dial_code}</Text>
            <Ionicons name="chevron-down" size={14} color={C.muted} />
          </View>
        </Pressable>
        <View style={[st.box, focus && st.focus]}>
          <Text style={[st.inLabel, focus && { color: C.primary }]}>{label}{optional ? ' (optional)' : ''}</Text>
          <TextInput value={digits} onChangeText={type} keyboardType="phone-pad" autoComplete="tel-national" textContentType="telephoneNumber"
            placeholder={country.iso2 === 'IN' ? '98765 43210' : 'Number'} placeholderTextColor={C.faint} accessibilityLabel={label}
            onFocus={() => setFocus(true)} onBlur={() => setFocus(false)} style={st.inText} testID={testID} maxLength={15} />
        </View>
      </View>
      <Sheet open={open} onClose={() => { setOpen(false); setQ(''); }} title="Country code" testID={`${testID}-sheet`}>
        <View style={{ paddingHorizontal: 16, paddingBottom: 8 }}>
          <TextInput value={q} onChangeText={setQ} placeholder="Search country or code" placeholderTextColor={C.faint} style={st.search} testID={`${testID}-search`} autoCorrect={false} />
        </View>
        <FlatList data={list} keyExtractor={(c) => c.iso2} keyboardShouldPersistTaps="handled" initialNumToRender={20}
          renderItem={({ item: c }) => (
            <Pressable onPress={() => pick(c)} style={st.opt} testID={`${testID}-opt-${c.iso2}`} accessibilityRole="radio" accessibilityState={{ checked: c === country }}>
              <Text style={{ fontSize: 20, width: 30 }}>{c.flag}</Text>
              <Text style={{ width: 34, fontWeight: '700', color: C.ink }}>{c.iso2}</Text>
              <Text style={{ flex: 1, color: C.text }} numberOfLines={1}>{c.name}</Text>
              <Text style={{ fontWeight: '700', color: C.ink }}>{c.dial_code}</Text>
            </Pressable>
          )} />
      </Sheet>
    </View>
  );
}

const st = StyleSheet.create({
  field: { marginBottom: 12 },
  row: { flexDirection: 'row', gap: 8 },
  code: { minHeight: 58, borderWidth: 1.5, borderColor: C.line, borderRadius: 14, paddingHorizontal: 10, paddingVertical: 6, backgroundColor: '#fff', justifyContent: 'center' },
  codeText: { fontSize: 15, color: C.ink, fontWeight: '700' },
  box: { flex: 1, minHeight: 58, borderWidth: 1.5, borderColor: C.line, borderRadius: 14, paddingHorizontal: 14, paddingVertical: 6, backgroundColor: '#fff', justifyContent: 'center' },
  focus: { borderColor: C.primary, backgroundColor: C.primaryTint },
  inLabel: { fontSize: 12, color: C.muted, fontWeight: '600' },
  inText: { fontSize: 16, color: C.ink, paddingVertical: 2, minHeight: 24 },
  search: { borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 10, fontSize: 16, color: C.ink },
  opt: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 16, paddingVertical: 12, borderBottomWidth: 1, borderBottomColor: C.hair },
});
