// Profile of an account, a login or a traveller (Dec 28 2026), the app's side of the
// website's profile panel (tools/profile). Partners and staff open it by tapping a
// traveller's name (Bookings, trip details), who booked a trip, or a login in an
// account. The API (ProfileController) decides what each login may see and change.
//   Account:   details + Edit, money, services on / off, suspend / activate, bookings,
//              logins, accounts under it, Delete (exact name; refused with bookings or money).
//   Login:     details + Edit (name, email, phone, status), wallet, bookings, Delete or Deactivate.
//   Traveller: details (passport last 4 only), booking, who booked it, other trips,
//              Edit only before the ticket is issued.
//   Every kind: Full history (src/components/ProfileHistory.tsx, Dec 29 2026).
import React, { useCallback, useEffect, useState } from 'react';
import { Pressable, ScrollView, Switch, Text, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { api } from '../src/api';
import { MODULE_TO_SVC, SERVICES } from '../src/services';
import { useApp } from '../src/store';
import { fmtDate, money } from '../src/money';
import { statusText } from '../src/status';
import { ROLE_LABEL } from '../src/roles';
import { openProfile } from '../src/nav';
import { Button, Card, Choice, Empty, H1, H2, Input, Muted, Row, SkeletonCards, Tag } from '../src/components/ui';
import { C } from '../src/theme';
import ProfileHistory from '../src/components/ProfileHistory';
import { PhoneField } from '../src/components/PhoneField';

type Kind = 'account' | 'user' | 'traveller';
const PATH: Record<Kind, string> = { account: 'accounts', user: 'users', traveller: 'travellers' };
const TYPE_LABEL: Record<string, string> = { agent: 'Agent', sub_agent: 'Sub-agent', white_label: 'White-label partner', api_partner: 'API partner', corporate: 'Corporate', master: 'FyndMyTrip' };
const label = (m: Record<string, string>, v: any) => m[v] || String(v || '—').replace(/_/g, ' ');

export default function Profile() {
  const { kind, id } = useLocalSearchParams<{ kind: Kind; id: string }>();
  const { toast } = useApp();
  const [d, setD] = useState<any>(null);
  const [err, setErr] = useState('');
  const [edit, setEdit] = useState(false);

  const load = useCallback(async () => {
    setErr(''); setEdit(false);
    try { setD((await api<any>('GET', `/admin/profiles/${PATH[kind]}/${id}`)).data); }
    catch (e: any) { setErr(e.status === 403 ? 'You do not have access to this profile.' : e.status === 404 ? 'This profile no longer exists.' : e.message); }
  }, [kind, id]);
  useEffect(() => { load(); }, [load]);

  if (err) return <Empty icon="person-outline" title="Profile" text={err}><Button title="Go back" onPress={() => router.back()} /></Empty>;
  if (!d) return <View style={{ padding: 16 }}><SkeletonCards n={3} /></View>;

  return (
    <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 48 }} testID="profile">
      <Stack.Screen options={{ title: kind === 'account' ? 'Account' : kind === 'user' ? 'Login' : 'Traveller' }} />
      <H1>{d.name}</H1>
      <View style={{ flexDirection: 'row', gap: 6, marginBottom: 12, flexWrap: 'wrap' }}>
        {kind === 'account' ? <Tag tone="plain" text={label(TYPE_LABEL, d.type)} /> : null}
        {kind === 'user' ? <Tag tone="plain" text={label(ROLE_LABEL, d.role)} /> : null}
        {d.status ? <Tag tone={d.status === 'active' ? 'ok' : 'warn'} text={statusText(d.status)} /> : null}
      </View>
      {kind === 'account' ? <Account d={d} edit={edit} setEdit={setEdit} reload={load} toast={toast} /> : null}
      {kind === 'user' ? <Login d={d} edit={edit} setEdit={setEdit} reload={load} toast={toast} /> : null}
      {kind === 'traveller' ? <Traveller d={d} edit={edit} setEdit={setEdit} reload={load} toast={toast} /> : null}
      <ProfileHistory kind={kind} id={id} d={d} />
    </ScrollView>
  );
}

type P = { d: any; edit: boolean; setEdit: (v: boolean) => void; reload: () => void; toast: (m: string) => void };

