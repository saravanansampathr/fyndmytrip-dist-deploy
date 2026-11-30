// One option in full: journey, inclusions, cancellation, bus seats, fare estimate.
import React, { useEffect, useState } from 'react';
import { Image, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { api } from '../src/api';
import { SERVICES, defaults } from '../src/services';
import { flow, useApp } from '../src/store';
import { fmtDate, money } from '../src/money';
import { Button, Card, Choice, Empty, H1, H2, Muted, Row, SkeletonCards, StickyBar, Steps, Tag, Trust } from '../src/components/ui';
import { C, SVC_COLOR } from '../src/theme';

export default function Details() {
  const { svc: key, id } = useLocalSearchParams<{ svc: string; id: string }>();
  const svc = SERVICES[key || 'flight'];
  const { toast } = useApp();
  const q = flow.query[svc.key] || defaults(svc);
  const [o, setO] = useState<any>(() => (flow.offers[svc.key] || []).find((x) => svc.id(x) === String(id)));
  const [loading, setLoading] = useState(!o && svc.key === 'holiday');
  const [seatmap, setSeatmap] = useState<any[] | null>(null);
  const [seatErr, setSeatErr] = useState('');
  const [seats, setSeats] = useState<string[]>([]);
  const [boarding, setBoarding] = useState('');
  const [dropping, setDropping] = useState('');
  const [quote, setQuote] = useState<any>(null);
  const pax = svc.pax(q);

  // Holidays: exact price for the date and party size (dated rate + group price).
  useEffect(() => {
    if (!o || svc.key !== 'holiday' || !q.travel_date) return;
    api('POST', `/packages/${encodeURIComponent(o.slug)}/quote`, { travel_date: q.travel_date, travelers: Array.from({ length: pax }, () => ({ occupancy_type: 'adult_sharing' })) })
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
  const total = quote ? Number(quote.total_amount) : svc.perTraveller ? unit * pax : unit;
  const groupOffers: any[] = o.group_offers || [];
  const img = svc.image ? svc.image(o) : null;
  const toggleSeat = (n: string) => setSeats((cur) => cur.includes(n) ? cur.filter((x) => x !== n) : [...(cur.length >= pax ? cur.slice(1) : cur), n]);

  const cont = () => {
    if (svc.seats && seats.length !== pax) { toast(`Please choose ${pax} seat${pax > 1 ? 's' : ''}.`); return; }
    flow.pick = { svc: svc.key, offer: o, query: q, extra: { seats, boarding, dropping }, estimate: total };
    router.push({ pathname: '/travellers', params: { svc: svc.key } });
  };

  return (
    <View style={{ flex: 1 }}>
      <Stack.Screen options={{ title: svc.label }} />
      <Steps at={0} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 120 }}>
        {img ? <Image source={{ uri: img }} style={{ width: '100%', height: 190, borderRadius: 18, marginBottom: 12 }} /> : null}
        <Card>
          <View style={{ flexDirection: 'row', gap: 12, alignItems: 'center' }}>
            {!img ? <View style={[st.ic, { backgroundColor: SVC_COLOR[svc.key] + '18' }]}><Ionicons name={svc.icon as any} size={22} color={SVC_COLOR[svc.key]} /></View> : null}
            <View style={{ flex: 1 }}>
              <H1>{svc.title(o)}</H1>
              {svc.subtitle(o) ? <Muted>{svc.subtitle(o)}</Muted> : null}
            </View>
          </View>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 12 }}>
            {svc.facts(o).map((f) => <Tag key={f} text={f} tone="plain" />)}
            {svc.refundable(o) ? <Tag text="Refundable" icon="shield-checkmark" /> : null}
          </View>
          {(o.segments || []).length && svc.key !== 'hotel' ? (
            <View style={{ marginTop: 16 }}>
              {(o.segments || []).map((s: any, i: number) => (
                <View key={i} style={st.seg}>
                  <View style={{ alignItems: 'center' }}><View style={st.segDot} /><View style={st.segLine} /><View style={[st.segDot, { backgroundColor: C.primary }]} /></View>
                  <View style={{ flex: 1, gap: 18 }}>
                    <View><Text style={st.segT}>{s.departure_at ? s.departure_at.slice(11, 16) : ''}  {s.origin}</Text><Muted>{s.departure_at ? fmtDate(s.departure_at.slice(0, 10)) : ''}{s.flight_number ? ` · ${s.flight_number}` : ''}</Muted></View>
                    <View><Text style={st.segT}>{s.arrival_at ? s.arrival_at.slice(11, 16) : ''}  {s.destination}</Text><Muted>{s.arrival_at ? fmtDate(s.arrival_at.slice(0, 10)) : ''}</Muted></View>
                  </View>
                </View>
              ))}
            </View>
          ) : null}
        </Card>
        {svc.key === 'holiday' ? (
          <Card>
            <H2>Inclusions</H2>
            {(o.inclusions || []).map((x: string) => <View key={x} style={st.li}><Ionicons name="checkmark-circle" size={16} color={C.ok} /><Text style={st.liT}>{x}</Text></View>)}
            {(o.exclusions || []).length ? <Text style={st.sub}>Not included</Text> : null}
            {(o.exclusions || []).map((x: string) => <View key={x} style={st.li}><Ionicons name="close-circle" size={16} color={C.muted} /><Text style={st.liT}>{x}</Text></View>)}
            {(o.itinerary || []).length ? <Text style={st.sub}>Itinerary</Text> : null}
            {(o.itinerary || []).map((d: any, i: number) => <View key={i} style={{ marginBottom: 8 }}><Text style={{ fontWeight: '700', color: C.ink }}>{d.title || 'Day ' + d.day}</Text>{d.description ? <Muted>{d.description}</Muted> : null}</View>)}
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
                        <Pressable key={s.seat_number} testID={free ? 'seat-free' : undefined} disabled={!free} onPress={() => toggleSeat(s.seat_number)}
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
          <Row label={svc.title(o)} value={money(unit, o.currency) + (svc.perTraveller && pax > 1 ? ` × ${pax}` : '')} />
          {svc.key === 'hotel' ? <Row label="Rooms × nights" value={`${q.rooms} × ${o.nights}`} /> : null}
          {quote?.rate ? <Row label={`Price for ${fmtDate(q.travel_date)}`} value={quote.rate.label} /> : null}
          {quote?.group_pricing ? <Row label={`Group price (${quote.group_pricing.size_label})`} value={'− ' + money(quote.group_pricing.saving, o.currency)} testID="group-saving" /> : null}
          {quote && quote.available === false ? <Text style={{ color: '#b91c1c', marginTop: 4 }}>{quote.unavailable_reason}</Text> : null}
          {groupOffers.length ? <Muted style={{ marginTop: 6 }}>{'Group offers: ' + groupOffers.map((g) => `${g.size_label} ${g.offer}`).join(' · ')}</Muted> : null}
          <Row label="Estimated total" value={money(total, o.currency)} bold testID="estimate" />
          <Muted style={{ marginTop: 6 }}>Taxes included. The final price is confirmed on the next step.</Muted>
          <Trust />
        </Card>
      </ScrollView>
      <StickyBar amount={money(total, o.currency)} note={svc.perTraveller && pax > 1 ? `${pax} travellers` : 'incl. taxes'}>
        <Button title={svc.seats && seats.length !== pax ? `Choose ${pax - seats.length} more seat${pax - seats.length > 1 ? 's' : ''}` : 'Continue'} icon="arrow-forward" onPress={cont} testID="continue-btn" />
      </StickyBar>
    </View>
  );
}

const st = StyleSheet.create({
  li: { flexDirection: 'row', gap: 8, alignItems: 'flex-start', marginBottom: 6 },
  liT: { color: C.text, flex: 1, fontSize: 14 },
  sub: { fontWeight: '700', color: C.ink, marginTop: 10, marginBottom: 6 },
  ic: { width: 48, height: 48, borderRadius: 14, alignItems: 'center', justifyContent: 'center' },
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
