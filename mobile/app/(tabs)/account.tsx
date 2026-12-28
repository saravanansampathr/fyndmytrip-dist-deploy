// Account: profile header, grouped settings (currency, help, legal), sign
// out and delete account (Apple and Google require in-app deletion).
import React, { useCallback, useState } from 'react';
import { Alert, Platform, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, useFocusEffect } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';
import { Ionicons } from '@expo/vector-icons';
import Constants from 'expo-constants';
import { api } from '../../src/api';
import { useApp } from '../../src/store';
import { money } from '../../src/money';
import { TEST_AVAILABLE, WEBSITE_URL } from '../../src/config';
import { ROLE_LABEL, isPartner } from '../../src/roles';
import { Button, Input, ListItem, Muted } from '../../src/components/ui';
import { Sheet } from '../../src/components/Sheet';
import { TabHeader } from '../../src/components/Header';
import { InlineAuth } from '../../src/components/AuthForm';
import { C, elevate } from '../../src/theme';

// Who sees the Test mode row: the platform's own team.
const TEAM_ROLES = ['super_admin', 'staff', 'partner_admin'];

const CUR_NAME: Record<string, string> = { INR: 'Indian rupee', USD: 'US dollar', EUR: 'Euro', GBP: 'British pound', AED: 'UAE dirham', SGD: 'Singapore dollar', AUD: 'Australian dollar', SAR: 'Saudi riyal', CAD: 'Canadian dollar', JPY: 'Japanese yen' };

function Group({ title, children }: { title?: string; children: React.ReactNode }) {
  return (
    <View style={{ marginBottom: 18 }}>
      {title ? <Text style={st.gt}>{title}</Text> : null}
      <View style={[st.group, elevate(1)]}>{children}</View>
    </View>
  );
}

