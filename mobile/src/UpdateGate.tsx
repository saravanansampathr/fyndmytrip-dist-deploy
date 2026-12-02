// Forced update. On start the store app asks the API for the lowest build it
// still supports (backend .env MOBILE_MIN_BUILD_ANDROID / _IOS, served by
// GET /platform-settings/public). An older build shows only an "Update the
// app" page with a button to the store listing. Never blocks when the API
// can't be reached, on the web, or in a white-label partner's app.
import React, { useEffect, useState } from 'react';
import { AppState, Linking, Platform, Text, View } from 'react-native';
import Constants from 'expo-constants';
import { Ionicons } from '@expo/vector-icons';
import { api } from './api';
import { APP_NAME, WHITE_LABEL } from './config';
import { Button, Muted } from './components/ui';
import { C } from './theme';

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

export function UpdateGate({ children }: { children: React.ReactNode }) {
  const [url, setUrl] = useState<string | null | undefined>(undefined);
  const [blocked, setBlocked] = useState(false);

  useEffect(() => {
    if (WHITE_LABEL || Platform.OS === 'web') return;
    let live = true;
    const check = () => api('GET', '/platform-settings/public')
      .then((r: any) => {
        const d = r?.data || {};
        if (live && needsUpdate(d, Platform.OS, installedBuild())) { setUrl(storeUrl(d.app_links)); setBlocked(true); }
      })
      .catch(() => { /* offline or API down: let people in */ });
    check();
    // Phones keep apps open in the background for days: check again when
    // the app comes back to the front, at most every 6 hours.
    let last = Date.now();
    const sub = AppState.addEventListener('change', (s) => {
      if (s === 'active' && Date.now() - last > 6 * 3600e3) { last = Date.now(); check(); }
    });
    return () => { live = false; sub.remove(); };
  }, []);

  if (!blocked) return <>{children}</>;
  return (
    <View style={{ flex: 1, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center', padding: 28 }} testID="update-required">
      <View style={{ width: 72, height: 72, borderRadius: 36, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center', marginBottom: 18 }}>
        <Ionicons name="cloud-download-outline" size={34} color={C.primary} />
      </View>
      <Text style={{ fontSize: 22, fontWeight: '800', color: C.ink, textAlign: 'center' }} accessibilityRole="header">Update {APP_NAME}</Text>
      <Muted style={{ textAlign: 'center', marginTop: 8, marginBottom: 22 }}>This version is no longer supported. Get the latest version from the {Platform.OS === 'ios' ? 'App Store' : 'Play Store'} to keep booking. Your account and trips stay as they are.</Muted>
      {url ? <Button title="Update now" icon="arrow-up-circle-outline" onPress={() => Linking.openURL(url)} testID="update-now" style={{ alignSelf: 'stretch' }} /> : null}
    </View>
  );
}
