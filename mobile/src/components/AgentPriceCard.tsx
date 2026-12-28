// Partner checkout (Dec 27 web change, now in the app too): before paying, a
// travel agent or white-label partner can change their own markup on this
// booking and give the traveller a discount out of that markup. The
// traveller's ticket and invoice show the discount, never the markup.
// GET /bookings/{id}/customer-price, PUT /bookings/{id}/customer-markup.
import React, { useEffect, useState } from 'react';
import { View } from 'react-native';
import { api } from '../api';
import { useApp } from '../store';
import { money } from '../money';
import { Button, Card, H2, Input, Muted, Row } from './ui';

const SELLER_ROLES = ['agent', 'sub_agent', 'partner_admin', 'api_user'];

export function AgentPriceCard({ bookingId }: { bookingId: number | string }) {
  const { user, toast } = useApp();
  const [p, setP] = useState<any>(null);
  const [markup, setMarkup] = useState('');
  const [discount, setDiscount] = useState('');
  const [busy, setBusy] = useState(false);
  const seller = !!user && SELLER_ROLES.includes(String(user.role));

  const apply = (d: any) => { setP(d); setMarkup(String(Number(d.own_markup || 0))); setDiscount(Number(d.customer_discount || 0) ? String(Number(d.customer_discount)) : ''); };
  useEffect(() => {
    if (!seller || !bookingId) return;
    api('GET', `/bookings/${bookingId}/customer-price`).then((r) => apply(r.data)).catch(() => setP(null));
  }, [seller, bookingId]);
  if (!seller || !p) return null;

  const save = async () => {
    const m = Number(markup || 0);
    const d = Number(discount || 0);
    if (!(m >= 0) || !(d >= 0)) { toast('Enter amounts in rupees, 0 or more.'); return; }
    if (d > m) { toast(`The discount comes out of your markup, so it can be at most ${money(m, p.currency)}.`); return; }
    setBusy(true);
    try { const r = await api('PUT', `/bookings/${bookingId}/customer-markup`, { amount: m, discount: d }); apply(r.data); toast('Saved. The traveller sees the discount, never your markup.'); }
    catch (e: any) { toast(e.message); }
    setBusy(false);
  };

  return (
    <Card testID="agent-price">
      <H2>Your price to the traveller</H2>
      <Muted style={{ marginBottom: 10 }}>You pay us the booking price. Add your markup and, if you like, a discount from it. The traveller's ticket shows the discount, never your markup.</Muted>
      <Row label="Booking price (you pay)" value={money(p.platform_price, p.currency)} />
      <View style={{ flexDirection: 'row', gap: 10, marginTop: 8 }}>
        <View style={{ flex: 1 }}><Input label="Your markup (₹)" value={markup} onChangeText={(v) => setMarkup(v.replace(/[^0-9.]/g, ''))} keyboardType="decimal-pad" testID="agent-markup" /></View>
        <View style={{ flex: 1 }}><Input label="Discount (₹)" value={discount} onChangeText={(v) => setDiscount(v.replace(/[^0-9.]/g, ''))} keyboardType="decimal-pad" testID="agent-discount" /></View>
      </View>
      <Row label="Traveller pays" value={money(p.customer_price, p.currency)} bold testID="agent-customer-price" />
      <Button kind="ghost" title="Save price" busy={busy} onPress={save} style={{ marginTop: 10 }} testID="agent-price-save" />
    </Card>
  );
}
