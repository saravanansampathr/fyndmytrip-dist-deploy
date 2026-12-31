// The one booking page (Dec 23 2026): the trip in full (journey, room or seats,
// inclusions, cancellation, fare) and, on the same page, who's travelling and
// the contact details. One button holds the booking and opens payment.
import React, { useEffect, useRef, useState } from 'react';
import { Image, KeyboardAvoidingView, Platform, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../src/api';
import { SERVICES, serviceFor, defaults, dur } from '../src/services';
import { flow, useApp } from '../src/store';
import { fmtDate, money } from '../src/money';
import { Button, Card, Choice, Empty, H1, H2, Muted, Row, SkeletonCards, StickyBar, Steps, Tag, Trust } from '../src/components/ui';
import { C } from '../src/theme';
import { ServiceIcon } from '../src/components/ServiceIcon';
import { visaSplit } from '../src/visaFees';
import { TravellerForm, TravellerFormHandle } from '../src/components/TravellerForm';
import { ItinerarySheet } from '../src/components/ItinerarySheet';

export default function Details() {
  const { svc: key, id } = useLocalSearchParams<{ svc: string; id: string }>();
  const svc = serviceFor(key);
  const { toast } = useApp();
  const q = flow.query[svc.key] || defaults(svc);
  const [found, setO] = useState<any>(() => (flow.offers[svc.key] || []).find((x) => svc.id(x) === String(id)));
  // Hotels: one card per hotel, with its room rates to choose from here.
  const [rateId, setRateId] = useState('');
  const o = found && found.rates ? (found.rates.find((r: any) => svc.id(r) === rateId) || found.rates[0]) : found;
  const [loading, setLoading] = useState(!o && svc.key === 'holiday');
  const [seatmap, setSeatmap] = useState<any[] | null>(null);
  const [seatErr, setSeatErr] = useState('');
  const [seats, setSeats] = useState<string[]>([]);
  const [boarding, setBoarding] = useState('');
  const [dropping, setDropping] = useState('');
  const [quote, setQuote] = useState<any>(null);
  const pax = svc.pax(q);
  const form = useRef<TravellerFormHandle>(null);
  const [busy, setBusy] = useState(false);
  const [itinOpen, setItinOpen] = useState(false);

  // Holidays: exact price for the date and party size (dated rate + group price).
  useEffect(() => {
    if (!o || svc.key !== 'holiday' || !q.travel_date) return;
    api('POST', `/packages/${encodeURIComponent(o.slug)}/quote`, { travel_date: q.travel_date, travelers: Array.from({ length: pax }, (_, i) => ({ occupancy_type: svc.prefill?.(q, i)?.occupancy_type || 'adult_sharing' })) })
      .then((r) => setQuote(r.data)).catch(() => {});
  }, [o]);

  useEffect(() => {
    if (!o && svc.key === 'holiday' && id) {
      api('GET', '/packages/' + encodeURIComponent(id)).then((r) => { setO(r.data); flow.offers.holiday = [r.data]; }).catch(() => {}).finally(() => setLoading(false));
    }
  }, []);
  useEffect(() => {
    if (!o || !svc.seats || !svc.seatmapBody) return;
    setBoarding((o.boarding_points || [{}])[0].point || '');
    setDropping((o.dropping_points || [{}])[0].point || '');
    api('POST', '/bus/seatmap', svc.seatmapBody(o, q)).then((r) => setSeatmap(r.data.rows || [])).catch((e) => setSeatErr(e.message));
  }, [o]);

  if (loading) return <SkeletonCards n={3} />;
  if (!o) return <Empty icon="alert-circle" title="This option is no longer available" text="Fares change often. Please search again."><Button title="Search again" onPress={() => router.dismissTo('/')} /></Empty>;

  const unit = svc.price(o);
  const units = svc.fareUnits ? svc.fareUnits(q) : pax;
  const total = quote ? Number(quote.total_amount) : svc.perTraveller ? Math.round(unit * units * 100) / 100 : unit;
  // Visa: the embassy fee, our charge and GST on our charge, from the listed visa itself (release t, Dec 23).
  const vsplit = svc.key === 'visa' ? visaSplit(o, null) : null;
  const legsOf = o.more ? [o, ...o.more].map((l: any, i: number) => [`Flight ${i + 1}`, l]) as [string, any][] : o.ret ? [['Onward', o], ['Return', o.ret]] as [string, any][] : [['', o]] as [string, any][];
  const paxLine = svc.key === 'flight' ? [[+q.adults || 1, 'adult'], [+q.children || 0, 'child'], [+q.infants || 0, 'infant']].filter(([n]) => n).map(([n, l]) => `${n} ${l}${Number(n) > 1 ? (l === 'child' ? 'ren' : 's') : ''}`).join(', ') : '';
  const groupOffers: any[] = o.group_offers || [];
  const img = svc.image ? svc.image(o) : null;
  const toggleSeat = (n: string) => setSeats((cur) => cur.includes(n) ? cur.filter((x) => x !== n) : [...(cur.length >= pax ? cur.slice(1) : cur), n]);

  // What the travellers form books: kept in step with the room and seats chosen above.
  const pick = { svc: svc.key, offer: o, query: q, extra: { seats, boarding, dropping }, estimate: total };
  flow.pick = pick;
  const cont = async () => {
    if (svc.seats && seats.length !== pax) { toast(`Please choose ${pax} seat${pax > 1 ? 's' : ''}.`); return; }
    setBusy(true);
    await form.current?.submit();
    setBusy(false);
  };

  return (
    <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={90}>
      <Stack.Screen options={{ title: 'Review and book' }} />
      <Steps at={0} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 120 }} keyboardShouldPersistTaps="handled">
        {img ? <Image source={{ uri: img }} style={{ width: '100%', height: 190, borderRadius: 18, marginBottom: 12 }} /> : null}
        <Card>
          <View style={{ flexDirection: 'row', gap: 12, alignItems: 'center' }}>
            {!img ? <ServiceIcon svc={svc.key} size={44} variant="soft" /> : null}
            <View style={{ flex: 1 }}>
              <H1>{svc.title(o)}</H1>
              {svc.subtitle(o) ? <Muted>{svc.subtitle(o)}</Muted> : null}
            </View>
          </View>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 12 }}>
            {svc.facts(o).map((f) => <Tag key={f} text={f} tone="plain" />)}
            {svc.refundable(o) ? <Tag text="Refundable" icon="shield-checkmark" /> : null}
          </View>
          {(o.segments || []).length && svc.key !== 'hotel' ? legsOf.map(([legName, L]) => (
            <View key={legName || 'leg'} style={{ marginTop: 16 }} testID={legName ? `leg-${legName.toLowerCase()}` : undefined}>
              {legName ? <Text style={{ fontWeight: '800', color: C.ink, marginBottom: 8 }}>{legName} · {L.carrier_or_provider}{L.flight_number ? ` ${L.flight_number}` : ''}</Text> : null}
              {(L.segments || []).map((s: any, i: number) => (
                <View key={i} style={st.seg}>
                  <View style={{ alignItems: 'center' }}><View style={st.segDot} /><View style={st.segLine} /><View style={[st.segDot, { backgroundColor: C.primary }]} /></View>
                  <View style={{ flex: 1, gap: 18 }}>
                    <View><Text style={st.segT}>{s.departure_at ? s.departure_at.slice(11, 16) : ''}  {s.origin}</Text><Muted>{s.departure_at ? fmtDate(s.departure_at.slice(0, 10)) : ''}{s.flight_number ? ` · ${s.flight_number}` : ''}{svc.key === 'flight' && s.departure_at && s.arrival_at ? ` · ${dur(Math.round((Date.parse(s.arrival_at) - Date.parse(s.departure_at)) / 6e4))}` : ''}</Muted></View>
                    <View><Text style={st.segT}>{s.arrival_at ? s.arrival_at.slice(11, 16) : ''}  {s.destination}</Text><Muted>{s.arrival_at ? fmtDate(s.arrival_at.slice(0, 10)) : ''}</Muted></View>
                  </View>
                </View>
              ))}
            </View>
          )) : null}
        </Card>
        {found?.rates && found.rates.length ? (
          <Card testID="room-choice">
            <H2>Choose your room</H2>
            {found.property?.description ? <Muted style={{ marginBottom: 10 }}>{found.property.description}</Muted> : null}
            {found.rates.map((r: any) => {
              const on = svc.id(r) === svc.id(o);
              return (
                <Pressable key={svc.id(r)} onPress={() => setRateId(svc.id(r))} testID="room-opt" accessibilityRole="radio" accessibilityState={{ checked: on }} style={[st.room, on && st.roomOn]}>
                  <View style={{ flex: 1 }}>
                    <Text style={{ fontWeight: '700', color: C.ink }}>{r.room?.name || r.fare_basis}</Text>
                    <Muted>{[r.meal_plan, r.room?.bed, r.room?.size_sqft ? `${r.room.size_sqft} sq ft` : ''].filter(Boolean).join(' · ')}</Muted>
                    <Text style={{ fontSize: 12, color: r.is_refundable ? C.ok : C.muted, marginTop: 2, fontWeight: '600' }}>{r.is_refundable ? 'Free cancellation' : 'Non-refundable'}{r.seats_available ? ` · ${r.seats_available} left` : ''}</Text>
                  </View>
                  <View style={{ alignItems: 'flex-end', gap: 4 }}>
                    <Text style={{ fontWeight: '800', color: C.ink, fontSize: 16 }}>{money(svc.price(r), r.currency)}</Text>
                    <Ionicons name={on ? 'radio-button-on' : 'radio-button-off'} size={20} color={on ? C.primary : C.faint} />
                  </View>
                </Pressable>
              );
            })}
          </Card>
        ) : null}
        {svc.key === 'holiday' ? (
          <Card>
            <H2>Inclusions</H2>
            {(o.inclusions || []).map((x: string) => <View key={x} style={st.li}><Ionicons name="checkmark-circle" size={16} color={C.ok} /><Text style={st.liT}>{x}</Text></View>)}
            {(o.exclusions || []).length ? <Text style={st.sub}>Not included</Text> : null}
            {(o.exclusions || []).map((x: string) => <View key={x} style={st.li}><Ionicons name="close-circle" size={16} color={C.muted} /><Text style={st.liT}>{x}</Text></View>)}
            {(o.itinerary || []).length ? <Text style={st.sub}>Itinerary</Text> : null}
            {(o.itinerary || []).map((d: any, i: number) => <View key={i} style={{ marginBottom: 8 }}><Text style={{ fontWeight: '700', color: C.ink }}>{d.title || 'Day ' + d.day}</Text>{d.description ? <Muted>{d.description}</Muted> : null}</View>)}
            {o.slug ? <Button kind="ghost" title="Email me the itinerary (PDF)" icon="document-text-outline" onPress={() => setItinOpen(true)} testID="itinerary-open" style={{ marginTop: 6 }} /> : null}
          </Card>
        ) : null}
        {svc.key === 'visa' ? (
          <Card>
            <H2>Documents required</H2>
            {(o.documents_required || []).map((x: string) => <View key={x} style={st.li}><Ionicons name="document" size={16} color={C.primary} /><Text style={st.liT}>{x}</Text></View>)}
            {(o.included_services || []).length ? <Text style={st.sub}>Included</Text> : null}
            {(o.included_services || []).map((x: string) => <View key={x} style={st.li}><Ionicons name="checkmark-circle" size={16} color={C.ok} /><Text style={st.liT}>{x}</Text></View>)}
          </Card>
        ) : null}
        <Card>
          <H2>Cancellation</H2>
          {o.cancellation_policy?.bands ? o.cancellation_policy.bands.map((b: any) => <Row key={b.label} label={b.label} value={`${Number(b.refund_percentage)}% refund`} />)
            : <Muted>{svc.refundable(o) ? 'This booking is refundable. Cancellation charges may apply.' : 'This booking is non-refundable.'}</Muted>}
        </Card>
        {svc.seats ? (
          <Card testID="seatmap">
            <H2>Choose {pax} seat{pax > 1 ? 's' : ''}</H2>
            {seatErr ? <Text style={{ color: C.err }}>Seat map unavailable: {seatErr}</Text> : !seatmap ? <Muted>Loading seat map…</Muted> : (
              <View>
                <View style={st.bus}><Ionicons name="disc-outline" size={22} color={C.muted} style={{ alignSelf: 'flex-end', marginBottom: 8 }} accessibilityLabel="Driver" />
                {seatmap.map((row: any, i: number) => (
                  <View key={i} style={{ flexDirection: 'row', gap: 8, marginBottom: 8, justifyContent: 'center' }}>
                    {row.seats.map((s: any) => {
                      const free = s.state === 'available' || s.state === 'female_only';
                      const on = seats.includes(s.seat_number);
                      return (
                        <Pressable key={s.seat_number} testID={s.state === 'female_only' ? 'seat-ladies' : free ? 'seat-free' : undefined} disabled={!free} onPress={() => { if (s.state === 'female_only' && !seats.includes(s.seat_number)) toast('Ladies seat: only a female traveller can book it.'); toggleSeat(s.seat_number); }}
                          accessibilityLabel={`Seat ${s.seat_number}${free ? '' : ', booked'}${s.state === 'female_only' ? ', ladies only' : ''}`}
                          style={[st.seat, !free && st.seatTaken, s.state === 'female_only' && st.seatFem, on && st.seatOn]}>
                          <Text style={{ fontSize: 11, color: on ? '#fff' : C.ink }}>{s.seat_number}</Text>
                        </Pressable>
                      );
                    })}
                  </View>
                ))}
                <View style={{ flexDirection: 'row', gap: 14, justifyContent: 'center', marginTop: 6 }}>
                  {[['#fff', '#94a3b8', 'Available'], ['#e2e8f0', '#e2e8f0', 'Booked'], ['#fdf2f8', '#ec4899', 'Ladies'], [C.primary, C.primary, 'Selected']].map(([bg, bc, l]) => (
                    <View key={l} style={{ flexDirection: 'row', alignItems: 'center', gap: 4 }}><View style={{ width: 14, height: 14, borderRadius: 4, backgroundColor: bg, borderWidth: 1, borderColor: bc }} /><Text style={{ fontSize: 11, color: C.muted }}>{l}</Text></View>
                  ))}
                </View>
                </View>
                <Text style={{ marginTop: 10, color: C.ink, fontWeight: '600' }} testID="seat-note">{seats.length ? 'Seats: ' + seats.join(', ') : 'No seats chosen yet.'}</Text>
                {(o.boarding_points || []).length ? <Choice label="Boarding point" value={boarding} options={o.boarding_points.map((p: any) => [p.point, p.point])} onChange={setBoarding} /> : null}
                {(o.dropping_points || []).length ? <Choice label="Dropping point" value={dropping} options={o.dropping_points.map((p: any) => [p.point, p.point])} onChange={setDropping} /> : null}
              </View>
            )}
          </Card>
        ) : null}
        <Card>
          <H2>Fare summary</H2>
          {o.ret ? <>
            <Row label={`Onward fare (per adult)`} value={money(Number(o.gross_amount), o.currency)} />
            <Row label={`Return fare (per adult)`} value={money(Number(o.ret.gross_amount), o.currency)} />
          </> : null}
          {o.more ? [o, ...o.more].map((l: any, i: number) => <Row key={i} label={`Flight ${i + 1}: ${l.segments?.[0]?.origin || ''} → ${l.segments?.[l.segments.length - 1]?.destination || ''} (per adult)`} value={money(Number(l.gross_amount), o.currency)} />) : null}
          <Row label={svc.key === 'flight' ? `Fare for ${paxLine}` : svc.key === 'hotel' ? (o.room?.name || o.fare_basis || 'Room') : svc.title(o)} value={svc.perTraveller ? money(total, o.currency) : money(unit, o.currency)} />
          {vsplit ? <View testID="visa-split">
            <Row label={`Visa fee${pax > 1 ? ` × ${pax}` : ''}`} value={vsplit.free ? 'No visa fee' : money(vsplit.fee * pax)} />
            <Row label={`FyndMyTrip charge${pax > 1 ? ` × ${pax}` : ''}`} value={money(vsplit.svc * pax)} />
            <Row label={`GST${vsplit.gstp ? ` (${vsplit.gstp}%)` : ''} on our charge`} value={money(vsplit.gst * pax)} />
          </View> : null}
          {svc.key === 'flight' && +q.infants ? <Muted>An infant on an adult's lap pays 10% of the adult fare.</Muted> : null}
          {svc.key === 'hotel' ? <Row label="Rooms × nights" value={`${q.rooms} × ${o.nights}`} /> : null}
          {quote?.rate ? <Row label={`Price for ${fmtDate(q.travel_date)}`} value={quote.rate.label} /> : null}
          {quote?.group_pricing ? <Row label={`Group price (${quote.group_pricing.size_label})`} value={'− ' + money(quote.group_pricing.saving, o.currency)} testID="group-saving" /> : null}
          {quote && quote.available === false ? <Text style={{ color: '#b91c1c', marginTop: 4 }}>{quote.unavailable_reason}</Text> : null}
          {groupOffers.length ? <Muted style={{ marginTop: 6 }}>{'Group offers: ' + groupOffers.map((g) => `${g.size_label} ${g.offer}`).join(' · ')}</Muted> : null}
          <Row label="Estimated total" value={money(total, o.currency)} bold testID="estimate" />
          <Muted style={{ marginTop: 6 }}>Taxes included. The final price is confirmed on the payment page.</Muted>
        </Card>
        <TravellerForm ref={form} svc={svc} pick={pick} />
        <Trust />
      </ScrollView>
      <StickyBar amount={money(total, o.currency)} note={svc.perTraveller && pax > 1 ? `${pax} travellers${o.ret ? ' · round trip' : o.more ? ' · multi-city' : ''}` : o.ret ? 'round trip' : o.more ? 'multi-city' : 'incl. taxes'}>
        <Button title={svc.seats && seats.length !== pax ? `Choose ${pax - seats.length} more seat${pax - seats.length > 1 ? 's' : ''}` : 'Continue to payment'} icon="arrow-forward" busy={busy} onPress={cont} testID="to-payment" />
      </StickyBar>
      {svc.key === 'holiday' ? <ItinerarySheet pkg={o} open={itinOpen} onClose={() => setItinOpen(false)} /> : null}
    </KeyboardAvoidingView>
  );
}

