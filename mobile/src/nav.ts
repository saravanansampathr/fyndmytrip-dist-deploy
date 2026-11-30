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