function Link({ text, onPress, testID }: { text: string; onPress: () => void; testID?: string }) {
  return <Pressable onPress={onPress} accessibilityRole="link" hitSlop={6} testID={testID}><Text style={{ color: C.primary, fontWeight: '700' }}>{text}</Text></Pressable>;
}
function Head({ title, action, onAction, testID }: { title: string; action?: string; onAction?: () => void; testID?: string }) {
  return (
    <View style={{ flexDirection: 'row', alignItems: 'center', marginBottom: 6 }}>
      <H2 style={{ flex: 1, marginBottom: 0 }}>{title}</H2>
      {action && onAction ? <Link text={action} onPress={onAction} testID={testID} /> : null}
    </View>
  );
}
function Bookings({ b }: { b: any }) {
  return (
    <Card>
      <H2>Bookings · {b?.count || 0}</H2>
      {(b?.recent || []).length ? b.recent.map((x: any) => (
        <Pressable key={x.id} onPress={() => router.push({ pathname: '/trip', params: { id: String(x.id) } })} accessibilityRole="button" style={{ paddingVertical: 8 }}>
          <Text style={{ color: C.primary, fontWeight: '700' }}>{x.booking_code || `#${x.id}`}</Text>
          <Muted>{SERVICES[MODULE_TO_SVC[x.module]]?.label || x.module} · {statusText(x.status)} · {money(x.total_amount, x.currency)}</Muted>
        </Pressable>
      )) : <Muted>No bookings yet.</Muted>}
    </Card>
  );
}
function DeleteCard({ name, what, onDelete, extra }: { name: string; what: string; onDelete: (typed: string) => Promise<void>; extra?: React.ReactNode }) {
  const [typed, setTyped] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState('');
  return (
    <Card testID="profile-delete">
      <H2>Delete</H2>
      <Muted style={{ marginBottom: 8 }}>This removes {what}. To confirm, type {name} below.</Muted>
      <Input label="Type the name to confirm" value={typed} onChangeText={setTyped} autoCapitalize="none" testID="profile-delete-name" />
      {msg ? <Text style={{ color: C.err, marginBottom: 8 }}>{msg}</Text> : null}
      <Button kind="danger" title="Delete for good" busy={busy} testID="profile-delete-go" onPress={async () => {
        if (typed.trim() !== name.trim()) { setMsg('Type the name exactly as shown to confirm.'); return; }
        setBusy(true); setMsg('');
        try { await onDelete(typed); } catch (e: any) { setMsg(e.message); }
        setBusy(false);
      }} />
      {extra}
    </Card>
  );
}

