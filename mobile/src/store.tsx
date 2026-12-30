// App-wide state: who is signed in, the website brand, the display currency
// and a small toast. The booking in progress (search → pay) is kept in
// `flow`, a plain object, because each step only reads what the step
// before it wrote.
import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { Animated, StyleSheet, Text } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { getLocales, getCalendars } from 'expo-localization';
import { api, setToken, setUnauthorizedHandler, User } from './api';
import { secure, prefs } from './storage';
import { fx } from './money';
import { C } from './theme';
import { isPartner } from './roles';
import { APP_NAME, TEST_AVAILABLE, TEST_MODE, WHITE_LABEL, applyTestMode } from './config';
import { clearPass } from './botPass';

export const flow: {
  offers: Record<string, any[]>;
  query: Record<string, any>;
  pick: null | { svc: string; offer: any; query: any; extra: any; estimate: number };
  booking: null | { svc: string; booking: any; offer?: any };
  trips: Record<string, any>;
  /** Bus round trip: the return bus search, offered once the onward bus is booked. */
  busReturn?: Record<string, any> | null;
} = { offers: {}, query: {}, pick: null, booking: null, trips: {}, busReturn: null };

type Brand = { name: string; [k: string]: any };
type Ctx = {
  ready: boolean;
  user: User | null;          // a real signed-in account (never a guest session)
  partner: boolean;           // agent, sub-agent, white-label, API partner or staff
  hasSession: boolean;        // any token, guest or member
  brand: Brand;
  services: string[] | null; // services this account / site may sell (null = all)
  currency: string;
  currencies: string[];
  setCurrency: (c: string) => void;
  signIn: (token: string, user: User) => Promise<void>;
  signOut: () => Promise<void>;
  toast: (msg: string) => void;
  /** Test mode: the demo site's test fares (Dec 25 2026). */
  testMode: boolean;
  setTestMode: (on: boolean) => Promise<void>;
};

const AppCtx = createContext<Ctx>(null as any);
export const useApp = () => useContext(AppCtx);

const CUR = 'fyndmytrip_currency', TEST_KEY = 'fmt_test_mode';
// A sign-in on the demo (test mode) never mixes with the live sign-in.
const tokenKey = () => (TEST_MODE ? 'fmt_token_test' : 'fmt_token');
const userKey = () => (TEST_MODE ? 'fmt_user_test' : 'fmt_user');

