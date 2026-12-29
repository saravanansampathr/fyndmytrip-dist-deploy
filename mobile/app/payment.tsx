// Pay for the held booking: UPI, cards, net banking, international card or
// the customer's wallet. Real payments go through the gateway the admin set
// (Razorpay in the app, or Stripe's hosted page); without keys the API uses
// its simulated payment, like the website.
import React, { useEffect, useRef, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../src/api';
import { SERVICES, serviceFor } from '../src/services';
import { flow, useApp } from '../src/store';
import { charging, fmtDate, fx, inr, money } from '../src/money';
import { fareRows } from '../src/fare';
import { Button, Card, Empty, H2, Muted, Row, SkeletonCards, StickyBar, Steps, Tag, Trust } from '../src/components/ui';
import { RazorpaySheet, RzpOptions } from '../src/components/RazorpaySheet';
import { PointsCard, isCustomer } from '../src/components/Points';
import { AgentPrice, AGENT_PRICE_ROLES } from '../src/components/AgentPrice';
import { C, elevate } from '../src/theme';
import { WEBSITE_URL } from '../src/config';
import { isPaymentPage } from '../src/safeOpen';

const METHODS: Record<string, [string, any, string]> = {
  upi: ['UPI', 'phone-portrait-outline', 'Google Pay, PhonePe, Paytm or any UPI app'],
  credit_card: ['Credit card', 'card-outline', 'Visa, Mastercard, RuPay, Amex'],
  debit_card: ['Debit card', 'card-outline', 'All major Indian banks'],
  netbanking: ['Net banking', 'business-outline', '50+ banks'],
  international_card: ['International card', 'globe-outline', 'Cards issued outside India'],
  fmt_wallet: ['Wallet', 'wallet-outline', 'Pay instantly from your account balance (and credit, for partners)'],
};
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

export default function Payment() {
  const { svc: key, id } = useLocalSearchParams<{ svc: string; id: string }>();
  const svc = serviceFor(key);
  const { user, partner, hasSession, toast } = useApp();
  const [b, setB] = useState<any>(null);
  const [err, setErr] = useState('');
  const [wallet, setWallet] = useState<any>(null);
  const [method, setMethod] = useState('');
  const [busy, setBusy] = useState(false);
  const [rzp, setRzp] = useState<RzpOptions | null>(null);
  const [code, setCode] = useState('');
  const [cBusy, setCBusy] = useState(false);
  const rzpDone = useRef<(r: any) => void>(() => {});
  // International card (Stripe): the extra card fee and the amount in the
  // customer's currency, shown before paying (GET /payments/quote).
  const [quote, setQuote] = useState<any>(null);
  const payBase = svc.payBase || (svc.base as string);
  // Payment charge on each method (when switched on) and bank / card / wallet offers (Dec 28).
  const [charges, setCharges] = useState<any>(null);
  const [offers, setOffers] = useState<any[]>([]);

  useEffect(() => {
    (async () => {
      if (!hasSession) { setErr('Your session has ended. Please start the booking again.'); return; }
      let loaded: any = null;
      try {
        const saved = flow.booking && String(flow.booking.booking.id) === String(id) ? flow.booking.booking : null;
        const bk = svc.base ? (await api('GET', `${svc.base}/${id}`)).data : saved; // packages and visas have no single-booking GET
        if (!bk) throw new Error('Please start the booking again.');
        if (bk.status !== 'held') { router.replace({ pathname: '/done', params: { svc: svc.key, id: String(id) } }); return; }
        setB(bk); loaded = bk;
      } catch (e: any) { setErr(e.message); }
      try { setCharges((await api('GET', `/payments/charges?booking_id=${Number(id)}`)).data); } catch { /* charges off */ }
      try { setOffers((await api('GET', `/payments/offers?booking_id=${Number(id)}`)).data || []); } catch { /* no offers */ }
      if (user) {
        try {
          const w = (await api('GET', '/wallet')).data;
          setWallet(w);
          // Agents pay from their wallet (and credit) almost every time:
          // choose it for them when it covers the booking.
          const need = Number(loaded?.total_amount || 0);
          if (partner && need > 0 && !loaded?.is_international && Number(w.available_to_spend ?? w.balance ?? 0) >= need) setMethod((m) => m || 'fmt_wallet');
        } catch { /* no wallet */ }
      }
    })();
  }, []);

  if (err) return <Empty icon="alert-circle" title="Booking not found" text={err}><Button title="Back to search" onPress={() => router.dismissTo('/')} /></Empty>;
  if (!b) return <SkeletonCards n={3} />;

  const total = Number(b.total_amount);
  const cardFee = method === 'international_card' && quote ? Number(quote.card_fee || 0) : 0;
  const chargeRow = (m: string) => (charges?.customer_pays && m !== 'fmt_wallet' && m !== 'international_card' ? charges.methods?.find((x: any) => x.method === m) : null);
  const chargeOf = (m: string) => Number(chargeRow(m)?.charge || 0);
  const payCharge = chargeOf(method);
  const payTotal = cardFee > 0 ? Number(quote.booking_total) : payCharge > 0 ? Number(chargeRow(method)?.booking_total || total + payCharge) : total;
  async function pick(m: string) {
    setMethod(m);
    setQuote(null);
    if (m !== 'international_card') return;
    try { setQuote((await api('GET', `/payments/quote?booking_id=${Number(id)}&method=${m}&currency=${encodeURIComponent(charging())}`)).data); }
    catch (e: any) { toast(e.message); }
  }
  // Partners can also spend their credit line.
  const bal = wallet ? Number((partner ? wallet.available_to_spend : null) ?? wallet.balance ?? 0) : 0;
  const methods = Object.keys(METHODS).filter((m) => m !== 'fmt_wallet' || (wallet && !b.is_international && bal >= total));
  const offer = flow.booking?.offer;

  // The payment window closed without success: the attempts go on the booking; the gateway's reason comes back.
  async function closed(txn: number, how: string, fallback: string): Promise<string> {
    try { return (await api('POST', `/payments/checkout/${Number(txn)}/closed`, { how })).data?.message || fallback; } catch { return fallback; }
  }

  async function gateway(): Promise<Record<string, any>> {
    const c = (await api('POST', '/payments/checkout', { booking_id: Number(id), method, currency: charging() })).data;
    if (c.mode === 'razorpay') {
      const r: any = await new Promise((ok) => { rzpDone.current = ok; setRzp(c); });
      setRzp(null);
      if (!r.ok) throw new Error(await closed(c.transaction_id, /cancelled/i.test(String(r.error || '')) ? 'dismissed' : 'failed', r.error || 'Payment was not completed.'));
      return { razorpay_payment_id: r.data.razorpay_payment_id, razorpay_order_id: r.data.razorpay_order_id, razorpay_signature: r.data.razorpay_signature, fmt_checked: true };
    }
    // Stripe, PayU, Cashfree and CCAvenue: the gateway's own page, then ask the API whether it was paid.
    if (c.mode === 'stripe' || c.mode === 'hosted') {
      // Only our API's hosted payment page or Stripe Checkout (never another address).
      if (!isPaymentPage(c.checkout_url)) throw new Error('This payment page address is not allowed. Please try again.');
      await WebBrowser.openBrowserAsync(c.checkout_url, { dismissButtonStyle: 'done' });
      // The page is closed (or the customer came back): ask the API, which
      // hears from Stripe's webhook, whether it was paid.
      for (let i = 0; i < 10; i++) {
        const s = (await api('GET', `/payments/checkout/${c.transaction_id}/status`)).data;
        if (s.paid) return { fmt_checked: true };
        await sleep(2000);
      }
      throw new Error(await closed(c.transaction_id, 'dismissed', 'Payment was not completed. Your booking is still on hold, so you can pay again.'));
    }
    return { fmt_checked: true }; // simulated: no gateway keys set
  }

  // Promo codes: flights take a code while the booking is on hold; the API
  // checks it and returns the new total.
  const canCoupon = svc.key === 'flight' && !!svc.base;
  async function applyCode() {
    if (!code.trim()) return;
    setCBusy(true);
    try { const r = await api('POST', `${svc.base}/${id}/coupon`, { code: code.trim().toUpperCase() }); setB(r.data); toast(`Code ${String(r.data.coupon_code || code).toUpperCase()} applied.`); setCode(''); }
    catch (e: any) { toast(e.message); }
    setCBusy(false);
  }
  async function removeCode() {
    setCBusy(true);
    try { const r = await api('DELETE', `${svc.base}/${id}/coupon`); setB(r.data); } catch (e: any) { toast(e.message); }
    setCBusy(false);
  }

  async function pay() {
    if (!method) { toast('Choose how you would like to pay.'); return; }
    if (method === 'international_card' && !quote) { toast('Getting the international card price…'); await pick(method); return; }
    setBusy(true);
    try {
      let r;
      if (method === 'fmt_wallet') r = await api('POST', `${payBase}/${id}/confirm`, { wallet_amount: total.toFixed(2) });
      else {
        r = await api('POST', `${payBase}/${id}/confirm`, { wallet_amount: 0 });
        if (r.requires_payment) { const paid = await gateway(); r = await api('POST', `${payBase}/${id}/pay`, { method, currency: charging(), ...paid }); }
      }
      flow.booking = { svc: svc.key, booking: r.data, offer };
      router.replace({ pathname: '/done', params: { svc: svc.key, id: String(id) } });
    } catch (e: any) { toast(e.message); setBusy(false); }
  }

  return (
    <View style={{ flex: 1 }}>
      <Steps at={1} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 130 }}>
        <Card testID="pay-summary">
          <H2>Booking summary</H2>
          <Text style={{ fontWeight: '700', color: C.ink, marginBottom: 6 }}>{offer ? svc.title(offer) : svc.label}</Text>
          <Row label="Booking ID" value={String(b.booking_code || b.booking_reference)} testID="pay-ref" />
          {b.travel_date_start ? <Row label="Travel date" value={fmtDate(b.travel_date_start)} /> : null}
          {b.passenger_count != null ? <Row label="Travellers" value={String(b.passenger_count)} /> : null}
          {fareRows(b, partner).map((r) => <Row key={r.label} label={r.label} value={(r.amount < 0 ? '−' : '') + money(Math.abs(r.amount), b.currency)} />)}
          {cardFee > 0 ? <Row label="International card fee" value={money(cardFee, b.currency)} testID="pay-card-fee" /> : null}
          <Row label="Total payable" value={money(payTotal, b.currency)} bold testID="pay-total" />
          {wallet ? <Muted style={{ marginTop: 6 }}>{partner ? 'Wallet and credit available' : 'Wallet balance'}: {money(bal)}</Muted> : null}
        </Card>
        {canCoupon ? (
          <Card testID="coupon">
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 10 }}><Ionicons name="pricetag" size={18} color={C.primary} /><H2 style={{ marginBottom: 0 }}>Offers & promo code</H2></View>
            {b.coupon_code ? (
              <View style={st.applied}>
                <Ionicons name="checkmark-circle" size={20} color={C.ok} />
                <View style={{ flex: 1 }}><Text style={{ fontWeight: '800', color: C.ink }} testID="coupon-applied">{b.coupon_code}</Text><Muted>You save {money(b.discount_amount, b.currency)}</Muted></View>
                <Button kind="link" title="Remove" onPress={removeCode} busy={cBusy} testID="coupon-remove" />
              </View>
            ) : (
              <View style={{ flexDirection: 'row', gap: 8 }}>
                <TextInput value={code} onChangeText={setCode} autoCapitalize="characters" placeholder="Enter promo code" placeholderTextColor={C.faint} style={st.code} testID="coupon-input" accessibilityLabel="Promo code" />
                <Button kind="soft" small title="Apply" onPress={applyCode} busy={cBusy} testID="coupon-apply" style={{ minHeight: 48 }} />
              </View>
            )}
          </Card>
        ) : null}
        {user && AGENT_PRICE_ROLES.includes(String(user.role)) ? <AgentPrice bookingId={b.id} toast={toast} /> : null}
        {isCustomer(user) ? <PointsCard booking={b} onBooking={(nb) => setB({ ...b, ...nb })} toast={toast} /> : null}
        <Card>
          <H2>Payment options</H2>
          {methods.map((m) => (
            <Pressable key={m} testID={`pm-${m}`} accessibilityRole="radio" accessibilityState={{ checked: method === m }} onPress={() => pick(m)} style={[st.pm, method === m && st.pmOn]}>
              <View style={[st.pmIc, method === m && { backgroundColor: C.primarySoft }]}><Ionicons name={METHODS[m][1]} size={20} color={method === m ? C.primary : C.navy} /></View>
              <View style={{ flex: 1 }}><View style={{ flexDirection: 'row', gap: 6, alignItems: 'center' }}><Text style={{ fontWeight: '700', color: C.ink, fontSize: 15 }}>{METHODS[m][0]}</Text>{m === 'fmt_wallet' || m === 'upi' ? <Tag text={m === 'upi' ? 'Fastest' : 'Instant'} tone="ok" /> : null}</View><Muted>{m === 'fmt_wallet' ? `${METHODS[m][2]} · ${money(bal)} available` : METHODS[m][2]}</Muted>{chargeRow(m) ? <Text testID={`pm-charge-${m}`} style={{ fontSize: 12, fontWeight: '600', color: chargeOf(m) > 0 ? '#9a3412' : '#15803d' }}>{chargeOf(m) > 0 ? `+ ${money(chargeOf(m), b.currency)} ${String(charges.label || 'payment charge').toLowerCase()}` : 'No extra charge'}</Text> : null}</View>
              <Ionicons name={method === m ? 'radio-button-on' : 'radio-button-off'} size={20} color={method === m ? C.primary : '#94a3b8'} />
            </Pressable>
          ))}
          {!user ? (
            <View style={{ flexDirection: 'row', gap: 6, alignItems: 'center', marginTop: 4 }}>
              <Ionicons name="wallet-outline" size={16} color={C.muted} />
              <Muted>Have an account? Sign in before booking to use your wallet balance.</Muted>
            </View>
          ) : null}
        </Card>
        <Text style={{ color: C.text, fontSize: 13, marginBottom: 12 }} testID="consent">
          By paying, you agree to the fare rules and our{' '}
          <Text style={{ color: C.primary }} onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/terms-and-conditions`)}>terms</Text>,{' '}
          <Text style={{ color: C.primary }} onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/cancellation-policy`)}>cancellation policy</Text> and{' '}
          <Text style={{ color: C.primary }} onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/privacy-policy`)}>privacy policy</Text>. Traveller names must match their ID.
        </Text>
        {offers.length ? (
          <Card>
            <H2>Offers for you</H2>
            {offers.slice(0, 6).map((o: any) => (
              <View key={o.id} testID={`offer-${o.id}`} style={{ paddingVertical: 6, borderTopWidth: 1, borderColor: C.line }}>
                <Text style={{ fontWeight: '700', color: C.ink }}>{o.title}{o.value_text ? `  ·  ${o.value_text}` : ''}</Text>
                {o.how ? <Muted>{o.how}</Muted> : null}
                {o.code ? <Text style={{ fontWeight: '700', color: C.primary }}>Code: {o.code}</Text> : null}
              </View>
            ))}
          </Card>
        ) : null}
        {charges?.test_server && ['test', 'simulated'].includes(String(charges.methods?.find((x: any) => x.method === method)?.mode)) ? (
          <View style={[st.feeBox, { backgroundColor: '#fffbeb', borderColor: '#fcd34d' }]} testID="test-pay-help">
            <Ionicons name="flask-outline" size={18} color="#92400e" />
            <Text style={{ flex: 1, color: '#78350f', fontSize: 12.5 }}>
              {charges.methods.find((x: any) => x.method === method)?.mode === 'test'
                ? 'Test payment, no real money. Card: 4100 2800 0000 1007 (Visa) or 5500 6700 0000 1002, any future expiry and CVV, then Success or Failure. UPI: success@razorpay or failure@razorpay. Net banking or wallet: any bank, then Success or Failure. Close the window to stop midway.'
                : 'Test site without gateway test keys: this method is paid at once without a payment window.'}
            </Text>
          </View>
        ) : null}
        {payCharge > 0 ? (
          <View style={st.feeBox} testID="pay-charge-note">
            <Ionicons name="card-outline" size={18} color="#9a3412" />
            <Text style={{ flex: 1, color: '#7c2d12', fontSize: 13 }}>
              {`${charges.label || 'Payment charge'} of ${money(payCharge, b.currency)} (incl. GST) is added for this method. UPI has no extra charge.`}{chargeRow(method)?.note ? ` ${chargeRow(method).note}` : ''}
            </Text>
          </View>
        ) : null}
        {method === 'international_card' && quote ? (
          <View style={st.feeBox} testID="card-fee-note">
            <Ionicons name="globe-outline" size={18} color="#9a3412" />
            <Text style={{ flex: 1, color: '#7c2d12', fontSize: 13 }}>
              {cardFee > 0 ? `An international card fee of ${inr(cardFee)} is added for cards issued outside India. ` : ''}
              {quote.charge_currency && quote.charge_currency !== quote.base_currency ? `Your card is charged ${quote.charge_currency} ${Number(quote.charge_amount).toFixed(2)}.` : ''}
              {quote.test_mode ? ' Test mode: no real money is taken.' : ''}
            </Text>
          </View>
        ) : null}
        {charging() !== fx.base ? <Muted style={{ marginTop: 8 }}>You are charged {money(payTotal, b.currency)} ({inr(payTotal)}) in {charging()} at today's rate.</Muted> : null}
        <Muted style={{ marginTop: 8 }}>Payments are processed securely by our payment partner. Your booking is held while you pay.</Muted>
        <Trust />
      </ScrollView>
      <StickyBar label="Total payable" amount={money(payTotal, b.currency)}>
        <Button title={method ? 'Pay now' : 'Choose a payment option'} icon="lock-closed" busy={busy} onPress={pay} testID="pay-btn" />
      </StickyBar>
      <RazorpaySheet opts={rzp} onDone={(r) => rzpDone.current(r)} />
    </View>
  );
}

const st = StyleSheet.create({
  pm: { flexDirection: 'row', alignItems: 'center', gap: 12, padding: 12, borderWidth: 1.5, borderColor: C.line, borderRadius: 14, marginBottom: 10, backgroundColor: '#fff' },
  pmOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  pmIc: { width: 40, height: 40, borderRadius: 12, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
  code: { flex: 1, minHeight: 48, borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 12, fontSize: 15, color: C.ink, letterSpacing: 1 },
  feeBox: { flexDirection: 'row', gap: 8, alignItems: 'flex-start', padding: 12, borderRadius: 12, backgroundColor: '#fff7ed', borderWidth: 1, borderColor: '#fed7aa', marginBottom: 8 },
  applied: { flexDirection: 'row', alignItems: 'center', gap: 10, padding: 12, borderRadius: 12, backgroundColor: C.okBg },
});
