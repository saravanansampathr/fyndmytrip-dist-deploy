// Loyalty points: "Use my points" at payment, the earn line on the
// confirmation, and the points summary in the Wallet tab. Only signed-in
// customers have points (agents and B2B logins earn commission instead).
// Same API as the website: /loyalty, /loyalty/bookings/{id}.
import React, { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../api';
import { fmtDate, inr } from '../money';
import { Button, Card, H2, Muted } from './ui';
import { C } from '../theme';

const SVC: Record<string, string> = { flight: 'Flights', hotel: 'Hotels', bus: 'Buses', cab: 'Cabs', holiday: 'Holidays', insurance: 'Insurance', visa: 'Visas', cruise: 'Cruises', activity: 'Activities' };
const REASON: Record<string, string> = { earn: 'Earned', referral: 'Referral', adjust: 'Adjustment', checkout: 'Used on a booking', return: 'Returned', reverse: 'Taken back', redeem: 'Moved to wallet', expire: 'Expired' };
const n = (v: any) => Number(v || 0).toLocaleString('en-IN');

export function isCustomer(user: { role?: string } | null) { return !!user && user.role === 'customer'; }

export function whenText(e: any) {
  if (!e) return '';
  return e.when === 'booking_confirmed' ? 'once the booking is confirmed' : `after your trip${e.delay_days ? ` (${e.delay_days} day${e.delay_days === 1 ? '' : 's'} after you travel)` : ''}`;
}

/** At payment: use points on this held booking. onBooking gets the updated booking. */
export function PointsCard({ booking: b, onBooking, toast }: { booking: any; onBooking: (b: any) => void; toast: (m: string) => void }) {
  const [o, setO] = useState<any>(null);
  const [pts, setPts] = useState('');
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    let off = false;
    api('GET', `/loyalty/bookings/${b.id}`).then((r) => { if (off) return; setO(r.data); setPts(String(r.data.applied_points || r.data.max_points || '')); }).catch(() => setO(null));
    return () => { off = true; };
  }, [b.id, b.coupon_code]);
  if (!o || b.status !== 'held') return null;
  const earn = o.earn && o.earn.points > 0 ? o.earn : null;
  if (!o.available && !o.applied_points && !earn && !(o.balance > 0)) return null;
  const want = Math.max(0, Math.floor(Number(pts) || 0));
  const ok = want >= o.min_points && want <= o.max_points && want !== o.applied_points;

  async function apply(v: number) {
    setBusy(true);
    try {
      const r: any = v > 0 ? await api('PUT', `/loyalty/bookings/${b.id}`, { points: v }) : await api('DELETE', `/loyalty/bookings/${b.id}`);
      setO(r.loyalty); setPts(String(r.loyalty.applied_points || r.loyalty.max_points || ''));
      onBooking(r.data); toast(r.message);
    } catch (e: any) { toast(e.message); }
    setBusy(false);
  }

  return (
    <Card testID="points-card" style={{ backgroundColor: C.warnBg, borderColor: '#fcd34d' }}>
      <View style={st.head}>
        <Ionicons name="gift" size={18} color={C.warn} />
        <H2 style={{ marginBottom: 0, flex: 1 }}>Your points</H2>
        <Text style={st.bal} testID="points-balance">{n(o.balance)} pts</Text>
      </View>
      {o.applied_points > 0 ? (
        <View style={st.applied}>
          <Ionicons name="checkmark-circle" size={20} color={C.ok} />
          <Text style={{ flex: 1, color: C.ink, fontWeight: '700' }} testID="points-applied">{n(o.applied_points)} points used: {inr(Number(o.applied_amount))} off</Text>
          <Button kind="link" title="Remove" onPress={() => apply(0)} busy={busy} testID="points-remove" />
        </View>
      ) : null}
      {o.available ? (
        <View>
          <Muted>Use up to {n(o.max_points)} points ({inr(o.max_amount)}, up to {o.max_percent}% of this booking). Minimum {n(o.min_points)}. 1 point = {inr(o.point_value)}.</Muted>
          <View style={{ flexDirection: 'row', gap: 8, marginTop: 8, alignItems: 'center' }}>
            <TextInput value={pts} onChangeText={setPts} keyboardType="number-pad" style={st.input} accessibilityLabel="Points to use" testID="points-input" />
            <Button kind="soft" small title={o.applied_points ? 'Update' : `Use ${inr(want * Number(o.point_value || 0))}`} onPress={() => apply(want)} busy={busy} disabled={!ok} testID="points-apply" style={{ minHeight: 48 }} />
          </View>
          {want !== o.max_points ? <Pressable onPress={() => setPts(String(o.max_points))} hitSlop={8}><Text style={st.link}>Use the most</Text></Pressable> : null}
        </View>
      ) : !o.applied_points && o.reason ? <Muted>{o.reason}</Muted> : null}
      {earn ? <Text style={st.earn} testID="points-earn">You'll earn {n(earn.points)} points on this booking {whenText(earn)}{earn.campaign ? ` · ${earn.campaign} (${earn.multiplier}x)` : ''}.</Text> : null}
    </Card>
  );
}

