// Google Play in-app updates (Android). See android/…/FmtAppUpdateModule.kt.
// On iOS, the web and a build without the native module every call answers
// "nothing available", so callers need no platform checks.
import { Platform } from 'react-native';
import { requireOptionalNativeModule } from 'expo';

export type PlayUpdateInfo = {
  available: boolean;
  inProgress?: boolean;
  downloaded?: boolean;
  availableVersionCode?: number;
  flexibleAllowed?: boolean;
  immediateAllowed?: boolean;
  stalenessDays?: number;
  priority?: number;
  error?: string;
};
export type PlayUpdateStatus = { status?: number; downloaded?: boolean; failed?: boolean; bytesDownloaded?: number; totalBytes?: number; flowResult?: number };

const native: any = Platform.OS === 'android' ? requireOptionalNativeModule('FmtAppUpdate') : null;

export const playUpdatesSupported = !!native;

/** What Google Play says about a newer build of this app. */
export async function checkPlayUpdate(): Promise<PlayUpdateInfo> {
  if (!native) return { available: false, error: 'not supported here' };
  try { return (await native.check()) as PlayUpdateInfo; } catch (e: any) { return { available: false, error: String(e?.message || e) }; }
}

/** Opens Play's update dialog: flexible (download in the background) or immediate (full screen). */
export async function startPlayUpdate(immediate: boolean): Promise<boolean> {
  if (!native) return false;
  try { return !!(await native.start(immediate)); } catch { return false; }
}

/** Installs a downloaded flexible update; the app restarts into the new version. */
export async function completePlayUpdate(): Promise<void> {
  if (!native) return;
  try { await native.complete(); } catch { /* nothing to install */ }
}

/** Download progress and "downloaded" events of a flexible update. */
export function onPlayUpdateStatus(fn: (s: PlayUpdateStatus) => void): () => void {
  if (!native?.addListener) return () => {};
  const sub = native.addListener('onStatus', fn);
  return () => sub?.remove?.();
}
