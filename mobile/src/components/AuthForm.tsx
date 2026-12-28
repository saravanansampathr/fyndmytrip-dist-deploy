// Sign in (password or one-time code), create an account, or reset a
// forgotten password. One form used in two places:
//   - the full Sign in screen (app/login.tsx), opened from booking steps;
//   - straight inside the Account, My Trips, Wallet and Dashboard tabs when
//     nobody is signed in (InlineAuth below), so signing in or signing up
//     takes one tap less: the form is already there, no "Sign in" button
//     that opens another screen first.
import React, { useEffect, useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import * as WebBrowser from 'expo-web-browser';
import { api } from '../api';
import { useApp } from '../store';
import { isPartner, ROLE_LABEL } from '../roles';
import { REPLACES_OLD_APP, WEBSITE_URL } from '../config';
import { Button, Card, H2, Input, Muted, Segmented } from './ui';
import { C } from '../theme';

export type AuthMode = 'login' | 'register' | 'forgot' | 'reset' | 'otp';
export type AuthWho = 'customer' | 'partner';

/** The form's state and actions. `onSignedIn` runs after a successful sign-in or sign-up. */
export function useAuthFlow(opts: { mode?: string; who?: string; onSignedIn: (user: any, who: AuthWho) => void }) {
  const { signIn, toast, brand } = useApp();
  const [who, setWhoState] = useState<AuthWho>(opts.who === 'partner' ? 'partner' : 'customer');
  const [mode, setMode] = useState<AuthMode>((['login', 'register', 'forgot', 'reset', 'otp'].includes(String(opts.mode)) ? opts.mode : 'login') as AuthMode);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [need2fa, setNeed2fa] = useState(false);
  // Login with OTP: email or mobile, then the 6-digit code we send.
  const [otpLogin, setOtpLogin] = useState('');
  const [otpSent, setOtpSent] = useState(false);
  const [tfa, setTfa] = useState('');
  const [resendIn, setResendIn] = useState(0);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (resendIn <= 0) return;
    const t = setTimeout(() => setResendIn((n) => n - 1), 1000);
    return () => clearTimeout(t);
  }, [resendIn]);

  const setWho = (v: AuthWho) => { setWhoState(v); if (v === 'partner' && mode === 'register') setMode('login'); };

  const done = async (r: any) => {
    await signIn(r.token, r.user);
    const p = isPartner(r.user);
    toast(`Welcome, ${String(r.user?.name || '').split(' ')[0]}!${p ? ` Signed in as ${ROLE_LABEL[r.user.role] || 'partner'}.` : ''}`);
    opts.onSignedIn(r.user, who);
  };

  const sendOtp = async () => {
    const r = await api('POST', '/auth/otp/request', { login: otpLogin.trim() });
    toast(r?.message || 'We have sent you a 6-digit code.');
    setCode(''); setOtpSent(true); setResendIn(Number(r?.resend_after) || 60);
  };

  const submit = async () => {
    setBusy(true);
    try {
      if (mode === 'otp') {
        if (!otpSent) await sendOtp();
        else {
          const r = await api('POST', '/auth/otp/verify', { login: otpLogin.trim(), code: code.trim(), two_factor_code: need2fa ? tfa.trim() : undefined });
          await done(r);
        }
      } else if (mode === 'login') {
        const r = await api('POST', '/auth/login', { email: email.trim(), password, two_factor_code: need2fa ? code.trim() : undefined });
        await done(r);
      } else if (mode === 'register') {
        const r = await api('POST', '/auth/register', { name: name.trim(), email: email.trim(), phone: phone.trim() || undefined, password, password_confirmation: password });
        await done(r);
      } else if (mode === 'forgot') {
        const r = await api('POST', '/auth/forgot-password', { email: email.trim() });
        toast(r?.message || 'If that email has an account, we have sent a reset code.');
        setPassword(''); setCode(''); setMode('reset');
      } else {
        // The code from the email, then straight in with the new password.
        // Codes are upper case; people often paste or type them in lower case.
        await api('POST', '/auth/reset-password', { email: email.trim(), token: code.trim().toUpperCase(), password, password_confirmation: password });
        // The code is used up now: anything that goes wrong from here (2FA
        // asked, network) continues on the sign-in form with the new password.
        setCode(''); setMode('login');
        toast('Password changed. Signing you in.');
        const r = await api('POST', '/auth/login', { email: email.trim(), password });
        await done(r);
      }
    } catch (e: any) {
      if (e.body?.two_factor_required) { setNeed2fa(true); toast(e.body?.two_factor_method === 'email' ? e.body.message : 'Enter the 6-digit code from your authenticator app.'); }
      else {
        if (typeof e.body?.resend_after === 'number') setResendIn(e.body.resend_after);
        toast(e.message);
      }
    }
    setBusy(false);
  };

  const resend = async () => {
    setBusy(true);
    try { await sendOtp(); } catch (e: any) { if (typeof e.body?.resend_after === 'number') setResendIn(e.body.resend_after); toast(e.message); }
    setBusy(false);
  };
  const toOtp = () => { setOtpLogin((v) => v || email.trim()); setOtpSent(false); setCode(''); setNeed2fa(false); setMode('otp'); };
  const toPassword = () => { setCode(''); setNeed2fa(false); setMode('login'); };

  const P = who === 'partner';
  const title = mode === 'login' ? (P ? 'Partner sign in' : 'Welcome back') : mode === 'otp' ? 'Sign in with a code' : mode === 'register' ? 'Create your account' : mode === 'reset' ? 'Set a new password' : 'Reset your password';
  const subtitle = mode === 'forgot' ? 'We will email you a code to set a new password.' : mode === 'reset' ? 'Enter the code from the email and choose a new password.' : P ? 'Agents, sub-agents, white-label and API partners and their staff. Same login as the partner portal.' : mode === 'register' ? 'Book faster, keep all your trips in one place and earn refunds to your wallet.' : `Sign in to ${brand.name} to see your trips and wallet.`;

  return {
    who, setWho, mode, setMode, name, setName, email, setEmail, phone, setPhone, password, setPassword, code, setCode,
    need2fa, setNeed2fa, otpLogin, setOtpLogin, otpSent, setOtpSent, tfa, setTfa, resendIn, busy, submit, resend, toOtp, toPassword,
    P, title, subtitle,
  };
}
export type AuthFlow = ReturnType<typeof useAuthFlow>;