/** Confirmation: points used and points on their way. */
export function PointsDone({ booking: b }: { booking: any }) {
  const used = Number(b.loyalty_points_used || 0);
  const e = b.loyalty_earn;
  if (!used && !(e && e.points > 0)) return null;
  return (
    <Card testID="done-points" style={{ backgroundColor: C.warnBg }}>
      {used > 0 ? <Text style={st.line}>🎁 {n(used)} points used: {inr(Number(b.loyalty_discount))} off.</Text> : null}
      {e && e.points > 0 ? <Text style={st.line}>🎁 You'll earn {n(e.points)} points {whenText(e)}.</Text> : null}
    </Card>
  );
}

/** Wallet tab: balance, on the way, expiring, rates, campaigns, history. */
export function PointsSummary() {
  const [l, setL] = useState<any>(null);
  const [all, setAll] = useState(false);
  useEffect(() => { api('GET', '/loyalty').then((r) => setL(r.data)).catch(() => setL(null)); }, []);
  if (!l || !l.enabled) return null;
  const hist = (l.history || []).slice(0, all ? 50 : 5);
  return (
    <Card testID="points-summary" style={{ marginTop: 14 }}>
      <View style={st.head}><Ionicons name="gift" size={18} color={C.warn} /><H2 style={{ marginBottom: 0, flex: 1 }}>Loyalty points</H2></View>
      <Text style={st.big} testID="points-total">{n(l.points)} points</Text>
      <Muted>Worth {inr(l.worth)} · use them at payment from {n(l.min_redeem_points)} points</Muted>
      {l.pending?.points > 0 ? <Text style={[st.line, { color: C.warn }]} testID="points-pending">+{n(l.pending.points)} on the way from {l.pending.bookings.length} booking{l.pending.bookings.length === 1 ? '' : 's'}</Text> : null}
      {l.expiring?.points > 0 ? <Text style={[st.line, { color: C.err }]}>{n(l.expiring.points)} expire from {fmtDate(l.expiring.first_date)}</Text> : null}
      {(l.campaigns || []).map((c: any, i: number) => <Text key={i} style={st.camp}>🎉 {c.name}: {c.multiplier}x points{(c.services || []).length ? ` on ${c.services.map((s: string) => SVC[s] || s).join(', ')}` : ''}{c.ends_on ? ` until ${fmtDate(c.ends_on)}` : ''}</Text>)}
      {(l.services || []).length ? (
        <View style={{ marginTop: 10 }}>
          {l.services.map((r: any) => (
            <View key={r.service} style={st.rate}>
              <Text style={{ flex: 1, color: C.ink }}>{SVC[r.service] || r.service}</Text>
              <Text style={{ color: C.text, fontSize: 13 }}>{r.points_per_100} per ₹100{r.max_redeem_percent > 0 ? ` · pay up to ${r.max_redeem_percent}%` : ''}</Text>
            </View>
          ))}
        </View>
      ) : null}
      <Muted style={{ marginTop: 8 }}>Points are added {l.earn_when === 'booking_confirmed' ? 'when your booking is confirmed' : 'after your trip'} and last {l.expiry_months} months.</Muted>
      {hist.length ? (
        <View style={{ marginTop: 10 }}>
          {hist.map((h: any, i: number) => (
            <View key={i} style={st.rate}>
              <View style={{ flex: 1 }}><Text style={{ color: C.ink }} numberOfLines={1}>{REASON[h.reason] || h.reason}</Text><Text style={{ color: C.muted, fontSize: 12 }} numberOfLines={1}>{fmtDate(String(h.created_at || '').slice(0, 10))}{h.note ? ` · ${h.note}` : ''}</Text></View>
              <Text style={{ fontWeight: '800', color: h.points > 0 ? C.ok : C.ink }}>{h.points > 0 ? '+' : '−'}{n(Math.abs(h.points))}</Text>
            </View>
          ))}
          {(l.history || []).length > 5 ? <Pressable onPress={() => setAll(!all)} hitSlop={8}><Text style={st.link}>{all ? 'Show less' : 'Show all'}</Text></Pressable> : null}
        </View>
      ) : null}
    </Card>
  );
}

const st = StyleSheet.create({
  head: { flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 8 },
  bal: { color: C.warn, fontWeight: '800' },
  applied: { flexDirection: 'row', alignItems: 'center', gap: 10, padding: 10, borderRadius: 12, backgroundColor: C.okBg, marginBottom: 8 },
  input: { width: 110, minHeight: 48, borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, fontSize: 15, color: C.ink, backgroundColor: '#fff' },
  link: { color: C.primary, fontWeight: '600', marginTop: 8 },
  earn: { color: C.warn, marginTop: 8, fontSize: 13 },
  line: { color: C.ink, marginTop: 4 },
  big: { fontSize: 28, fontWeight: '800', color: C.ink },
  camp: { marginTop: 8, padding: 8, borderRadius: 10, backgroundColor: C.warnBg, color: C.ink, fontSize: 13 },
  rate: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingVertical: 6, borderBottomWidth: 1, borderBottomColor: C.hair },
});
