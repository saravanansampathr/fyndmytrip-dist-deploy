// Offers: every live promo code for this website, as coupon cards.
import React, { useCallback, useState } from 'react';
import { FlatList, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { useFocusEffect } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../../src/api';
import { fmtDate, money } from '../../src/money';
import { SERVICES } from '../../src/services';
import { offerTitle } from '../../src/inbox';
import { Empty, SkeletonCards, Tag } from '../../src/components/ui';
import { TabHeader } from '../../src/components/Header';
import { C, elevate } from '../../src/theme';

const MOD: Record<string, string> = { flight: 'flight', hotel: 'hotel', bus: 'bus', cab: 'cab', holiday: 'holiday', cruise: 'cruise', activity: 'activity', insurance: 'insurance', visa: 'visa' };

export default function Offers() {
  const [list, setList] = useState<any[] | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const load = useCallback(async () => { try { setList((await api('GET', '/coupons/active')).data || []); } catch { setList([]); } }, []);
  useFocusEffect(useCallback(() => { load(); }, [load]));

  return (
    <View style={{ flex: 1 }}>
      <TabHeader title="Offers" sub="Promo codes you can use today" />
      {!list ? <SkeletonCards n={3} /> : (
        <FlatList
          data={list}
          keyExtractor={(o) => o.code}
          contentContainerStyle={{ padding: 16, paddingBottom: 32 }}
          refreshControl={<RefreshControl refreshing={refreshing} tintColor={C.primary} colors={[C.primary]} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}
          ListEmptyComponent={<Empty icon="pricetags-outline" title="No offers right now" text="New deals appear here. Pull down to check again." />}
          renderItem={({ item: o }) => {
            const mods: string[] = Array.isArray(o.applicable_modules) && o.applicable_modules.length ? o.applicable_modules : [];
            return (
              <View style={[st.card, elevate(1)]} testID="offer-card">
                <View style={st.left}>
                  <Ionicons name="pricetag" size={22} color="#fff" />
                  <Text style={st.big}>{offerTitle(o)}</Text>
                </View>
                <View style={st.cut} />
                <View style={{ flex: 1, padding: 14 }}>
                  <Text style={{ fontSize: 12, color: C.muted, fontWeight: '600' }}>USE CODE</Text>
                  <Text style={st.code} selectable testID="offer-code">{o.code}</Text>
                  <Text style={{ color: C.text, fontSize: 13, marginTop: 4 }}>{Number(o.min_booking_amount) ? `On bookings over ${money(o.min_booking_amount)}` : 'No minimum booking'}</Text>
                  <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 8 }}>
                    {(mods.length ? mods : ['all']).slice(0, 4).map((m) => <Tag key={m} tone="plain" text={m === 'all' ? 'All bookings' : SERVICES[MOD[m]]?.label || m} />)}
                  </View>
                  <Text style={{ color: C.muted, fontSize: 12, marginTop: 8 }}>Valid till {fmtDate(String(o.valid_to || '').slice(0, 10))}{mods.includes('flight') || !mods.length ? ' · Apply on the flight payment page' : ''}</Text>
                </View>
              </View>
            );
          }}
        />
      )}
    </View>
  );
}

const st = StyleSheet.create({
  card: { flexDirection: 'row', backgroundColor: '#fff', borderRadius: 18, marginBottom: 12, overflow: 'hidden' },
  left: { width: 96, backgroundColor: C.primary, alignItems: 'center', justifyContent: 'center', padding: 10, gap: 6 },
  big: { color: '#fff', fontWeight: '800', fontSize: 17, textAlign: 'center' },
  cut: { width: 0, borderLeftWidth: 2, borderStyle: 'dashed', borderColor: C.line },
  code: { fontSize: 20, fontWeight: '800', color: C.ink, letterSpacing: 1.5, marginTop: 2 },
});