function Account({ d, edit, setEdit, reload, toast }: P) {
  const det = d.details || {}, can = d.can || {}, m = d.money || {};
  const [f, setF] = useState<any>({});
  const [busy, setBusy] = useState(false);
  const [on, setOn] = useState<string[]>(d.services?.on || []);
  useEffect(() => { setF({ name: d.name, legal_name: det.legal_name || '', support_email: det.support_email || '', support_phone: det.support_phone || '', business_address: det.business_address || '', business_registration_no: det.business_registration_no || '', pan: det.pan || '' }); setOn(d.services?.on || []); }, [d]);

  async function save() {
    setBusy(true);
    try {
      const body: Record<string, any> = {};
      Object.keys(f).forEach((k) => { body[k] = f[k].trim() === '' && k !== 'name' ? null : f[k].trim(); });
      await api('PUT', `/admin/profiles/accounts/${d.id}`, body); toast('Account details saved'); reload();
    } catch (e: any) { toast(e.message); }
    setBusy(false);
  }
  async function saveServices() {
    if (!on.length) { toast('Keep at least one service on, or suspend the account instead.'); return; }
    setBusy(true);
    try { await api('PUT', `/admin/accounts/${d.id}`, { services: on.length === d.services.all.length ? null : on }); toast('Services saved'); }
    catch (e: any) { toast(e.message); }
    setBusy(false);
  }
  async function status(next: string) {
    setBusy(true);
    try { await api('PUT', `/admin/accounts/${d.id}`, { status: next }); toast(next === 'active' ? 'Account activated' : 'Account suspended'); reload(); }
    catch (e: any) { toast(e.message); }
    setBusy(false);
  }
  const fields: [string, string][] = [['name', 'Name'], ['legal_name', 'Legal name'], ['support_email', 'Support email'], ['support_phone', 'Support phone'], ['business_address', 'Address'], ['business_registration_no', 'Registration no.'], ['pan', 'PAN']];

  return (
    <View>
      <Card testID="profile-details">
        <Head title="Details" action={can.edit && !edit ? 'Edit' : undefined} onAction={() => setEdit(true)} testID="profile-edit" />
        {edit ? (
          <View>
            {fields.map(([k, l]) => <Input key={k} label={l} value={f[k] || ''} onChangeText={(v) => setF({ ...f, [k]: v })} autoCapitalize={k === 'pan' ? 'characters' : k === 'support_email' ? 'none' : 'sentences'} testID={`profile-${k}`} />)}
            <View style={{ flexDirection: 'row', gap: 8 }}>
              <Button title="Save" onPress={save} busy={busy} style={{ flex: 1 }} testID="profile-save" />
              <Button kind="ghost" title="Cancel" onPress={() => setEdit(false)} style={{ flex: 1 }} />
            </View>
          </View>
        ) : (
          <View>
            {fields.slice(1).map(([k, l]) => det[k] ? <Row key={k} label={l} value={String(det[k])} /> : null)}
            {det.custom_domain || det.subdomain ? <Row label="Website" value={det.custom_domain || det.subdomain} /> : null}
            {d.parent ? <Row label="Under" value={d.parent.name} /> : null}
            {det.created_at ? <Row label="Since" value={fmtDate(det.created_at)} /> : null}
          </View>
        )}
      </Card>
      <Card>
        <H2>Money</H2>
        <Row label="Wallet" value={money(Math.max(0, m.balance || 0))} />
        <Row label="Credit limit" value={m.credit_limit > 0 ? money(m.credit_limit) : '—'} />
        <Row label="Credit used" value={m.credit_used > 0 ? money(m.credit_used) : '—'} />
      </Card>
      <Card testID="profile-services">
        <H2>Services</H2>
        {(d.services?.all || []).map((k: string) => (
          <View key={k} style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 4 }}>
            <Text style={{ flex: 1, color: C.ink }}>{SERVICES[MODULE_TO_SVC[k] || k]?.label || label({}, k)}</Text>
            <Switch value={on.includes(k)} disabled={!can.edit} onValueChange={(v) => setOn(v ? [...on, k] : on.filter((x) => x !== k))} accessibilityLabel={`${k} on or off`} testID={`svc-${k}`} />
          </View>
        ))}
        {can.edit ? <Button kind="soft" small title="Save services" onPress={saveServices} busy={busy} style={{ marginTop: 8 }} testID="profile-services-save" /> : null}
      </Card>
      <Bookings b={d.bookings} />
      <Card>
        <H2>Logins · {(d.users || []).length}</H2>
        {(d.users || []).map((u: any) => (
          <Pressable key={u.id} onPress={() => openProfile('user', u.id)} accessibilityRole="button" style={{ paddingVertical: 8 }} testID="profile-login">
            <Text style={{ color: C.primary, fontWeight: '700' }}>{u.name}</Text>
            <Muted>{label(ROLE_LABEL, u.role)} · {statusText(u.status)}</Muted>
          </Pressable>
        ))}
        {can.manage_users ? <Muted style={{ marginTop: 6 }}>Add logins in the partner portal, under Users.</Muted> : null}
      </Card>
      {(d.sub_accounts || []).length ? (
        <Card>
          <H2>Accounts under it · {d.sub_accounts.length}</H2>
          {d.sub_accounts.map((x: any) => (
            <Pressable key={x.id} onPress={() => openProfile('account', x.id)} accessibilityRole="button" style={{ paddingVertical: 8 }}>
              <Text style={{ color: C.primary, fontWeight: '700' }}>{x.name}</Text>
              <Muted>{label(TYPE_LABEL, x.type)} · {statusText(x.status)}</Muted>
            </Pressable>
          ))}
        </Card>
      ) : null}
      {can.edit ? (
        <Card>
          <H2>Account status</H2>
          <Muted style={{ marginBottom: 8 }}>{d.status === 'active' ? 'Suspending stops its logins from signing in and booking. Its bookings and money stay as they are.' : 'Activating lets its logins sign in and book again.'}</Muted>
          <Button kind={d.status === 'active' ? 'danger' : 'primary'} title={d.status === 'active' ? 'Suspend account' : 'Activate account'} busy={busy} onPress={() => status(d.status === 'active' ? 'suspended' : 'active')} testID="profile-status" />
        </Card>
      ) : null}
      {can.delete ? <DeleteCard name={d.name} what="this account and its logins" onDelete={async (typed) => { await api('DELETE', `/admin/profiles/accounts/${d.id}`, { confirm_name: typed }); toast('Account deleted'); router.back(); }} /> : null}
    </View>
  );
}