/** Customer / Partner switch. */
export function WhoSwitch({ flow, dark }: { flow: AuthFlow; dark?: boolean }) {
  return <Segmented dark={dark} value={flow.who} options={[['customer', 'Customer'], ['partner', 'Partner / Agent']]} onChange={(v) => flow.setWho(v as AuthWho)} testID="auth-who" />;
}

/** The form card and the notes under it. */
export function AuthFields({ flow }: { flow: AuthFlow }) {
  const f = flow;
  const { mode, P } = f;
  return (
    <>
      <Card>
        {f.who === 'customer' && (mode === 'login' || mode === 'register') ? <View style={{ marginBottom: 14 }}><Segmented value={mode} options={[['login', 'Sign in'], ['register', 'Create account']]} onChange={(v) => f.setMode(v as AuthMode)} testID="auth-mode" /></View> : null}
        {mode === 'forgot' ? <Muted style={{ marginBottom: 12 }}>Enter your email and we will send you a code to set a new password.</Muted> : null}
        {mode === 'reset' ? <Muted style={{ marginBottom: 12 }}>We have emailed a reset code to {f.email.trim() || 'you'} if it has an account. Enter it with your new password.</Muted> : null}
        {mode === 'register' ? <Input label="Full name" icon="person-outline" value={f.name} onChangeText={f.setName} autoComplete="name" testID="a-name" /> : null}
        {mode === 'otp' ? <>
          <Muted style={{ marginBottom: 12 }}>{f.otpSent ? `Enter the 6-digit code we sent${/@/.test(f.otpLogin) ? ` to ${f.otpLogin.trim()}` : ' by SMS and to the email on your account'}. It works once and expires in 10 minutes.` : 'No password needed. Enter the email or mobile number on your account and we will send you a one-time code.'}</Muted>
          <Input label="Email or mobile number" icon="person-circle-outline" value={f.otpLogin} onChangeText={(v) => { f.setOtpLogin(v); if (f.otpSent) { f.setOtpSent(false); f.setCode(''); } }} autoCapitalize="none" autoCorrect={false} autoComplete="username" testID="a-otp-login" />
          {f.otpSent ? <Input label="6-digit code" icon="keypad-outline" value={f.code} onChangeText={(v) => f.setCode(v.replace(/\D/g, ''))} keyboardType="number-pad" autoComplete="one-time-code" textContentType="oneTimeCode" maxLength={6} testID="a-otp-code" /> : null}
          {f.otpSent && f.need2fa ? <Input label="Code from your authenticator app" icon="shield-checkmark-outline" value={f.tfa} onChangeText={f.setTfa} keyboardType="number-pad" maxLength={11} testID="a-otp-2fa" /> : null}
        </> : <Input label="Email" icon="mail-outline" value={f.email} onChangeText={f.setEmail} keyboardType="email-address" autoCapitalize="none" autoComplete="email" testID="a-email" />}
        {mode === 'register' ? <Input label="Mobile (optional)" icon="call-outline" value={f.phone} onChangeText={f.setPhone} keyboardType="phone-pad" placeholder="+91" testID="a-phone" /> : null}
        {mode === 'reset' ? <Input label="Reset code from the email" icon="keypad-outline" value={f.code} onChangeText={f.setCode} autoCapitalize="characters" autoComplete="one-time-code" maxLength={12} testID="a-reset-code" /> : null}
        {mode !== 'forgot' && mode !== 'otp' ? <Input label={mode === 'register' || mode === 'reset' ? 'Choose a password (8+ characters)' : 'Password'} icon="lock-closed-outline" value={f.password} onChangeText={f.setPassword} secureTextEntry autoComplete={mode === 'login' ? 'current-password' : 'new-password'} testID="a-password" onSubmitEditing={f.submit} returnKeyType="go" /> : null}
        {f.need2fa && mode === 'login' ? <Input label="6-digit code" icon="keypad-outline" value={f.code} onChangeText={f.setCode} keyboardType="number-pad" maxLength={8} testID="a-2fa" /> : null}
        <Button kind={P ? 'dark' : 'primary'} title={mode === 'otp' ? (f.otpSent ? 'Verify and sign in' : 'Send code') : mode === 'login' ? 'Sign in' : mode === 'register' ? 'Create account' : mode === 'reset' ? 'Set password and sign in' : 'Send reset code'} busy={f.busy} onPress={f.submit} testID="a-submit" />
        {mode === 'login' ? <Button kind="ghost" title="Login with OTP instead" icon="chatbubble-ellipses-outline" onPress={f.toOtp} style={{ marginTop: 10 }} testID="a-use-otp" /> : null}
        {mode === 'login' ? <Button kind="link" title="Forgot password?" onPress={() => f.setMode('forgot')} style={{ marginTop: 8, alignSelf: 'center' }} testID="a-forgot" /> : null}
        {mode === 'otp' && f.otpSent ? <Button kind="link" title={f.resendIn > 0 ? `Send a new code in ${f.resendIn}s` : 'Send a new code'} disabled={f.resendIn > 0 || f.busy} onPress={f.resend} style={{ marginTop: 8, alignSelf: 'center' }} testID="a-otp-resend" /> : null}
        {mode === 'otp' ? <Button kind="link" title="Sign in with password instead" onPress={f.toPassword} style={{ marginTop: 4, alignSelf: 'center' }} testID="a-use-password" /> : null}
        {mode === 'reset' ? <Button kind="link" title="Send a new code" onPress={() => f.setMode('forgot')} style={{ marginTop: 8, alignSelf: 'center' }} testID="a-resend" /> : null}
        {mode === 'forgot' || mode === 'reset' ? <Button kind="link" title="Back to sign in" onPress={() => f.setMode('login')} style={{ marginTop: 4, alignSelf: 'center' }} testID="a-back-login" /> : null}
        {mode === 'register' ? (
          <Text style={{ color: C.muted, fontSize: 12, lineHeight: 17, textAlign: 'center', marginTop: 12 }} testID="a-terms">
            By creating an account you agree to our{' '}
            <Text style={{ color: C.primary, fontWeight: '700' }} onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/terms-and-conditions`)}>Terms</Text> and{' '}
            <Text style={{ color: C.primary, fontWeight: '700' }} onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/privacy-policy`)}>Privacy policy</Text>.
          </Text>
        ) : null}
      </Card>
      {REPLACES_OLD_APP && (mode === 'login' || mode === 'otp') ? (
        // FyndMyTrip's own app replaced an older one in the same store
        // listing: customers who come from it sign in with the same email.
        <View style={{ flexDirection: 'row', gap: 10, alignItems: 'flex-start', padding: 4, marginBottom: 6 }} testID="old-app-note">
          <Ionicons name="sparkles-outline" size={18} color={C.muted} />
          <Muted style={{ flex: 1 }}>Used the earlier FyndMyTrip app or website? Your trips and wallet are here. Sign in with the same email or mobile: tap "Login with OTP" for a one-time code, or "Forgot password?" to set a new password.</Muted>
        </View>
      ) : null}
      {P ? (
        <Card>
          <H2>New travel agent?</H2>
          <Muted style={{ marginBottom: 12 }}>Create your agent account with your PAN, GSTIN (optional) and KYC documents. Once we verify them you get your wallet, credit and B2B fares, and you can sign in here.</Muted>
          <Button kind="ghost" title="Create agent account" icon="briefcase-outline" onPress={() => WebBrowser.openBrowserAsync(`${WEBSITE_URL}/agent-signup`)} testID="become-partner" />
        </Card>
      ) : (
        <View>
          <View style={{ flexDirection: 'row', gap: 10, alignItems: 'center', padding: 4 }}>
            <Ionicons name="flash-outline" size={18} color={C.muted} />
            <Muted style={{ flex: 1 }}>Booking flights, hotels, buses or holidays? You can also book as a guest without an account.</Muted>
          </View>
          {mode === 'register' ? (
            <Pressable onPress={() => { f.setWho('partner'); f.setMode('login'); f.setNeed2fa(false); }} testID="agent-register-link" style={{ flexDirection: 'row', gap: 10, alignItems: 'center', padding: 4, marginTop: 8 }}>
              <Ionicons name="briefcase-outline" size={18} color={C.navy} />
              <Text style={{ flex: 1, color: C.navy, fontWeight: '700' }}>Are you a travel agent? Create an agent account</Text>
              <Ionicons name="chevron-forward" size={16} color={C.navy} />
            </Pressable>
          ) : null}
        </View>
      )}
    </>
  );
}

/**
 * The sign-in form placed straight on a tab (Account, My Trips, Wallet,
 * Dashboard) when nobody is signed in. `note` says what signing in shows on
 * that tab; after sign-in the tab simply re-renders signed in.
 */
export function InlineAuth({ note, who, testID, onSignedIn }: { note?: string; who?: AuthWho; testID?: string; onSignedIn?: (user: any, who: AuthWho) => void }) {
  const flow = useAuthFlow({ who, onSignedIn: (u, w) => onSignedIn?.(u, w) });
  return (
    <View testID={testID}>
      <View style={{ marginBottom: 12 }}>
        <Text style={{ fontSize: 22, fontWeight: '800', color: C.ink, letterSpacing: -0.3 }} accessibilityRole="header">{flow.title}</Text>
        <Muted style={{ marginTop: 4 }}>{flow.mode === 'login' && !flow.P && note ? note : flow.subtitle}</Muted>
      </View>
      <View style={{ marginBottom: 12 }}><WhoSwitch flow={flow} /></View>
      <AuthFields flow={flow} />
    </View>
  );
}
