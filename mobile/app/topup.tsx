// Partners add money to their wallet: pay by bank transfer / UPI / cash
// deposit, then send the payment reference here. Staff check it and the
// money is added to the wallet (POST /offline-payments, the same request
// the partner portal's "Offline payment" page sends). Earlier requests and
// their status are listed below the form.
import React, { useCallback, useState } from 'react';
import { ScrollView, Text, View } from 'react-native';
import { router, useFocusEffect } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../src/api';
import { useApp } from '../src/store';
import { fmtDate, money } from '../src/money';
import { Button, Card, Choice, DateField, Empty, H2, Input, Muted, Skeleton, Tag } from '../src/components/ui';
import { C, elevate } from '../src/theme';

const MODES: [string, string][] = [['upi', 'UPI'], ['imps', 'IMPS'], ['neft', 'NEFT'], ['rtgs', 'RTGS'], ['netbanking', 'Net banking'], ['cash_deposit', 'Cash deposit'], ['other', 'Other']];
const MODE_LABEL = Object.fromEntries(MODES);
const QUICK = [10000, 25000, 50000, 100000];
const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 6e4).toISOString().slice(0, 10);
const TONE: Record<string, 'ok' | 'warn' | 'err'> = { approved: 'ok', pending: 'warn', rejected: 'err' };
const STATUS: Record<string, string> = { approved: 'Added to wallet', pending: 'Being checked', rejected: 'Rejected' };

export default function TopUp() {
  const { user, partner, toast } = useApp();
  const [amount, setAmount] = useState('');
  const [mode, setMode] = useState('upi');
  const [date, setDate] = useState(today());
  const [ref, setRef] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [list, setList] = useState<any[] | null>(null);

  const load = useCallback(async () => {
    if (!user) return;
    try { setList((await api('GET', '/offline-payments', { per_page: 10 })).data || []); } catch { setList([]); }
  }, [user?.id]);
  useFocusEffect(useCallback(() => { load(); }, [load]));

  if (!user || !partner) return <Empty icon="wallet-outline" title="Partner wallet" text="Sign in with your partner account to add money to your wallet."><Button title="Partner sign in" onPress={() => router.replace({ pathname: '/login', params: { who: 'partner' } })} /></Empty>;

  const submit = async () => {
    const amt = Number(String(amount).replace(/[^0-9.]/g, ''));
    if (!(amt > 0)) { toast('Enter the amount you paid.'); return; }
    if (!ref.trim()) { toast('Enter the UTR / transaction reference of your payment.'); return; }
    setBusy(true);
    try {
      await api('POST', '/offline-payments', { payment_mode: mode, amount: amt, transaction_date: date, transaction_ref_number: ref.trim(), remarks: note.trim() || undefined });
      toast(`Thanks! We are checking your ${money(amt)} payment. It is added to your wallet once confirmed.`);
      setAmount(''); setRef(''); setNote('');
      await load();
    } catch (e: any) { toast(e.message); }
    setBusy(false);
  };

  return (
    <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
      <Card>
        <H2>Add money to your wallet</H2>
        <Muted style={{ marginBottom: 14 }}>Pay to our bank account or UPI by bank transfer, then send the payment reference here. We check it and add the money to your wallet, usually within a few working hours.</Muted>
        <Input label="Amount paid (₹)" icon="cash-outline" value={amount} onChangeText={(v) => setAmount(v.replace(/[^0-9.]/g, ''))} keyboardType="decimal-pad" testID="tu-amount" />
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: -4, marginBottom: 14 }}>
          {QUICK.map((q) => (
            <Text key={q} onPress={() => setAmount(String(q))} testID={`tu-quick-${q}`} accessibilityRole="button"
              style={{ paddingHorizontal: 12, paddingVertical: 7, borderRadius: 16, borderWidth: 1, borderColor: C.line, color: C.ink, fontWeight: '600', fontSize: 13, overflow: 'hidden' }}>+ {money(q)}</Text>
          ))}
        </View>
        <Choice label="Paid by" value={mode} options={MODES} onChange={setMode} testID="tu-mode" />
        <DateField label="Payment date" value={date} onChange={setDate} max={today()} testID="tu-date" />
        <Input label={mode === 'cash_deposit' ? 'Deposit slip number' : 'UTR / transaction reference'} icon="document-text-outline" value={ref} onChangeText={setRef} autoCapitalize="characters" testID="tu-ref" />
        <Input label="Note (optional)" icon="chatbox-outline" value={note} onChangeText={setNote} testID="tu-note" />
        <Button title="Send for confirmation" icon="send" busy={busy} onPress={submit} testID="tu-submit" />
      </Card>

      <Text style={{ fontSize: 17, fontWeight: '700', color: C.ink, marginTop: 10, marginBottom: 10 }}>Your top-up requests</Text>
      {list === null ? <Skeleton h={64} r={14} /> : !list.length ? <Muted>No requests yet.</Muted> : (
        <View style={[{ backgroundColor: '#fff', borderRadius: 16, overflow: 'hidden' }, elevate(1)]}>
          {list.map((r, i) => (
            <View key={r.id} testID="tu-row" style={{ flexDirection: 'row', alignItems: 'center', gap: 12, padding: 14, borderTopWidth: i ? 1 : 0, borderTopColor: C.hair }}>
              <Ionicons name="swap-vertical" size={18} color={C.muted} />
              <View style={{ flex: 1 }}>
                <Text style={{ color: C.ink, fontWeight: '700' }}>{money(r.amount)} · {MODE_LABEL[r.payment_mode] || r.payment_mode}</Text>
                <Muted numberOfLines={2}>{r.transaction_ref_number} · {fmtDate(r.transaction_date)}{r.status === 'rejected' && r.rejection_reason ? ` · ${r.rejection_reason}` : ''}</Muted>
              </View>
              <Tag text={STATUS[r.status] || r.status} tone={TONE[r.status] || 'plain'} />
            </View>
          ))}
        </View>
      )}
    </ScrollView>
  );
}