export function AppProvider({ children }: { children: React.ReactNode }) {
  const [ready, setReady] = useState(false);
  const ins = useSafeAreaInsets();
  const [rawUser, setRawUser] = useState<User | null>(null);
  const [hasSession, setHasSession] = useState(false);
  const [brand, setBrand] = useState<Brand>({ name: APP_NAME });
  const [currency, setCur] = useState('INR');
  const [currencies, setCurrencies] = useState<string[]>(['INR']);
  const [services, setServices] = useState<string[] | null>(null);
  const [msg, setMsg] = useState('');
  const fade = useRef(new Animated.Value(0)).current;
  const timer = useRef<any>(null);

  const toast = useCallback((m: string) => {
    setMsg(m);
    Animated.timing(fade, { toValue: 1, duration: 150, useNativeDriver: false }).start();
    clearTimeout(timer.current);
    timer.current = setTimeout(() => Animated.timing(fade, { toValue: 0, duration: 250, useNativeDriver: false }).start(() => setMsg('')), 3800);
  }, [fade]);

  const clear = useCallback(async () => {
    setToken(null); setRawUser(null); setHasSession(false);
    await secure.del(tokenKey()); await secure.del(userKey());
  }, []);

  const signIn = useCallback(async (token: string, user: User) => {
    setToken(token); setRawUser(user); setHasSession(true);
    await secure.set(tokenKey(), token); await secure.set(userKey(), JSON.stringify(user));
  }, []);

  const signOut = useCallback(async () => {
    try { await api('POST', '/auth/logout'); } catch { /* token may already be gone */ }
    await clear();
  }, [clear]);

  const setCurrency = useCallback((c: string) => { fx.cur = c; setCur(c); prefs.set(CUR, c); }, []);

  const [testMode, setTestModeState] = useState(false);
  const [boot, setBoot] = useState(0);
  // Test mode: switch server, forget the other server's session, load again.
  const setTestMode = useCallback(async (on: boolean) => {
    await prefs.set(TEST_KEY, on ? '1' : '0');
    setToken(null); setRawUser(null); setHasSession(false);
    applyTestMode(on); clearPass(); setTestModeState(TEST_MODE);
    setReady(false); setBoot((b) => b + 1);
  }, []);
  useEffect(() => {
    setUnauthorizedHandler(() => { clear(); });
    (async () => {
      if (TEST_AVAILABLE) { applyTestMode((await prefs.get(TEST_KEY)) === '1'); setTestModeState(TEST_MODE); }
      const t = await secure.get(tokenKey());
      const u = await secure.get(userKey());
      if (t) { setToken(t); setHasSession(true); try { setRawUser(u ? JSON.parse(u) : null); } catch { /* ignore */ } }
      // Stay signed in while the app is used (Dec 30): the API swaps a login
      // older than a day for a fresh one of the full length, for the roles the
      // admin allows (Security settings). Never for a guest checkout session;
      // an older API without this simply answers 404 and nothing changes.
      let guest = false; try { guest = !!(u && JSON.parse(u)?.is_guest); } catch { /* unreadable: treat as signed in */ }
      if (t && !guest) {
        api('POST', '/auth/refresh').then(async (r) => {
          if (r?.refreshed && r.token) { setToken(r.token); await secure.set(tokenKey(), r.token); if (r.user) { setRawUser(r.user); await secure.set(userKey(), JSON.stringify(r.user)); } }
        }).catch(() => { /* offline or older API: keep the login */ });
      }
      try { const r = await api('GET', '/whitelabel/current'); if (r?.data) setBrand(r.data); } catch { /* offline: still open */ }
      try {
        const tz = getCalendars()[0]?.timeZone || '';
        const r = (await api('GET', '/currency-rates', { tz, country: getLocales()[0]?.regionCode || '' })).data;
        fx.base = r.base || 'INR'; fx.rates = r.rates || { INR: 1 };
        setCurrencies(Object.keys(fx.rates));
        const stored = await prefs.get(CUR);
        const c = stored && fx.rates[stored] ? stored : (r.suggested && fx.rates[r.suggested] ? r.suggested : fx.base);
        fx.cur = c; setCur(c);
      } catch { /* rates unavailable: prices stay in INR */ }
      setReady(true);
    })();
  }, [clear, boot]);

  // Which services this account (or, signed out, this website) may sell, as
  // set by the master account. An older API without this endpoint: show all.
  useEffect(() => {
    if (!ready) return;
    api('GET', '/account/services')
      .then((r) => setServices(Array.isArray(r?.data?.services) ? r.data.services : null))
      .catch(() => setServices(null));
  }, [ready, rawUser?.id, hasSession]);

  // A guest checkout session only opens the guest's own booking; it is not a
  // signed-in account (see backend GuestCheckoutService).
  const user = rawUser && !rawUser.is_guest ? rawUser : null;
  // A partner's own app shows the app name they chose in the portal (the
  // store name), not the account's longer legal/business name.
  const brandName = WHITE_LABEL && APP_NAME ? APP_NAME : String(brand.name || APP_NAME).replace(/\s*\((master|default)\)\s*$/i, '');
  const partner = isPartner(user);
  const value = useMemo(() => ({ ready, user, partner, hasSession, services, brand: { ...brand, name: brandName }, currency, currencies, setCurrency, signIn, signOut, toast, testMode, setTestMode }),
    [ready, user, partner, hasSession, services, brand, brandName, currency, currencies, setCurrency, signIn, signOut, toast, testMode, setTestMode]);

  return (
    <AppCtx.Provider value={value}>
      {children}
      {testMode ? (
        <Text pointerEvents="none" style={[s.test, { top: ins.top + 2 }]} testID="test-mode-banner">TEST MODE · demo fares, nothing is booked for real</Text>
      ) : null}
      {msg ? (
        <Animated.View pointerEvents="none" style={[s.toast, { top: ins.top + 10, opacity: fade, transform: [{ translateY: fade.interpolate({ inputRange: [0, 1], outputRange: [-12, 0] }) }] }]} accessibilityLiveRegion="polite">
          <Ionicons name="information-circle" size={18} color="#fff" />
          <Text style={s.toastText} testID="toast">{msg}</Text>
        </Animated.View>
      ) : null}
    </AppCtx.Provider>
  );
}

const s = StyleSheet.create({
  // Messages drop in at the top, so they never cover a Pay or Continue bar.
  toast: { position: 'absolute', left: 16, right: 16, flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: C.ink, borderRadius: 14, paddingVertical: 12, paddingHorizontal: 14, zIndex: 1000, shadowColor: '#000', shadowOpacity: 0.2, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 8 },
  test: { position: 'absolute', alignSelf: 'center', backgroundColor: '#facc15', color: '#422006', fontSize: 11, fontWeight: '800', paddingHorizontal: 10, paddingVertical: 2, borderRadius: 10, overflow: 'hidden', zIndex: 999 },
  toastText: { color: '#fff', fontSize: 14, flex: 1, fontWeight: '600' },
});