function Login({ d, edit, setEdit, reload, toast }: P) {
  const det = d.details || {}, can = d.can || {};
  const [f, setF] = useState<any>({});
  const [busy, setBusy] = useState(false);
  const [offerOff, setOfferOff] = useState(false);
  useEffect(() => { setF({ name: d.name || '', email: det.email || '', phone: det.phone || '', status: d.status }); }, [d]);
  async function save() {
    setBusy(true);
    try {
      const body: Record<string, any> = {};
      if (f.name.trim() !== d.name) body.name = f.name.trim();
      if (f.email.trim() !== (det.email || '')) body.email = f.email.trim();
      if (f.phone.trim() !== (det.phone || '')) body.phone = f.phone.trim() || null;
      if (f.status !== d.status) body.status = f.status;
      if (Object.keys(body).length) { await api('PUT', `/tenants/${d.account.id}/users/${d.id}`, body); toast('Login saved'); }
      reload();
    } catch (e: any) { toast(e.message); }
    setBusy(false);
  }
  return (
    <View>
      <Card testID="profile-details">
        <Head title="Details" action={can.edit && d.account && !edit ? 'Edit' : undefined} onAction={() => setEdit(true)} testID="profile-edit" />
        {edit ? (
          <View>
            <Input label="Name" value={f.name} onChangeText={(v) => setF({ ...f, name: v })} testID="profile-name" />
            <Input label="Email" value={f.email} onChangeText={(v) => setF({ ...f, email: v })} autoCapitalize="none" keyboardType="email-address" testID="profile-email" />
            <PhoneField label="Mobile" value={f.phone || ''} onChange={(v) => setF({ ...f, phone: v })} testID="profile-phone" />
            <Choice label="Status" value={f.status} options={[['active', 'Active'], ['suspended', 'Suspended'], ['deactivated', 'Deactivated'], ['invited', 'Invited']]} onChange={(v) => setF({ ...f, status: v })} testID="profile-status-choice" />
            <View style={{ flexDirection: 'row', gap: 8 }}>
              <Button title="Save" onPress={save} busy={busy} style={{ flex: 1 }} testID="profile-save" />
              <Button kind="ghost" title="Cancel" onPress={() => setEdit(false)} style={{ flex: 1 }} />
            </View>
          </View>
        ) : (
          <View>
            {det.email ? <Row label="Email" value={det.email} /> : null}
            {det.phone ? <Row label="Phone" value={det.phone} /> : null}
            {d.account ? (
              <View style={{ flexDirection: 'row', paddingVertical: 6 }}>
                <Muted style={{ flex: 1 }}>Account</Muted>
                {d.account.type !== 'master' ? <Link text={d.account.name} onPress={() => openProfile('account', d.account.id)} /> : <Text style={{ color: C.ink }}>{d.account.name}</Text>}
              </View>
            ) : null}
            <Row label="Last sign-in" value={det.last_login_at ? fmtDate(det.last_login_at.slice(0, 10)) : 'Never'} />
            <Row label="Two-step sign-in" value={det.two_factor ? 'On' : 'Off'} />
            <Row label="Saved travellers" value={String(d.saved_travellers || 0)} />
          </View>
        )}
      </Card>
      {d.money ? (
        <Card>
          <H2>Wallet</H2>
          <Row label="Balance" value={money(d.money.balance, d.money.currency)} />
          <Row label="Credit limit" value={d.money.credit_limit > 0 ? money(d.money.credit_limit, d.money.currency) : '—'} />
        </Card>
      ) : null}
      <Bookings b={d.bookings} />
      {can.delete && d.account ? (
        <DeleteCard name={d.name} what="this login" onDelete={async () => {
          try { await api('DELETE', `/admin/profiles/users/${d.id}`); toast('Login deleted'); router.back(); }
          catch (e: any) { if (e.status === 422 && d.status !== 'deactivated') setOfferOff(true); throw e; }
        }} extra={offerOff ? <Button kind="ghost" title="Deactivate instead" style={{ marginTop: 8 }} testID="profile-deactivate" onPress={async () => {
          try { await api('PUT', `/tenants/${d.account.id}/users/${d.id}`, { status: 'deactivated' }); toast('Login deactivated'); reload(); } catch (e: any) { toast(e.message); }
        }} /> : null} />
      ) : null}
    </View>
  );
}

