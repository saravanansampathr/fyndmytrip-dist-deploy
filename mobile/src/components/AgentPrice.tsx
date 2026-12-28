// B2B partner's price to their customer, on the payment screen (Dec 28 2026;
// same rules as the website's fmt-agent-price.js). For partner logins only:
// FyndMyTrip price (what the partner pays) + the partner's markup (from their
// rules, editable for this booking) - a discount to their customer (from the
// markup only) = what the customer pays. It never changes what the partner pays.
import React, { useEffect, useState } from 'react';
import { TextInput, View, StyleSheet, Text } from 'react-native';
import { api } from '../api';
import { money } from '../money';
import { C } from '../theme';
import { Button, Card, H2, Muted, Row } from './ui';

export const AGENT_PRICE_ROLES = ['partner_admin', 'agent', 'sub_agent', 'api_user'];

export function AgentPrice({ bookingId, toast }: { bookingId: number | string; toast: (m: string) => void }) {
  const [p, setP] = useState<any>(null);
  const [markup, setMarkup] = useState('');
  const [discount, setDiscount] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');

  const take = (d: any) => {
    setP(d);
    setMarkup(String(Number(d.own_markup) || 0));
    setDiscount(Number(d.customer_discount) > 0 ? String(Number(d.customer_discount)) : '');
  };
  useEffect(() => { api('GET', `/bookings/${bookingId}/customer-price`).then((r: any) => take(r.data)).catch(() => setP(null)); }, [bookingId]);
  if (!p) return null;

  const m = markup === '' ? 0 : Number(markup), d = discount === '' ? 0 : Number(discount);
  const bad = !(m >= 0) || !(d >= 0) || d > m + 0.004;
  const customer = Number(p.platform_price) + (bad ? 0 : m - d);
  const src = p.own_markup_source === 'booking' ? 'set for this booking' : p.own_markup_source === 'rule' ? (p.own_markup_rule ? `from your rule ${p.own_markup_rule}` : 'from your markup rules') : 'no markup rule yet';

  async function save() {
    if (bad) { setErr('The discount comes out of your markup, so it can be at most the markup.'); return; }
    setBusy(true); setErr('');
    try {
      const body: Record<string, any> = { discount: d };
      if (m !== Number(p.own_markup)) body.amount = m;
      const r: any = await api('PUT', `/bookings/${bookingId}/customer-markup`, body);
      take(r.data); toast('Your customer price is saved');
    } catch (e: any) { setErr(e.message || 'That did not work. Please try again.'); }
    setBusy(false);
  }

  return (
    <Card testID="agent-price">
      <H2>Your price to your customer</H2>
      <Muted style={{ marginBottom: 8 }}>Only you see this. Your customer's ticket shows the discount, never your markup.</Muted>
      <Row label="FyndMyTrip price (you pay)" value={money(p.platform_price, p.currency)} />
      <View style={st.line}>
        <View style={{ flex: 1 }}><Text style={st.lbl}>Your markup</Text><Muted style={{ fontSize: 12 }}>{src}</Muted></View>
        <TextInput value={markup} onChangeText={setMarkup} keyboardType="decimal-pad" style={st.in} accessibilityLabel="Your markup" testID="agent-markup" />
      </View>
      <View style={st.line}>
        <View style={{ flex: 1 }}><Text style={st.lbl}>Discount to your customer</Text><Muted style={{ fontSize: 12 }}>taken from your markup</Muted></View>
        <TextInput value={discount} onChangeText={setDiscount} keyboardType="decimal-pad" placeholder="0" placeholderTextColor={C.faint} style={st.in} accessibilityLabel="Discount to your customer" testID="agent-discount" />
      </View>
      <Row label="Your customer pays" value={money(customer, p.currency)} bold testID="agent-customer-price" />
      <Row label="You earn" value={money(bad ? 0 : m - d, p.currency)} />
      {err ? <Text style={{ color: C.err, marginTop: 6 }}>{err}</Text> : null}
      <Button kind="soft" small title="Save customer price" onPress={save} busy={busy} style={{ marginTop: 10 }} testID="agent-price-save" />
    </Card>
  );
}

const st = StyleSheet.create({
  line: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 8, borderBottomWidth: StyleSheet.hairlineWidth, borderColor: '#e2e8f0' },
  lbl: { color: C.ink, fontWeight: '600' },
  in: { width: 110, minHeight: 42, borderWidth: 1, borderColor: '#cbd5e1', borderRadius: 10, paddingHorizontal: 10, textAlign: 'right', fontSize: 15, color: C.ink, backgroundColor: '#fff' },
});
