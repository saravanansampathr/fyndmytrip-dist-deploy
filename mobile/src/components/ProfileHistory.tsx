// Full history on a profile (Dec 29 2026), the app's side of the website's
// "Full history" section (tools/profile/fmt-profile.src.js). Bookings, wallet
// debits and credits, payments, refunds, cancellations, money sent in,
// commission and, for API partners, their keys. The API
// (GET /admin/profiles/{accounts|users|travellers}/{id}/history) decides who
// may see it and never returns supplier cost or our margin.
import React, { useCallback, useEffect, useState } from 'react';
import { Pressable, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import { api } from '../api';
import { fmtDate, money } from '../money';
import { statusText } from '../status';
import { MODULE_TO_SVC, SERVICES } from '../services';
import { Button, Card, H2, Muted, Row } from './ui';
import { C } from '../theme';

type Kind = 'account' | 'user' | 'traveller';
const PATH: Record<Kind, string> = { account: 'accounts', user: 'users', traveller: 'travellers' };
const TABS: Record<string, string> = {
  summary: 'Summary', bookings: 'Bookings', ledger: 'Wallet', payments: 'Payments', refunds: 'Refunds',
  cancellations: 'Cancellations', deposits: 'Money sent in', commission: 'Commission', api_keys: 'API keys',
};
const svc = (m: string) => SERVICES[MODULE_TO_SVC[m]]?.label || m;
const words = (v: any) => String(v || '—').replace(/_/g, ' ');

export function tabsFor(kind: Kind, d: any): string[] {
  if (kind === 'traveller') return ['summary', 'bookings', 'payments', 'refunds', 'cancellations'];
  const t = ['summary', 'bookings', 'ledger', 'payments', 'refunds', 'cancellations'];
  if (!(kind === 'user' && d?.role === 'customer')) t.push('deposits', 'commission');
  if (kind === 'account' && d?.type === 'api_partner') t.push('api_keys');
  return t;
}

/** One line per row: a title (tappable to the trip when there is one) and two short lines. */
function line(section: string, r: any): { key: string; title: string; sub: string; amount?: string; tone?: 'in' | 'out'; trip?: number } {
  const trip = r.booking_id || (section === 'bookings' ? r.id : undefined);
  switch (section) {
    case 'bookings':
      return { key: `b${r.id}`, title: r.booking_code || `#${r.id}`, trip, amount: money(r.total, r.currency),
        sub: `${svc(r.module)} · ${statusText(r.status)} · travel ${fmtDate(r.travel_date) || '—'}\nPaid ${money(r.paid)} · refunded ${money(r.refunded)}${r.booked_by ? ` · by ${r.booked_by}` : ''}` };
    case 'ledger':
      return { key: `l${r.reference_type}${r.reference_id}${r.date}`, title: r.reason, trip: r.booking_code ? r.reference_id : undefined,
        amount: `${r.type === 'debit' ? '− ' : '+ '}${money(r.amount)}`, tone: r.type === 'debit' ? 'out' : 'in',
        sub: `${fmtDate(r.date)}${r.booking_code ? ` · ${r.booking_code}` : ''} · balance ${money(r.balance_after)}${r.note ? `\n${r.note}` : ''}` };
    case 'payments':
      return { key: `p${r.date}${r.booking_id}${r.reference}`, title: r.booking_code || 'Payment', trip, amount: money(r.amount, r.currency),
        sub: `${fmtDate(r.date)} · ${words(r.method)} via ${words(r.gateway)} · ${statusText(r.status)}${r.reference ? `\nRef ${r.reference}` : ''}` };
    case 'refunds':
      return { key: `r${r.date}${r.booking_id}`, title: r.booking_code || 'Refund', trip, amount: money(r.amount), tone: 'in',
        sub: `${fmtDate(r.date)} · to ${words(r.method)} · ${statusText(r.status)}${r.completed_at ? ` · done ${fmtDate(r.completed_at)}` : ''}${r.note ? `\n${r.note}` : ''}` };
    case 'cancellations':
      return { key: `c${r.date}${r.booking_id}${r.to}`, title: r.booking_code || 'Booking', trip, amount: money(r.total),
        sub: `${fmtDate(r.date)} · ${svc(r.module)} · ${statusText(r.to)}${r.by ? ` · by ${r.by}` : ''}${r.reason ? `\n${r.reason}` : ''}` };
    case 'deposits':
      return { key: `d${r.date}${r.reference}`, title: `${words(r.mode).toUpperCase()} ${r.reference || ''}`.trim(), amount: money(r.amount),
        sub: `Sent ${fmtDate(r.paid_on)} · ${statusText(r.status)}${r.reviewed_at ? ` · checked ${fmtDate(r.reviewed_at)}` : ''}${r.reason ? `\n${r.reason}` : ''}` };
    case 'commission':
      return { key: `m${r.date}${r.booking_id}`, title: r.booking_code || 'Commission', trip, amount: money(r.paid), tone: 'in',
        sub: `${fmtDate(r.date)} · commission ${money(r.gross)} · TDS ${money(r.tds)}${r.reversed ? ` · taken back ${money(r.reversed)}` : ''}` };
    default:
      return { key: `k${r.id}`, title: r.label || r.client_id, sub: `${r.client_id} · ${r.is_active ? 'active' : 'off'} · ${r.rate_limit_per_min || '—'} calls a minute` };
  }
}

export default function ProfileHistory({ kind, id, d }: { kind: Kind; id: string | number; d: any }) {
  const tabs = tabsFor(kind, d);
  const [tab, setTab] = useState('summary');
  const [rows, setRows] = useState<any[]>([]);
  const [summary, setSummary] = useState<any>(null);
  const [page, setPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');

  const load = useCallback(async (section: string, p: number) => {
    setBusy(true); setErr('');
    try {
      const r = (await api<any>('GET', `/admin/profiles/${PATH[kind]}/${id}/history?section=${section}&page=${p}`)).data;
      if (section === 'summary') setSummary(r.summary);
      else { setRows(prev => (p === 1 ? r.rows : prev.concat(r.rows))); setTotal(r.total || 0); }
      setPage(p);
    } catch (e: any) { setErr(e.message); }
    setBusy(false);
  }, [kind, id]);
  useEffect(() => { setRows([]); load(tab, 1); }, [tab, load]);

  const w = summary?.wallet || {};
  return (
    <Card testID="profile-history">
      <H2>Full history</H2>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginBottom: 10 }} contentContainerStyle={{ gap: 6 }}>
        {tabs.map(t => (
          <Pressable key={t} onPress={() => setTab(t)} accessibilityRole="tab" accessibilityState={{ selected: t === tab }} testID={`history-${t}`}
            style={{ paddingHorizontal: 12, paddingVertical: 7, borderRadius: 999, borderWidth: 1, borderColor: t === tab ? C.ink : C.line, backgroundColor: t === tab ? C.ink : '#fff' }}>
            <Text style={{ color: t === tab ? '#fff' : C.ink, fontWeight: '700', fontSize: 12.5 }}>{TABS[t]}</Text>
          </Pressable>
        ))}
      </ScrollView>
      {err ? <Muted>{err}</Muted> : null}
      {tab === 'summary' && summary ? (
        <View>
          <Row label="Bookings" value={String(summary.bookings || 0)} />
          <Row label="Booked value" value={money(summary.booked_value)} />
          <Row label="Paid" value={money(summary.paid_online)} />
          <Row label="Refunded" value={money(summary.refunded)} />
          {summary.refunds_pending ? <Row label="Refunds pending" value={money(summary.refunds_pending)} /> : null}
          <Row label="Cancelled" value={String(summary.cancelled || 0)} />
          {kind !== 'traveller' ? <>
            <Row label="Wallet balance" value={money(w.balance)} />
            <Row label="Credit limit" value={money(w.credit_limit)} />
            <Row label="Credit used" value={money(w.credit_used)} />
            {w.next_due_at ? <Row label="Credit due on" value={fmtDate(w.next_due_at)} /> : null}
            <Row label="Wallet in / out" value={`${money(w.credits)} / ${money(w.debits)}`} />
            <Row label="Money sent in" value={money(summary.deposits?.approved)} />
            {summary.commission?.earned ? <Row label="Commission (taken back)" value={`${money(summary.commission.earned)} (${money(summary.commission.reversed)})`} /> : null}
          </> : null}
        </View>
      ) : null}
      {tab !== 'summary' ? (
        <View>
          {!busy && !rows.length && !err ? <Muted>Nothing here yet.</Muted> : null}
          {rows.map((r, i) => {
            const x = line(tab, r);
            return (
              <Pressable key={`${x.key}-${i}`} disabled={!x.trip} onPress={() => x.trip && router.push({ pathname: '/trip', params: { id: String(x.trip) } })}
                accessibilityRole={x.trip ? 'button' : undefined} style={{ paddingVertical: 8, borderBottomWidth: 1, borderBottomColor: C.line }}>
                <View style={{ flexDirection: 'row', justifyContent: 'space-between', gap: 8 }}>
                  <Text style={{ color: x.trip ? C.primary : C.ink, fontWeight: '700', flexShrink: 1 }}>{x.title}</Text>
                  {x.amount ? <Text style={{ fontWeight: '700', color: x.tone === 'out' ? C.err : x.tone === 'in' ? C.ok : C.ink }}>{x.amount}</Text> : null}
                </View>
                <Muted>{x.sub}</Muted>
              </Pressable>
            );
          })}
          {rows.length < total ? <Button kind="ghost" small title="Show more" busy={busy} onPress={() => load(tab, page + 1)} style={{ marginTop: 10 }} /> : null}
        </View>
      ) : null}
    </Card>
  );
}
