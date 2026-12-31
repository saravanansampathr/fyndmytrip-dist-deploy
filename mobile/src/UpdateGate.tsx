// App updates (Dec 28: Google Play in-app updates added, modules/fmt-app-update).
// On Android, Play itself is asked whether a newer build is out: its own
// "Update available" dialog downloads it in the background, then a bar offers
// Restart. A forced update (the admin's minimum build) opens Play's full-screen
// update. On iPhone and non-Play installs the earlier behaviour stays:
// On start (and when the app comes back to the front) the store
// app asks the API which builds are current (GET /platform-settings/public,
// set by the super admin on the portal's Mobile app page; the .env minimum
// still applies). Older than the lowest supported build: only an "Update the
// app" page. Older than the latest build: a "New version available" card with
// Update and Later (Later hides it until the next newer build). Never blocks
// when the API can't be reached, on the web, or in a white-label partner's app.
import React, { useEffect, useState } from 'react';
import { AppState, Linking, Platform, Text, View } from 'react-native';
import Constants from 'expo-constants';
import { Ionicons } from '@expo/vector-icons';
import { api } from './api';
import { prefs } from './storage';
import { APP_NAME, WHITE_LABEL } from './config';
import { Button, Muted } from './components/ui';
import { C } from './theme';
import { openStore } from './safeOpen';
import { checkPlayUpdate, completePlayUpdate, onPlayUpdateStatus, playUpdatesSupported, startPlayUpdate } from '../modules/fmt-app-update';

/** This install's build number: Android versionCode / iOS CFBundleVersion. */
export function installedBuild(): number {
  const c: any = Constants.expoConfig || {};
  const raw = Platform.OS === 'android' ? c.android?.versionCode : Platform.OS === 'ios' ? c.ios?.buildNumber : null;
  const n = parseInt(String(raw ?? ''), 10);
  return Number.isFinite(n) ? n : 0;
}

/** The store page for this app: the admin's link, else the store's own URL for our ID. */
export function storeUrl(links: any): string | null {
  const c: any = Constants.expoConfig || {};
  if (Platform.OS === 'android') {
    const id = c.android?.package;
    return links?.play_store_url || (id ? `https://play.google.com/store/apps/details?id=${id}` : null);
  }
  if (Platform.OS === 'ios') {
    const appleId = c.extra?.iosAppStoreId;
    return links?.app_store_url || (appleId ? `https://apps.apple.com/app/id${appleId}` : null);
  }
  return null;
}

export function needsUpdate(settings: any, os: string, build: number): boolean {
  const m = settings?.mobile_app || {};
  const min = parseInt(String(os === 'android' ? m.android_min_build : os === 'ios' ? m.ios_min_build : 0), 10) || 0;
  return min > 0 && build > 0 && build < min;
}

/** The newest build the admin has published for this platform (0 = not set). */
export function latestBuild(settings: any, os: string): number {
  const m = settings?.mobile_app || {};
  return parseInt(String(os === 'android' ? m.android_latest_build : os === 'ios' ? m.ios_latest_build : 0), 10) || 0;
}

const LATER_KEY = 'fmt-update-later';

