// Search for one service: switch service in the strip, fill the search card,
// or tap a recent / popular search.
import React, { useCallback, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Stack, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { ORDER, POPULAR, SERVICES, defaults } from '../src/services';
import { flow, useApp } from '../src/store';
import { startSearch } from '../src/nav';
import { Recent, describe, loadRecent } from '../src/recent';
import { SearchForm } from '../src/components/SearchForm';
import { Card, SectionTitle } from '../src/components/ui';
import { C, SVC_COLOR } from '../src/theme';
import { MaterialCommunityIcons } from '@expo/vector-icons';
import { SVC_GLYPH } from '../src/components/ServiceIcon';

const HEAD: Record<string, string> = {
  flight: 'Fly anywhere, for less', hotel: 'Stays you will love', bus: 'Your seat, your journey', cab: 'Outstation cabs, door to door',
  holiday: 'Holidays, fully planned', cruise: 'Set sail', activity: 'Things to do', insurance: 'Travel protected', visa: 'Visas made simple',
};

export default function Search() {
  const { svc: p } = useLocalSearchParams<{ svc?: string }>();
  const { services, partner } = useApp();
  const order = services ? ORDER.filter((k) => services.includes(k)) : ORDER;
  const [key, setKey] = useState(p && Object.prototype.hasOwnProperty.call(SERVICES, p) ? p : order[0] || 'flight');
  const [recent, setRecent] = useState<Recent[]>([]);
  useFocusEffect(useCallback(() => { loadRecent().then(setRecent); }, []));
  const svc = SERVICES[key];
  const mine = recent.filter((r) => r.svc === key).slice(0, 4);
  const popular = (POPULAR[key] || []).map((pp) => {
    const q = { ...defaults(svc) };
    svc.fields.filter((f) => f.kind).forEach((f, i) => { if (pp[i]) q[f.name] = pp[i]; });
    return { label: pp.join(' → '), q };
  });

  return (
    <View style={{ flex: 1 }}>
      <Stack.Screen options={{ title: svc.label }} />
      <View style={st.strip}>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ paddingHorizontal: 12, gap: 4 }}>
          {order.map((k) => (
            <Pressable key={k} testID={`tab-svc-${k}`} accessibilityRole="tab" accessibilityState={{ selected: k === key }} onPress={() => setKey(k)} style={[st.tab, k === key && st.tabOn]}>
              <MaterialCommunityIcons name={SVC_GLYPH[k]} size={19} color={k === key ? C.primary : C.muted} />
              <Text style={[st.tabT, k === key && { color: C.primary }]}>{SERVICES[k].label}</Text>
            </Pressable>
          ))}
        </ScrollView>
      </View>
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <Text style={st.head}>{partner ? `Book ${svc.label.toLowerCase()} for a customer` : HEAD[key]}</Text>
        <Card>
          <SearchForm key={key} svc={svc} initial={flow.query[key]} onSearch={(q) => startSearch(key, q)} />
        </Card>
        {mine.length ? (<>
          <SectionTitle title="Your recent searches" />
          {mine.map((r, i) => { const d = describe(r); return (
            <Pressable key={i} onPress={() => startSearch(r.svc, r.q)} style={st.row} testID="search-recent">
              <Ionicons name="time-outline" size={18} color={C.muted} />
              <View style={{ flex: 1 }}><Text style={{ fontWeight: '600', color: C.ink }}>{d.title}</Text><Text style={{ fontSize: 12, color: C.muted }}>{d.sub}</Text></View>
              <Ionicons name="arrow-forward" size={18} color={C.faint} />
            </Pressable>
          ); })}
        </>) : null}
        <SectionTitle title="Popular searches" />
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
          {popular.map((pp) => (
            <Pressable key={pp.label} onPress={() => startSearch(key, pp.q)} style={st.pop} testID="search-popular">
              <MaterialCommunityIcons name={SVC_GLYPH[key]} size={15} color={SVC_COLOR[key]} /><Text style={{ color: C.ink, fontWeight: '600' }}>{pp.label}</Text>
            </Pressable>
          ))}
        </View>
      </ScrollView>
    </View>
  );
}

const st = StyleSheet.create({
  strip: { backgroundColor: '#fff', borderBottomWidth: 1, borderBottomColor: C.hair, paddingBottom: 6 },
  tab: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 12, paddingVertical: 9, borderRadius: 20 },
  tabOn: { backgroundColor: C.primaryTint },
  tabT: { fontSize: 14, fontWeight: '600', color: C.muted },
  head: { fontSize: 22, fontWeight: '800', color: C.ink, marginBottom: 12, letterSpacing: -0.3 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#fff', borderRadius: 14, padding: 14, marginBottom: 8 },
  pop: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#fff', borderRadius: 20, borderWidth: 1, borderColor: C.line, paddingHorizontal: 12, paddingVertical: 9 },
});
