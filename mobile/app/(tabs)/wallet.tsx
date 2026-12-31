// Wallet: balance (and credit for partners) with the statement of every
// credit and debit. Refunds from cancellations land here.
import React, { useCallback, useState } from 'react';
import { FlatList, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, useFocusEffect } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../../src/api';
import { useApp } from '../../src/store';
import { fmtDate, money } from '../../src/money';
import { Button, Empty, Skeleton } from '../../src/components/ui';
import { TabHeader } from '../../src/components/Header';
import { C, elevate, grad, shade } from '../../src/theme';
import { PointsSummary, isCustomer } from '../../src/components/Points';
import { InlineAuth } from '../../src/components/AuthForm';

// Ledger amounts are positive; entry_type ('credit' / 'debit') gives the sign.
const credit = (e: any) => String(e.entry_type).toLowerCase() === 'credit';
// Ledger remarks name a booking by its long internal reference (a UUID);
// show the booking ID people know (FMT…) instead.
const UUID = /\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/gi;
const REF_LABEL: Record<string, string> = { topup: 'Added to wallet', booking_payment: 'Paid for a booking', refund: 'Refund', cashback: 'Cashback' };
const ledgerLabel = (e: any, codes: Record<string, string> = {}) => {
  const base = String(e.remarks || REF_LABEL[e.reference_type] || (credit(e) ? 'Added to wallet' : 'Paid from wallet'));
  return base.replace(UUID, (u) => codes[u.toLowerCase()] || '').replace(/\s{2,}/g, ' ').replace(/_/g, ' ').trim().replace(/^./, (c) => c.toUpperCase());
};

export default function Wallet() {
  const { user, partner } = useApp();
  const [w, setW] = useState<any>(null);
  const [rows, setRows] = useState<any[] | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [codes, setCodes] = useState<Record<string, string>>({});
  const load = useCallback(async () => {
    if (!user) return;
    await Promise.all([
      api('GET', '/my-bookings', { per_page: 200 }).then((r) => setCodes(Object.fromEntries((r.data || []).map((b: any) => [String(b.booking_reference).toLowerCase(), b.booking_code])))).catch(() => {}),
      api('GET', '/wallet').then((r) => setW(r.data)).catch(() => setW(null)),
      api('GET', '/wallet/statement', { per_page: 50 }).then((r) => setRows(r.data || [])).catch(() => setRows([])),
    ]);
  }, [user?.id]);
  useFocusEffect(useCallback(() => { load(); }, [load]));

  if (!user) return (
    <View style={{ flex: 1 }}>
      <TabHeader title="Wallet" />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <InlineAuth note="Refunds and cashback are added to your wallet, and you can pay for bookings from it in one tap. Sign in to see it." testID="wallet-login" />
      </ScrollView>
    </View>
  );

  return (
    <View style={{ flex: 1 }}>
      <TabHeader title="Wallet" />
      <FlatList
        data={rows || []}
        keyExtractor={(e, i) => String(e.id || i)}
        contentContainerStyle={{ padding: 16, paddingBottom: 32 }}
        refreshControl={<RefreshControl refreshing={refreshing} tintColor={C.primary} colors={[C.primary]} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}
        ListHeaderComponent={(
          <View>
            <View style={[st.balance, elevate(2)]}>
              <Ionicons name="wallet" size={110} color="rgba(255,255,255,0.07)" style={{ position: 'absolute', right: -14, bottom: -18 }} />
              <Text style={st.bl}>{partner ? 'Available to book' : 'Wallet balance'}</Text>
              {w ? <Text style={st.bv} testID="wallet-balance">{money(partner ? (w.available_to_spend ?? w.balance) : (w.balance ?? 0))}</Text> : <Skeleton h={34} w={160} style={{ marginTop: 6, opacity: 0.3 }} />}
              {w && partner ? (
                <View style={{ flexDirection: 'row', marginTop: 16, gap: 18 }}>
                  <View><Text style={st.bl}>Cash</Text><Text style={st.bs}>{money(w.balance)}</Text></View>
                  <View><Text style={st.bl}>Credit available</Text><Text style={st.bs} testID="wallet-credit">{money(w.credit_available)}</Text></View>
                  {w.credit_next_due_at ? <View><Text style={st.bl}>Credit due</Text><Text style={st.bs}>{fmtDate(w.credit_next_due_at)}</Text></View> : null}
                </View>
              ) : <Text style={[st.bl, { marginTop: 10 }]}>Refunds from cancelled bookings are added here.</Text>}
            </View>
            {isCustomer(user) ? <PointsSummary key={user?.id} /> : null}
            {partner ? <Button kind="ghost" icon="add-circle-outline" title="Add money to wallet" onPress={() => router.push('/topup')} style={{ marginTop: 12 }} testID="wallet-topup" /> : null}
            <Text style={st.h}>Transactions</Text>
            {rows === null ? <Skeleton h={60} r={14} /> : null}
          </View>
        )}
        ListEmptyComponent={rows ? <Text style={{ color: C.muted, textAlign: 'center', marginTop: 20 }}>No wallet transactions yet.</Text> : undefined}
        renderItem={({ item: e, index }) => {
          const inc = credit(e);
          return (
            <View style={[st.row, index === 0 && { borderTopLeftRadius: 16, borderTopRightRadius: 16 }, index === (rows || []).length - 1 && { borderBottomLeftRadius: 16, borderBottomRightRadius: 16, borderBottomWidth: 0 }]} testID="wallet-row">
              <View style={[st.ic, { backgroundColor: inc ? C.okBg : C.bg }]}><Ionicons name={inc ? 'arrow-down' : 'arrow-up'} size={16} color={inc ? C.ok : C.muted} /></View>
              <View style={{ flex: 1 }}><Text style={{ color: C.ink, fontWeight: '600' }} numberOfLines={2}>{ledgerLabel(e, codes)}</Text><Text style={{ color: C.muted, fontSize: 12 }}>{fmtDate(String(e.created_at || '').slice(0, 10))}</Text></View>
              <Text style={{ fontWeight: '800', color: inc ? C.ok : C.ink }}>{inc ? '+' : '−'}{money(Math.abs(Number(e.amount)))}</Text>
            </View>
          );
        }}
      />
    </View>
  );
}

const st = StyleSheet.create({
  balance: { ...grad(shade(C.navy, 0.12), shade(C.navy, -0.45), 145), borderRadius: 24, padding: 20, overflow: 'hidden' },
  bl: { color: 'rgba(255,255,255,0.7)', fontSize: 13 },
  bv: { color: '#fff', fontSize: 34, fontWeight: '800', marginTop: 4, letterSpacing: -0.5 },
  bs: { color: '#fff', fontSize: 16, fontWeight: '700', marginTop: 2 },
  h: { fontSize: 17, fontWeight: '700', color: C.ink, marginTop: 22, marginBottom: 10 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#fff', padding: 14, borderBottomWidth: 1, borderBottomColor: C.hair },
  ic: { width: 34, height: 34, borderRadius: 17, alignItems: 'center', justifyContent: 'center' },
});
