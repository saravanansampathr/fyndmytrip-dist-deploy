// "Passport has only one name" under each flight passenger (Dec 31 2026).
// The traveller picks which name is missing and types the one name; the first and
// last name are filled the way the airline of the flight wants (see ../singleName).
import React, { useEffect, useState } from 'react';
import { Pressable, Switch, Text, View } from 'react-native';
import * as sn from '../singleName';
import { Input, Muted } from './ui';
import { C } from '../theme';

type P = Record<string, string>;

export function SingleNameBox({ p, i, offer, onChange }: { p: P; i: number; offer: any; onChange: (patch: P) => void }) {
  const [rules, setRules] = useState<sn.NameRules | null>(null);
  useEffect(() => { let on = true; sn.loadRules().then((r) => { if (on) setRules(r); }); return () => { on = false; }; }, []);
  const legs = sn.legsOf(offer).map((l, k) => {
    const code = sn.airlineOf(l.segments);
    const rule = sn.ruleFor(rules, code);
    return { k, rule, name: rule.code !== '*' ? rule.airline : l.carrier_or_provider || code || 'This airline' };
  });
  const lead = legs[0] || { k: 0, rule: sn.FALLBACK, name: 'This airline' };
  const kase = (p.name_case || '') as sn.NameCase | '';
  const name = sn.clean(p.passport_name);

  // Fill the boxes for the first flight whenever the name, title, case or rules change.
  useEffect(() => {
    if (!kase || !name) return;
    const [f, l] = sn.fill(lead.rule, kase, name, p.title, p.first_name, p.last_name);
    const patch: P = {};
    if (f !== p.first_name) patch.first_name = f;
    if (l !== p.last_name) patch.last_name = l;
    if (Object.keys(patch).length) onChange(patch);
  }, [kase, name, p.title, rules]);

  const toggle = (on: boolean) => onChange(on
    ? { name_case: 'no_surname', passport_name: sn.clean(p.first_name || p.last_name) }
    : kase === 'no_first_name' ? { name_case: '', passport_name: '', first_name: '', last_name: name } : { name_case: '', passport_name: '', first_name: name, last_name: '' });
  const open = kase ? sn.openBox(lead.rule, kase) : null;
  const others = kase && name ? legs.slice(1).filter((o) => sn.fill(o.rule, kase, name, p.title, p.first_name, p.last_name).join('/') !== sn.fill(lead.rule, kase, name, p.title, p.first_name, p.last_name).join('/')) : [];

  return (
    <View style={{ marginTop: 6 }} testID={`p${i}-single`}>
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10 }}>
        <Switch value={!!kase} onValueChange={toggle} testID={`p${i}-single-toggle`} accessibilityLabel="Passport has only one name" />
        <Text style={{ flex: 1, color: C.text }}>Passport has only one name (no surname or no first name)</Text>
      </View>
      {kase ? (
        <View style={{ borderWidth: 1, borderColor: C.line, borderRadius: 10, padding: 10, marginTop: 8, gap: 8 }}>
          <View style={{ flexDirection: 'row', gap: 8, flexWrap: 'wrap' }} accessibilityRole="radiogroup">
            {([['no_surname', 'Only a given name'], ['no_first_name', 'Only a surname']] as [sn.NameCase, string][]).map(([k, label]) => (
              <Pressable key={k} onPress={() => onChange({ name_case: k, passport_name: name || sn.clean(k === 'no_surname' ? p.first_name : p.last_name) })} testID={`p${i}-single-${k}`}
                accessibilityRole="radio" accessibilityState={{ selected: kase === k }}
                style={{ paddingVertical: 6, paddingHorizontal: 12, borderRadius: 16, borderWidth: 1, borderColor: kase === k ? C.primary : C.line, backgroundColor: kase === k ? C.primarySoft : 'transparent' }}>
                <Text style={{ color: kase === k ? C.primaryDark : C.text }}>{label}</Text>
              </Pressable>
            ))}
          </View>
          <Input label="Name exactly as in the passport" value={p.passport_name || ''} onChangeText={(v) => onChange({ passport_name: v })} autoCapitalize="words" testID={`p${i}-single-name`} />
          {name ? (
            <Text style={{ fontSize: 12, color: C.muted }} testID={`p${i}-single-note`}>
              {`${lead.name} wants ${sn.describe(lead.rule, kase)}. `}
              {open ? `Type it in the ${open} name box above.` : `We fill it as First name ${p.first_name || '…'}, Last name ${p.last_name || '…'}.`}
            </Text>
          ) : null}
          {others.map((o) => { const [f, l] = sn.fill(o.rule, kase, name, p.title, p.first_name, p.last_name); return <Muted key={o.k} style={{ fontSize: 12 }}>{`${legs.length === 2 ? 'Return flight' : `Flight ${o.k + 1}`} (${o.name}) gets ${f} / ${l}. We send each airline its own format.`}</Muted>; })}
          {lead.rule.note ? <Muted style={{ fontSize: 12 }}>{lead.rule.note}</Muted> : null}
          {sn.toUae(offer) ? <Text style={{ fontSize: 12, color: '#92400e' }} testID={`p${i}-single-uae`}>The UAE refuses entry to visitors whose passport shows only one name, unless another name is printed elsewhere in the passport or on the UAE visa. Passengers only changing planes in the UAE are not affected. Please check before you book.</Text> : null}
        </View>
      ) : null}
    </View>
  );
}

/** Whether the first or last name box is filled for the traveller (read-only). */
export function lockedBox(p: P, offer: any, box: 'first' | 'last'): boolean {
  if (!p.name_case) return false;
  const rule = sn.ruleFor(sn.cachedRules(), sn.airlineOf(sn.legsOf(offer)[0]?.segments));
  return sn.openBox(rule, p.name_case as sn.NameCase) !== box;
}