export function UpdateGate({ children }: { children: React.ReactNode }) {
  const [url, setUrl] = useState<string | null | undefined>(undefined);
  const [blocked, setBlocked] = useState(false);
  const [offer, setOffer] = useState<{ build: number; note: string | null } | null>(null);
  // Google Play in-app update (Android): a flexible update downloaded in the
  // background, waiting for a restart.
  const [ready, setReady] = useState(false);
  const [progress, setProgress] = useState<number | null>(null);
  // Play can show its full-screen update for a forced update.
  const [playForced, setPlayForced] = useState(false);

  useEffect(() => {
    if (Platform.OS === 'web') return;
    let live = true;
    const offStatus = onPlayUpdateStatus((st) => {
      if (!live) return;
      if (st.downloaded) { setReady(true); setProgress(null); return; }
      if (st.failed) { setProgress(null); return; }
      if (st.totalBytes && st.bytesDownloaded != null) setProgress(Math.round((st.bytesDownloaded / st.totalBytes) * 100));
    });
    const check = async () => {
      // 1. The admin's settings (FyndMyTrip's own app): minimum and latest build.
      let d: any = null;
      if (!WHITE_LABEL) {
        try { d = (await api<any>('GET', '/platform-settings/public'))?.data || {}; } catch { d = null; /* offline or API down: let people in */ }
      }
      if (!live) return;
      const mine = installedBuild();
      const forced = !!d && needsUpdate(d, Platform.OS, mine);
      // 2. Google Play itself (Android installs from Play, white-label apps too).
      const play = playUpdatesSupported ? await checkPlayUpdate() : null;
      if (!live) return;
      if (forced) {
        setUrl(storeUrl(d.app_links)); setBlocked(true);
        if (play && (play.available || play.inProgress) && play.immediateAllowed !== false) { setPlayForced(true); startPlayUpdate(true); }
        return;
      }
      if (play?.downloaded) { setReady(true); return; }
      if (play?.available && play.flexibleAllowed) {
        // Play's own "Update available" dialog, once per new build: "No
        // thanks" there waits until a newer build than the one declined.
        const key = 'play:' + String(play.availableVersionCode || '');
        const declined = await prefs.get(LATER_KEY);
        if (live && declined !== key) {
          const off = onPlayUpdateStatus((st) => { if (st.flowResult === 0) { prefs.set(LATER_KEY, key); off(); } else if (st.flowResult != null) off(); });
          startPlayUpdate(false);
        }
        return;
      }
      // 3. No answer from Play (iPhone, or an install not from Play): the
      // admin's latest build, with Update opening the store page.
      if (!d || WHITE_LABEL) return;
      const latest = latestBuild(d, Platform.OS);
      if (latest > 0 && mine > 0 && mine < latest) {
        prefs.get(LATER_KEY).then((v) => { if (live && String(latest) !== v) { setUrl(storeUrl(d.app_links)); setOffer({ build: latest, note: d.mobile_app?.message || null }); } });
      }
    };
    check();
    // Phones keep apps open in the background for days: check again when
    // the app comes back to the front, at most every 6 hours.
    let last = Date.now();
    const sub = AppState.addEventListener('change', (s) => {
      if (s === 'active' && Date.now() - last > 6 * 3600e3) { last = Date.now(); check(); }
    });
    return () => { live = false; sub.remove(); offStatus(); };
  }, []);

  const updateNow = async () => {
    if (playForced && await startPlayUpdate(true)) return;
    if (url) openStore(url);
  };

  if (!blocked) return (
    <>
      {children}
      {ready ? (
        <View style={{ position: 'absolute', left: 12, right: 12, bottom: 24, backgroundColor: C.navy, borderRadius: 16, padding: 14, flexDirection: 'row', alignItems: 'center', gap: 12, elevation: 8 }} testID="update-downloaded" accessibilityLiveRegion="polite">
          <Ionicons name="cloud-done-outline" size={22} color="#fff" />
          <Text style={{ flex: 1, color: '#fff', fontWeight: '700' }}>The new version of {APP_NAME} is downloaded.</Text>
          <Button title="Restart" small onPress={() => completePlayUpdate()} testID="update-restart" />
        </View>
      ) : progress != null ? (
        <View style={{ position: 'absolute', left: 12, right: 12, bottom: 24, backgroundColor: '#fff', borderRadius: 14, padding: 12, elevation: 6 }} testID="update-progress">
          <Muted>Downloading the new version… {progress}%</Muted>
        </View>
      ) : null}
      {offer && url ? (
        <View style={{ position: 'absolute', left: 12, right: 12, bottom: 24, backgroundColor: '#fff', borderRadius: 18, padding: 16, shadowColor: '#000', shadowOpacity: 0.18, shadowRadius: 16, shadowOffset: { width: 0, height: 6 }, elevation: 8 }} testID="update-available" accessibilityLiveRegion="polite">
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
            <View style={{ width: 40, height: 40, borderRadius: 20, backgroundColor: C.primaryTint, alignItems: 'center', justifyContent: 'center' }}><Ionicons name="sparkles-outline" size={20} color={C.primary} /></View>
            <View style={{ flex: 1 }}>
              <Text style={{ fontWeight: '800', color: C.ink, fontSize: 15.5 }}>A new version of {APP_NAME} is available</Text>
              <Muted numberOfLines={2}>{offer.note || 'Update for the latest fixes and features.'}</Muted>
            </View>
          </View>
          <View style={{ flexDirection: 'row', gap: 10, marginTop: 12 }}>
            <Button title="Later" kind="ghost" small onPress={() => { prefs.set(LATER_KEY, String(offer.build)); setOffer(null); }} testID="update-later" style={{ flex: 1 }} />
            <Button title="Update" icon="arrow-up-circle-outline" small onPress={() => openStore(url)} testID="update-open" style={{ flex: 1 }} />
          </View>
        </View>
      ) : null}
    </>
  );
  return (
    <View style={{ flex: 1, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center', padding: 28 }} testID="update-required">
      <View style={{ width: 72, height: 72, borderRadius: 36, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center', marginBottom: 18 }}>
        <Ionicons name="cloud-download-outline" size={34} color={C.primary} />
      </View>
      <Text style={{ fontSize: 22, fontWeight: '800', color: C.ink, textAlign: 'center' }} accessibilityRole="header">Update {APP_NAME}</Text>
      <Muted style={{ textAlign: 'center', marginTop: 8, marginBottom: 22 }}>This version is no longer supported. Get the latest version from the {Platform.OS === 'ios' ? 'App Store' : 'Play Store'} to keep booking. Your account and trips stay as they are.</Muted>
      {url || playForced ? <Button title="Update now" icon="arrow-up-circle-outline" onPress={updateNow} testID="update-now" style={{ alignSelf: 'stretch' }} /> : null}
    </View>
  );
}
