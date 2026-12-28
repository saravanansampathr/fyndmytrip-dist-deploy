import { router } from 'expo-router';
import { flow } from './store';
import { saveRecent } from './recent';

export function startSearch(svcKey: string, q: Record<string, any>, replace = false) {
  flow.query[svcKey] = q;
  saveRecent(svcKey, q).catch(() => {});
  const to = { pathname: '/results' as const, params: { svc: svcKey } };
  if (replace) router.replace(to); else router.push(to);
}

export function openSearch(svcKey: string) {
  router.push({ pathname: '/search', params: { svc: svcKey } });
}

/** A traveller's, a login's or an account's profile (app/profile.tsx, Dec 28 2026). */
export function openProfile(kind: 'account' | 'user' | 'traveller', id: number | string) {
  router.push({ pathname: '/profile', params: { kind, id: String(id) } });
}