function Traveller({ d, edit, setEdit, reload, toast }: P) {
  const det = d.details || {}, can = d.can || {}, b = d.booking || {};
  const [f, setF] = useState<any>({});
  const [busy, setBusy] = useState(false);
  useEffect(() => { setF({ title: det.title || '', first_name: det.first_name || '', last_name: det.last_name || '', dob: det.dob || '', nationality: det.nationality || '', passport_number: '', passport_expiry_date: det.passport_expiry_date || '', passport_country: det.passport_country || '' }); }, [d]);
  async function save() {
    setBusy(true);
    try {
      const body: Record<string, any> = {};
      Object.keys(f).forEach((k) => {
        const v = String(f[k] || '').trim(), was = det[k] == null ? '' : String(det[k]);
        if (k === 'passport_number') { if (v) body[k] = v.toUpperCase(); return; }
        if (v !== was) body[k] = v === '' && k !== 'first_name' ? null : v;
      });
      if (Object.keys(body).length) { await api('PUT', `/admin/profiles/travellers/${d.id}`, body); toast('Traveller saved'); }
      reload();
    } catch (e: any) { toast(e.message); }
    setBusy(false);
  }
  return (
    <View>
      <Card testID="profile-details">
        <Head title="Details" action={can.edit && !edit ? 'Edit' : undefined} onAction={() => setEdit(true)} testID="profile-edit" />
        {edit ? (
          <View>
            <Input label="Title" value={f.title} onChangeText={(v) => setF({ ...f, title: v })} />
            <Input label="First name" value={f.first_name} onChangeText={(v) => setF({ ...f, first_name: v })} testID="profile-first-name" />
            <Input label="Last name" value={f.last_name} onChangeText={(v) => setF({ ...f, last_name: v })} />
            <Input label="Date of birth (YYYY-MM-DD)" value={f.dob} onChangeText={(v) => setF({ ...f, dob: v })} />
            <Input label="Nationality" value={f.nationality} onChangeText={(v) => setF({ ...f, nationality: v })} />
            <Input label={`Passport number (empty keeps ${det.passport_number || 'none'})`} value={f.passport_number} onChangeText={(v) => setF({ ...f, passport_number: v })} autoCapitalize="characters" />
            <Input label="Passport expiry (YYYY-MM-DD)" value={f.passport_expiry_date} onChangeText={(v) => setF({ ...f, passport_expiry_date: v })} />
            <Input label="Passport country" value={f.passport_country} onChangeText={(v) => setF({ ...f, passport_country: v })} />
            <View style={{ flexDirection: 'row', gap: 8 }}>
              <Button title="Save" onPress={save} busy={busy} style={{ flex: 1 }} testID="profile-save" />
              <Button kind="ghost" title="Cancel" onPress={() => setEdit(false)} style={{ flex: 1 }} />
            </View>
          </View>
        ) : (
          <View>
            {det.dob ? <Row label="Date of birth" value={fmtDate(det.dob) + (det.age != null ? ` (${det.age} yrs)` : '')} /> : null}
            {det.gender ? <Row label="Gender" value={label({}, det.gender)} /> : null}
            {det.nationality ? <Row label="Nationality" value={det.nationality} /> : null}
            {det.passport_number ? <Row label="Passport" value={det.passport_number} /> : null}
            {det.passport_expiry_date ? <Row label="Passport expiry" value={fmtDate(det.passport_expiry_date)} /> : null}
            {det.seat_number ? <Row label="Seat" value={det.seat_number} /> : null}
            {!can.edit && can.edit_note ? <Muted style={{ marginTop: 6 }}>{can.edit_note}</Muted> : null}
          </View>
        )}
      </Card>
      <Card>
        <H2>This booking</H2>
        <View style={{ flexDirection: 'row', paddingVertical: 6 }}>
          <Muted style={{ flex: 1 }}>Booking</Muted>
          <Link text={b.booking_code || `#${b.id}`} onPress={() => router.push({ pathname: '/trip', params: { id: String(b.id) } })} />
        </View>
        <Row label="Status" value={statusText(b.status)} />
        {d.booked_by ? (
          <View style={{ flexDirection: 'row', paddingVertical: 6 }}>
            <Muted style={{ flex: 1 }}>Booked by</Muted>
            <Link text={d.booked_by.name} onPress={() => openProfile('user', d.booked_by.id)} />
          </View>
        ) : null}
      </Card>
      <Card>
        <H2>Other trips · {(d.other_trips || []).length}</H2>
        {(d.other_trips || []).length ? d.other_trips.map((t: any) => (
          <Pressable key={t.booking_id} onPress={() => router.push({ pathname: '/trip', params: { id: String(t.booking_id) } })} accessibilityRole="button" style={{ paddingVertical: 8 }}>
            <Text style={{ color: C.primary, fontWeight: '700' }}>{t.booking_code || `#${t.booking_id}`}</Text>
            <Muted>{SERVICES[MODULE_TO_SVC[t.module]]?.label || t.module} · {statusText(t.status)}{t.travel_date_start ? ` · ${fmtDate(t.travel_date_start)}` : ''}</Muted>
          </Pressable>
        )) : <Muted>No other trips with the same name and date of birth.</Muted>}
      </Card>
    </View>
  );
}