const st = StyleSheet.create({
  li: { flexDirection: 'row', gap: 8, alignItems: 'flex-start', marginBottom: 6 },
  liT: { color: C.text, flex: 1, fontSize: 14 },
  sub: { fontWeight: '700', color: C.ink, marginTop: 10, marginBottom: 6 },
  ic: { width: 48, height: 48, borderRadius: 14, alignItems: 'center', justifyContent: 'center' },
  room: { flexDirection: 'row', gap: 10, alignItems: 'center', borderWidth: 1.5, borderColor: C.line, borderRadius: 14, padding: 12, marginBottom: 8 },
  roomOn: { borderColor: C.primary, backgroundColor: C.primaryTint },
  seg: { flexDirection: 'row', gap: 12, marginBottom: 8 },
  segDot: { width: 10, height: 10, borderRadius: 5, backgroundColor: C.faint, marginTop: 5 },
  segLine: { width: 2, flex: 1, backgroundColor: C.line, marginVertical: 2 },
  segT: { fontSize: 16, fontWeight: '700', color: C.ink },
  bus: { borderWidth: 1.5, borderColor: C.line, borderRadius: 18, padding: 12, alignSelf: 'center', backgroundColor: '#fafbfd' },
  seat: { width: 42, height: 40, borderRadius: 8, borderWidth: 1, borderColor: '#94a3b8', alignItems: 'center', justifyContent: 'center', backgroundColor: '#fff', borderBottomWidth: 4 },
  seatTaken: { backgroundColor: '#e2e8f0', borderColor: '#e2e8f0' },
  seatFem: { borderColor: '#ec4899', backgroundColor: '#fdf2f8' },
  seatOn: { backgroundColor: C.primary, borderColor: C.primary },
});
