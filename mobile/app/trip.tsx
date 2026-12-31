// One trip from My Trips, laid out like an OTA "Manage trip" page: status
// and booking ID, flight itinerary with web check-in and flight status,
// travellers, payment, documents, refund tracker, change requests and help.
// The list row (flow.trips) shows at once; /my-bookings/{id}/manage fills in
// the rest. If that call fails the page still works from the list row.
import React, { useCallback, useEffect, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import * as WebBrowser from 'expo-web-browser';
import { api } from '../src/api';
import { MODULE_TO_SVC, SERVICES } from '../src/services';
import { flow, useApp } from '../src/store';
import { fmtDate, money } from '../src/money';
import { openDocument } from '../src/docs';
import { AgentPrice, AGENT_PRICE_ROLES } from '../src/components/AgentPrice';
import { statusText, statusTone } from '../src/status';
import { WEBSITE_URL } from '../src/config';
import { Button, Card, Choice, DateField, Empty, H1, H2, Input, ListItem, Muted, Row, Skeleton, Tag } from '../src/components/ui';
import { C, elevate } from '../src/theme';
import { ServiceIcon } from '../src/components/ServiceIcon';
import { today } from '../src/paxRules';
import { openWeb } from '../src/safeOpen';
import { openProfile } from '../src/nav';

const hm = (iso?: string | null) => (iso && /T\d\d:\d\d/.test(iso) ? iso.slice(11, 16) : '');
const when = (iso?: string | null) => (iso ? `${fmtDate(iso)} ${hm(iso)}`.trim() : '');
const TYPE_LABEL: Record<string, string> = { adult: 'Adult', child: 'Child', infant: 'Infant' };
const REQ_TONE: Record<string, 'ok' | 'warn' | 'err' | 'plain'> = { open: 'warn', in_progress: 'warn', resolved: 'ok', closed: 'plain' };
const REQ_TEXT: Record<string, string> = { open: 'Sent', in_progress: 'Being worked on', resolved: 'Done', closed: 'Closed' };

export default function Trip() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { toast, partner, user } = useApp();
  const [r, setR] = useState<any>(flow.trips[String(id)]);
  const [m, setM] = useState<any>(null); // manage data
  const [loading, setLoading] = useState(true);
  const [quote, setQuote] = useState<any>(null);
  const [reason, setReason] = useState('');
  // Where a cancellation refund goes: the wallet (instant) or back to the card / UPI paid with.
  const [refundTo, setRefundTo] = useState<'wallet' | 'source'>('wallet');
  const [busy, setBusy] = useState('');
  const [chg, setChg] = useState<{ type: string; details: string; new_date: string; traveller: string; corrected_name: string } | null>(null);

  const load = useCallback(async () => {
    if (!id) return;
    try {
      const d = (await api('GET', `/my-bookings/${id}/manage`)).data;
      setM(d);
      setR((cur: any) => ({ ...(cur || {}), ...d, travel_summary: cur?.travel_summary || d.travel }));
    } catch { /* older API or no access: the list row is enough */ }
    setLoading(false);
  }, [id]);
  useEffect(() => { load(); }, [load]);

  if (!r) return loading ? <View style={{ padding: 16 }}><Skeleton h={120} r={16} /><Skeleton h={200} r={16} style={{ marginTop: 12 }} /></View> : <Empty title="Trip not found" />;
  const svcKey = MODULE_TO_SVC[r.module] || 'flight';
  const svc = SERVICES[svcKey];
  const ref = r.booking_code || r.booking_reference;
  const ts = r.travel_summary || {};
  const flights: any[] = m?.flights || [];
  const travellers: any[] = m?.travellers || [];

  const doc = async (path: string, name: string, k: string) => {
    setBusy(k);
    try { await openDocument(path, name); } catch (e: any) { toast('Download failed: ' + e.message); }
    setBusy('');
  };
  const pay = () => {
    flow.booking = { svc: svcKey, booking: r };
    router.push({ pathname: '/payment', params: { svc: svcKey, id: String(r.id) } });
  };
  const askCancel = async () => {
    setBusy('quote');
    try { setQuote((await api('GET', `/my-bookings/${r.id}/cancellation-quote`)).data); } catch (e: any) { toast(e.message); }
    setBusy('');
  };
  const cancel = async () => {
    setBusy('cancel');
    try {
      const res = await api('POST', `/my-bookings/${r.id}/cancel`, { reason: reason || undefined, refund_to: refundTo });
      toast(res.message || 'Your booking has been cancelled.');
      const next = { ...r, status: res.data?.status || 'cancelled', can_cancel: false, pay_path: null };
      flow.trips[r.id] = next; setR(next); setQuote(null);
      load();
    } catch (e: any) { toast(e.message); }
    setBusy('');
  };
  const sendChange = async () => {
    if (!chg) return;
    if (chg.details.trim().length < 5) { toast('Please tell us a little more (at least 5 characters).'); return; }
    if (chg.type === 'date_change' && !chg.new_date) { toast('Please pick the new date you want.'); return; }
    if (chg.type === 'name_correction' && !chg.corrected_name.trim()) { toast('Please type the correct name.'); return; }
    setBusy('chg');
    try {
      const body: Record<string, string> = { type: chg.type, details: chg.details.trim() };
      if (chg.type === 'date_change') body.new_date = chg.new_date;
      if (chg.traveller) body.traveller = chg.traveller;
      if (chg.type === 'name_correction') body.corrected_name = chg.corrected_name.trim();
      const res = await api('POST', `/my-bookings/${r.id}/change-requests`, body);
      toast(res.message || 'Request sent.');
      setChg(null);
      setM((x: any) => (x ? { ...x, requests: [res.data, ...(x.requests || [])] } : x));
    } catch (e: any) { toast(e.message); }
    setBusy('');
  };
  const travelLine = r.travel_date_start ? fmtDate(r.travel_date_start) + (r.travel_date_end && r.travel_date_end !== r.travel_date_start ? ' – ' + fmtDate(r.travel_date_end) : '') : '';

  return (
    <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }} refreshControl={<RefreshControl refreshing={false} onRefresh={load} />}>
      <Card>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 10 }}>
          <ServiceIcon svc={svcKey} size={44} variant="soft" />
          <View style={{ flex: 1 }}><Muted>{svc?.label}{travelLine ? ` · ${travelLine}` : ''}</Muted><Tag text={statusText(r.status)} tone={statusTone(r.status)} /></View>
        </View>
        <H1>{r.summary}</H1>
        <Pressable accessibilityRole="text" style={st.refBox}>
          <Muted style={{ fontSize: 12 }}>Booking ID</Muted>
          <Text style={{ fontWeight: '800', color: C.ink, fontSize: 16, letterSpacing: 0.5 }} selectable testID="trip-ref">{String(ref)}</Text>
        </Pressable>
      </Card>

      {r.pay_path ? <Button title={`Pay ${money(r.total_amount, r.currency)} now`} icon="lock-closed" onPress={pay} testID="trip-pay" style={{ marginBottom: 12 }} /> : null}

      {flights.length ? (
        <Card testID="trip-flights">
          <H2>Flight itinerary</H2>
          {flights.map((f, i) => (
            <View key={i} style={[st.seg, i > 0 && { borderTopWidth: 1, borderTopColor: C.line }]} testID="trip-seg">
              <Muted style={{ fontSize: 12 }}>{[f.airline, f.flight_number].filter(Boolean).join(' · ')}{f.departure_at ? ` · ${fmtDate(f.departure_at)}` : ''}</Muted>
              <View style={{ flexDirection: 'row', alignItems: 'center', marginTop: 4 }}>
                <View style={{ flex: 1 }}><Text style={st.time}>{hm(f.departure_at)}</Text><Text style={st.code}>{f.origin}</Text></View>
                <Ionicons name="airplane" size={18} color={C.primary} />
                <View style={{ flex: 1, alignItems: 'flex-end' }}><Text style={st.time}>{hm(f.arrival_at)}</Text><Text style={st.code}>{f.destination}</Text></View>
              </View>
              <View style={{ flexDirection: 'row', gap: 8, marginTop: 10, flexWrap: 'wrap' }}>
                {f.checkin_state === 'open' && f.checkin_url ? <Button small title="Web check-in" icon="checkmark-done-outline" onPress={() => openWeb(f.checkin_url)} testID="trip-checkin" /> : null}
                {f.checkin_state === 'not_open' ? <Tag tone="plain" icon="time-outline" text={`Check-in opens ${when(f.checkin_opens_at)}`} /> : null}
                {f.checkin_state === 'closed' ? <Tag tone="plain" text="Web check-in closed" /> : null}
                {f.status_url ? <Button small kind="ghost" title="Flight status" icon="radio-outline" onPress={() => openWeb(f.status_url)} testID="trip-status" /> : null}
              </View>
            </View>
          ))}
        </Card>
      ) : null}

      {travellers.length ? (
        <Card testID="trip-travellers">
          <H2>{svcKey === 'hotel' ? 'Guests' : 'Travellers'}</H2>
          {travellers.map((t, i) => (
            <View key={i} style={st.pax}>
              <Ionicons name="person-circle-outline" size={22} color={C.muted} />
              {partner && t.id ? (
                <Pressable style={{ flex: 1 }} onPress={() => openProfile('traveller', t.id)} accessibilityRole="link" accessibilityLabel={`Open ${t.name}'s profile`} testID="trip-traveller-profile">
                  <Text style={{ color: C.primary, fontWeight: '700' }}>{t.name}</Text>
                </Pressable>
              ) : <Text style={{ flex: 1, color: C.ink, fontWeight: '600' }}>{t.name}</Text>}
              {t.type && t.type !== 'adult' ? <Tag tone="plain" text={TYPE_LABEL[t.type] || t.type} /> : null}
              {t.seat ? <Muted>Seat {t.seat}</Muted> : null}
            </View>
          ))}
        </Card>
      ) : null}

      <Card>
        <H2>Booking & payment</H2>
        {ts.nights ? <Row label="Nights" value={String(ts.nights)} /> : null}
        <Row label="Booked on" value={`${fmtDate(r.booking_date || r.created_at)} ${r.booking_time || ''}`.trim()} />
        {m?.contact_email ? <Row label="Ticket sent to" value={m.contact_email} /> : null}
        {m?.contact_phone ? <Row label="Mobile" value={m.contact_phone} /> : null}
        <Row label={r.status === 'held' ? 'Amount to pay' : 'Amount paid'} value={money(r.total_amount, r.currency)} bold />
      </Card>

      {/* B2B: change your customer's price, then download their ticket (Dec 30). */}
      {user && AGENT_PRICE_ROLES.includes(String(user.role)) && ['ticketed', 'confirmed'].includes(String(r.status)) ? <AgentPrice bookingId={r.id} toast={toast} /> : null}

      {r.pdf_url || r.invoice_url || (r.can_cancel && !quote) ? (
        <View style={[{ backgroundColor: '#fff', borderRadius: 16, overflow: 'hidden', marginBottom: 12 }, elevate(1)]}>
          {r.pdf_url ? <ListItem icon="download-outline" title={busy === 'pdf' ? 'Downloading…' : `Download ${r.module === 'holiday' ? 'itinerary' : 'ticket / voucher'}`} onPress={() => doc(r.pdf_url, `${ref}.pdf`, 'pdf')} testID="trip-pdf" /> : null}
          {r.pdf_url && r.can_hide_fare ? <ListItem icon="eye-off-outline" title={busy === 'nofare' ? 'Downloading…' : 'Download without fare'} detail="For your customer: no prices on the ticket" onPress={() => doc(r.pdf_url + (r.pdf_url.includes('?') ? '&' : '?') + 'fare=0', `${ref}-no-fare.pdf`, 'nofare')} testID="trip-pdf-no-fare" /> : null}
          {r.invoice_url ? <ListItem icon="receipt-outline" title={busy === 'inv' ? 'Downloading…' : 'Download invoice'} detail="GST invoice (PDF)" onPress={() => doc(r.invoice_url, `${ref}-invoice.pdf`, 'inv')} testID="trip-invoice" /> : null}
          {r.can_cancel && !quote ? <ListItem icon="close-circle-outline" danger title={busy === 'quote' ? 'Checking refund…' : r.status === 'held' ? 'Cancel this hold' : 'Cancel booking'} detail="See your refund before you confirm" onPress={askCancel} testID="trip-cancel" last /> : null}
        </View>
      ) : null}

      {quote ? (
        <Card style={{ borderColor: C.err }} testID="cancel-quote">
          <H2>Cancel this booking?</H2>
          {quote.paid ? (
            <>
              <Row label="Cancellation rule" value={String(quote.band_label || '')} />
              <Row label="Cancellation charge" value={money(quote.fee_amount, quote.currency)} />
              {Number(quote.cashback_deducted) ? <Row label="Cashback taken back" value={money(quote.cashback_deducted, quote.currency)} /> : null}
              <Row label={refundTo === 'source' ? 'Refund to the card / UPI you paid with' : 'Refund to your wallet'} value={money(quote.refund_amount, quote.currency)} bold testID="refund-amt" />
              {(quote.refund_options || []).length > 1 && Number(quote.refund_amount) > 0 ? (
                <Choice label="Where should the refund go?" value={refundTo} onChange={(v) => setRefundTo(v as 'wallet' | 'source')} testID="refund-to"
                  options={[['wallet', 'My wallet (instant)'], ['source', 'Card / UPI I paid with (5–7 working days)']]} />
              ) : null}
            </>
          ) : <Muted>Nothing was charged for this hold, so nothing is refunded.</Muted>}
          {quote.cancellable === false ? <Text style={{ color: C.err, marginTop: 8 }}>{quote.reason || 'This booking can no longer be cancelled here. Please contact support.'}</Text> : (
            <>
              <Input label="Reason (optional)" value={reason} onChangeText={setReason} />
              <Button kind="danger" title="Yes, cancel booking" busy={busy === 'cancel'} onPress={cancel} testID="cancel-confirm" />
            </>
          )}
          <Button kind="link" title="Keep my booking" onPress={() => setQuote(null)} style={{ marginTop: 6 }} />
        </Card>
      ) : null}

      {(m?.refunds || []).map((rf: any) => (
        <Card key={rf.id} testID="trip-refund">
          <H2>Refund {money(rf.amount, rf.currency)}</H2>
          {rf.eta ? <Muted style={{ marginBottom: 8 }}>{rf.eta}</Muted> : null}
          {(rf.steps || []).map((s: any, i: number) => (
            <View key={s.key} style={{ flexDirection: 'row', gap: 10, alignItems: 'flex-start', marginBottom: 6 }}>
              <Ionicons name={s.error ? 'alert-circle' : s.done ? 'checkmark-circle' : 'ellipse-outline'} size={18} color={s.error ? C.err : s.done ? C.ok : C.muted} />
              <View style={{ flex: 1 }}><Text style={{ color: C.ink, fontWeight: s.done ? '600' : '400' }}>{s.label}</Text>{s.at ? <Muted style={{ fontSize: 12 }}>{when(s.at)}</Muted> : null}</View>
            </View>
          ))}
          {rf.reference ? <Muted style={{ fontSize: 12 }}>Reference {rf.reference}</Muted> : null}
        </Card>
      ))}

      {m ? (
        <Card testID="trip-changes">
          <H2>Need a change?</H2>
          {m.change_blocked_reason ? <Muted>{m.change_blocked_reason}</Muted> : !chg ? (
            <>
              <Muted style={{ marginBottom: 8 }}>Tell us what you need. Our team replies with any fare difference or fee before changing anything.</Muted>
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
                {(m.change_types || []).map((t: any) => (
                  <Pressable key={t.type} onPress={() => setChg({ type: t.type, details: '', new_date: '', traveller: travellers[0]?.name || '', corrected_name: '' })} style={st.chip} accessibilityRole="button" testID={`chg-${t.type}`}>
                    <Text style={{ color: C.primaryDark, fontWeight: '600', fontSize: 13 }}>{t.label}</Text>
                  </Pressable>
                ))}
              </View>
            </>
          ) : (
            <>
              <Text style={{ fontWeight: '700', color: C.ink, marginBottom: 8 }}>{(m.change_types || []).find((t: any) => t.type === chg.type)?.label}</Text>
              {chg.type === 'date_change' ? <DateField label="New travel date" value={chg.new_date} onChange={(v) => setChg({ ...chg, new_date: v })} min={today()} testID="chg-date" /> : null}
              {travellers.length > 1 && ['name_correction', 'seat_meal', 'special_assistance'].includes(chg.type)
                ? <Choice label="Traveller" value={chg.traveller} options={travellers.map((t) => [t.name, t.name])} onChange={(v) => setChg({ ...chg, traveller: v })} testID="chg-traveller" /> : null}
              {chg.type === 'name_correction' ? <Input label="Correct name (as on ID)" value={chg.corrected_name} onChangeText={(v) => setChg({ ...chg, corrected_name: v })} autoCapitalize="words" testID="chg-name" /> : null}
              <Input label="Details" value={chg.details} onChangeText={(v) => setChg({ ...chg, details: v })} multiline placeholder="What would you like us to do?" testID="chg-details" />
              <Button title="Send request" icon="send" busy={busy === 'chg'} onPress={sendChange} testID="chg-send" />
              <Button kind="link" title="Cancel" onPress={() => setChg(null)} style={{ marginTop: 6 }} />
            </>
          )}
          {(m.requests || []).length ? (
            <View style={{ marginTop: 12 }}>
              <Text style={{ fontWeight: '700', color: C.ink, marginBottom: 6 }}>Your requests</Text>
              {m.requests.map((q: any) => (
                <View key={q.id} style={st.req} testID="trip-request">
                  <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                    <Text style={{ flex: 1, color: C.ink, fontWeight: '600' }} numberOfLines={1}>{String(q.subject || '').split(' · ')[0]}</Text>
                    <Tag tone={REQ_TONE[q.status] || 'plain'} text={REQ_TEXT[q.status] || q.status} />
                  </View>
                  <Muted style={{ fontSize: 12 }}>{when(q.created_at)}</Muted>
                  {q.last_reply ? <Text style={{ marginTop: 4, color: C.ink }}>Reply: {q.last_reply.message}</Text> : null}
                </View>
              ))}
            </View>
          ) : null}
        </Card>
      ) : loading ? <Skeleton h={90} r={16} /> : null}

      {(m?.payments || []).length > 0 ? (
        <Card>
          <H2>Payments</H2>
          {m.payments.map((p: any, i: number) => (
            <View key={i} style={{ marginBottom: 8 }} testID={`trip-payment-${i}`}>
              <View style={{ flexDirection: 'row', justifyContent: 'space-between', gap: 8 }}>
                <Text style={{ color: C.ink, flex: 1 }}>{p.gateway === 'wallet' ? p.mode : [p.gateway ? p.gateway.charAt(0).toUpperCase() + p.gateway.slice(1) : 'Gateway', p.mode].filter(Boolean).join(' · ')}</Text>
                <Text style={{ color: C.ink }}>{money(p.amount, p.currency || m.currency)}</Text>
              </View>
              <Muted style={{ fontSize: 12 }}>{[when(p.at), statusText(p.status), p.reference ? `ref ${p.reference}` : null].filter(Boolean).join(' · ')}</Muted>
            </View>
          ))}
        </Card>
      ) : null}

      {(m?.activity || []).length > 0 ? (
        <Card>
          <H2>Booking timeline</H2>
          {m.activity.map((h: any, i: number) => (
            <View key={i} style={{ flexDirection: 'row', gap: 10, marginBottom: 6 }} testID={`trip-activity-${i}`}>
              <Ionicons name="ellipse" size={8} color={h.tone === 'bad' ? '#f43f5e' : h.tone === 'good' ? '#10b981' : C.primary} style={{ marginTop: 6 }} />
              <View style={{ flex: 1 }}>
                <View style={{ flexDirection: 'row', justifyContent: 'space-between', gap: 8 }}>
                  <Text style={{ color: C.ink, flex: 1 }}>{h.title}</Text>
                  {h.amount != null ? <Text style={{ color: C.ink }}>{money(h.amount, m.currency)}</Text> : null}
                </View>
                <Muted style={{ fontSize: 12 }}>{when(h.at)}{h.detail ? ` · ${h.detail}` : ''}</Muted>
              </View>
            </View>
          ))}
        </Card>
      ) : (m?.history || []).length > 1 ? (
        <Card>
          <H2>Booking timeline</H2>
          {m.history.map((h: any, i: number) => (
            <View key={i} style={{ flexDirection: 'row', gap: 10, marginBottom: 6 }}>
              <Ionicons name="ellipse" size={8} color={C.primary} style={{ marginTop: 6 }} />
              <View style={{ flex: 1 }}><Text style={{ color: C.ink }}>{statusText(h.to)}</Text><Muted style={{ fontSize: 12 }}>{when(h.at)}{h.reason ? ` · ${h.reason}` : ''}</Muted></View>
            </View>
          ))}
        </Card>
      ) : null}

      <View style={[{ backgroundColor: '#fff', borderRadius: 16, overflow: 'hidden' }, elevate(1)]}>
        <ListItem icon="headset-outline" title="Help with this trip" detail={`Quote booking ID ${ref}`} onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/contact-us`)} testID="trip-help" last />
      </View>
    </ScrollView>
  );
}

const st = {
  refBox: { marginTop: 10, padding: 10, borderRadius: 12, backgroundColor: C.primarySoft },
  seg: { paddingVertical: 10 },
  time: { fontSize: 18, fontWeight: '800' as const, color: C.ink },
  code: { fontSize: 13, color: C.muted, fontWeight: '600' as const },
  pax: { flexDirection: 'row' as const, alignItems: 'center' as const, gap: 8, paddingVertical: 6 },
  chip: { paddingHorizontal: 12, paddingVertical: 8, borderRadius: 20, backgroundColor: C.primarySoft },
  req: { paddingVertical: 8, borderTopWidth: 1, borderTopColor: C.line },
};