export default function Account() {
  const { user, partner, signOut, currency, currencies, setCurrency, toast, brand, testMode, setTestMode } = useApp();
  // Test mode: tap the version line 7 times (for the team checking test fares).
  const [taps, setTaps] = useState(0);
  const askTestMode = () => {
    const on = !testMode;
    const go = () => { setTestMode(on).then(() => toast(on ? 'Test mode on: demo fares from the demo site.' : 'Test mode off: live fares again.')); };
    const text = on ? 'The app will show the demo site\'s test flights, hotels and other fares. Nothing booked there is real. You will be signed out.' : 'The app goes back to live fares. You will be signed out of the demo site.';
    if (Platform.OS === 'web') { if (window.confirm(text)) go(); return; }
    Alert.alert(on ? 'Turn on test mode?' : 'Turn off test mode?', text, [{ text: 'Not now', style: 'cancel' }, { text: on ? 'Turn on' : 'Turn off', onPress: go }]);
  };
  const tapVersion = () => {
    if (!TEST_AVAILABLE) return;
    const n = taps + 1;
    if (n >= 7) { setTaps(0); askTestMode(); } else setTaps(n);
  };
  const [wallet, setWallet] = useState<any>(null);
  const [del, setDel] = useState(false);
  const [curOpen, setCurOpen] = useState(false);
  const [pw, setPw] = useState('');
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false);

  useFocusEffect(useCallback(() => { if (user) api('GET', '/wallet').then((r) => setWallet(r.data)).catch(() => setWallet(null)); }, [user]));
  const open = (path: string) => WebBrowser.openBrowserAsync(`${WEBSITE_URL}${path}`);

  const deleteAccount = async () => {
    setBusy(true);
    try { const r = await api('POST', '/privacy/delete-account', { password: pw, confirm }); toast(r.message || 'Your account has been deleted.'); await signOut(); setDel(false); }
    catch (e: any) { toast(e.message); }
    setBusy(false);
  };

  return (
    <View style={{ flex: 1 }}>
      <TabHeader title="Account" />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }}>
        {user ? (
          <View style={[st.profile, elevate(1)]}>
            <View style={[st.avatar, partner && { backgroundColor: C.navy }]}><Text style={{ color: '#fff', fontWeight: '800', fontSize: 22 }}>{(user.name || '?').slice(0, 1).toUpperCase()}</Text></View>
            <View style={{ flex: 1 }}>
              <Text style={{ fontWeight: '800', fontSize: 18, color: C.ink }} testID="acct-name">{user.name}</Text>
              <Muted>{user.email}</Muted>
              {partner ? <View style={st.role}><Ionicons name="briefcase" size={11} color={C.navy} /><Text style={{ fontSize: 11, fontWeight: '700', color: C.navy }}>{ROLE_LABEL[String(user.role)] || 'Partner'}</Text></View> : null}
            </View>
          </View>
        ) : (
          // Signed out: the sign-in / sign-up form right here, no extra screen.
          <View style={{ marginBottom: 18 }}>
            <InlineAuth note="Sign in to see your trips, use your wallet and book faster." testID="acct-login" onSignedIn={(u, who) => { if (who === 'partner' && isPartner(u)) router.navigate('/partner'); }} />
          </View>
        )}

        {user ? (
          <Group>
            <ListItem icon="wallet-outline" title="Wallet" value={wallet ? money(wallet.balance ?? 0) : undefined} onPress={() => router.navigate('/wallet')} testID="acct-wallet" />
            <ListItem icon="briefcase-outline" title={partner ? 'Bookings' : 'My Trips'} onPress={() => router.navigate('/trips')} />
            <ListItem icon="notifications-outline" title="Notifications" onPress={() => router.push('/notifications')} last />
          </Group>
        ) : null}

        <Group title="Preferences">
          <ListItem icon="cash-outline" title="Currency" detail="Your card is charged in this currency at the day's rate." value={currency} onPress={() => setCurOpen(true)} testID="acct-currency" />
          <ListItem icon="language-outline" title="Language" value="English" last />
        </Group>

        <Group title="Help & information">
          <ListItem icon="chatbubbles-outline" title="Chat with us" detail="Bookings, searches, visas, or our team" onPress={() => router.push('/assistant')} testID="acct-assistant" />
          <ListItem icon="headset-outline" title="Contact us" onPress={() => open('/contact-us')} />
          <ListItem icon="business-outline" title="Partner with us" detail="For travel agents and businesses" onPress={() => open('/partners')} />
          <ListItem icon="document-text-outline" title="Terms of use" onPress={() => open('/terms-and-conditions')} />
          <ListItem icon="shield-checkmark-outline" title="Privacy policy" onPress={() => open('/privacy-policy')} />
          <ListItem icon="return-down-back-outline" title="Cancellation policy" onPress={() => open('/cancellation-policy')} />
          <ListItem icon="cash-outline" title="Refund policy" onPress={() => open('/refund-policy')} />
          <ListItem icon="chatbox-ellipses-outline" title="Grievance redressal" onPress={() => open('/grievance-redressal')} last />
        </Group>

        {user ? (
          <Group>
            <ListItem icon="log-out-outline" title="Sign out" onPress={signOut} testID="acct-logout" />
            <ListItem icon="trash-outline" danger title="Delete my account" onPress={() => setDel(true)} testID="acct-delete" last />
          </Group>
        ) : null}
        {testMode ? (
          <Group title="Testing">
            <ListItem icon="flask-outline" title="Test mode is on" detail="Demo fares from the demo site. Nothing booked is real." value="Turn off" onPress={askTestMode} testID="acct-test-off" last />
          </Group>
        ) : TEST_AVAILABLE && user && TEAM_ROLES.includes(String(user.role)) ? (
          // The team (FyndMyTrip staff and admins) can switch to the demo
          // site's test flights, hotels and other fares from here. Customers
          // never see this row (the 7 taps on the version line still work).
          <Group title="Testing">
            <ListItem icon="flask-outline" title="Test mode (demo fares)" detail="Show the demo site's test flights, hotels and other fares. You sign in again on the demo site." value="Turn on" onPress={askTestMode} testID="acct-test-on" last />
          </Group>
        ) : null}
        <Pressable onPress={tapVersion} accessibilityRole="text" testID="acct-version">
          <Muted style={{ textAlign: 'center', marginTop: 4 }}>{brand.name} · Version {Constants.expoConfig?.version}{testMode ? ' · Test mode' : ''}</Muted>
        </Pressable>
      </ScrollView>

      <Sheet open={curOpen} onClose={() => setCurOpen(false)} title="Show prices in" testID="cur-sheet">
        <ScrollView style={{ paddingHorizontal: 16 }}>
          {currencies.map((c) => (
            <Pressable key={c} testID={`cur-${c}`} accessibilityRole="radio" accessibilityState={{ checked: c === currency }} onPress={() => { setCurrency(c); setCurOpen(false); }} style={st.cur}>
              <Text style={{ width: 48, fontWeight: '800', color: C.ink }}>{c}</Text>
              <Text style={{ flex: 1, color: C.text }}>{CUR_NAME[c] || c}</Text>
              <Ionicons name={c === currency ? 'radio-button-on' : 'radio-button-off'} size={20} color={c === currency ? C.primary : C.faint} />
            </Pressable>
          ))}
          <View style={{ height: 8 }} />
        </ScrollView>
      </Sheet>

      <Sheet open={del} onClose={() => setDel(false)} title="Delete your account?">
        <ScrollView style={{ paddingHorizontal: 16 }} keyboardShouldPersistTaps="handled">
          <Muted style={{ marginBottom: 14 }}>Your login and personal details are removed. Booking and invoice records are kept for 8 years as tax law requires.</Muted>
          <Input label="Password" value={pw} onChangeText={setPw} secureTextEntry icon="lock-closed-outline" />
          <Input label="Type DELETE to confirm" value={confirm} onChangeText={setConfirm} autoCapitalize="characters" />
          <Button kind="danger" title="Delete account" busy={busy} onPress={deleteAccount} />
          <Button kind="link" title="Keep my account" onPress={() => setDel(false)} style={{ marginTop: 6 }} />
        </ScrollView>
      </Sheet>
    </View>
  );
}

const st = StyleSheet.create({
  profile: { flexDirection: 'row', gap: 14, alignItems: 'center', backgroundColor: '#fff', borderRadius: 18, padding: 16, marginBottom: 18 },
  avatar: { width: 56, height: 56, borderRadius: 28, backgroundColor: C.primary, alignItems: 'center', justifyContent: 'center' },
  role: { flexDirection: 'row', alignItems: 'center', gap: 4, alignSelf: 'flex-start', backgroundColor: '#e6eaf3', borderRadius: 6, paddingHorizontal: 7, paddingVertical: 2, marginTop: 4 },
  gt: { fontSize: 12, fontWeight: '700', color: C.muted, textTransform: 'uppercase', letterSpacing: 0.4, marginBottom: 8, marginLeft: 4 },
  group: { backgroundColor: '#fff', borderRadius: 16, overflow: 'hidden' },
  partnerCta: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: C.navy, borderRadius: 14, padding: 14, marginTop: 14 },
  cur: { flexDirection: 'row', alignItems: 'center', paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: C.hair },
});
