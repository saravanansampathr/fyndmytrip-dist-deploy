// Thin client for the FyndMyTrip API, the same calls the website storefront
// makes (storefront/js/api.js).
import { API_BASE, STOREFRONT_HOST } from './config';
import { botHeaders, isBotCheck, refreshPass } from './botPass';

export type User = { id: number; name: string; email?: string | null; phone?: string | null; role?: string; is_guest?: boolean };

let token: string | null = null;
let onUnauthorized: (() => void) | null = null;
export const setToken = (t: string | null) => { token = t; };
export const getToken = () => token;
export const setUnauthorizedHandler = (fn: () => void) => { onUnauthorized = fn; };

export class ApiError extends Error {
  status: number; body: any;
  constructor(status: number, body: any) {
    const errs = body && body.errors ? (Object.values(body.errors) as any[]).flat().join(' ') : '';
    super(errs || (body && body.message) || `Request failed (${status})`);
    this.status = status; this.body = body;
  }
}

export function apiHeaders(): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json', 'X-Storefront-Host': STOREFRONT_HOST, 'X-Client': 'fyndmytrip-app' };
  if (token) h.Authorization = 'Bearer ' + token;
  return { ...h, ...botHeaders() };
}

export function apiUrl(path: string, query?: Record<string, any>) {
  let url = API_BASE + path;
  if (query) {
    const qs = Object.entries(query).filter(([, v]) => v !== '' && v != null).map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(String(v))}`).join('&');
    if (qs) url += (url.includes('?') ? '&' : '?') + qs;
  }
  return url;
}

export async function api<T = any>(method: string, path: string, body?: Record<string, any> | null, retried = false): Promise<T> {
  const headers = apiHeaders();
  const init: RequestInit = { method, headers };
  let url = API_BASE + path;
  if (body && method === 'GET') url = apiUrl(path, body);
  else if (body) { headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
  let res: Response;
  // A failed fetch is not always the phone being offline: the server can be
  // down or its secure certificate refused. Say so, so a server outage is not
  // reported as the customer's network.
  try { res = await fetch(url, init); } catch (e: any) {
    if (__DEV__) console.warn('API unreachable', url, e?.message);
    throw new ApiError(0, { message: "We couldn't reach our servers. Check your internet connection and try again. If you are online, our service may be briefly unavailable." });
  }
  const text = await res.text();
  let json: any = null;
  try { json = text ? JSON.parse(text) : null; } catch {
    // An HTML page (a proxy or gateway error) instead of our JSON.
    json = { message: res.status >= 500 || /^\s*</.test(text) ? 'Our service is briefly unavailable. Please try again in a few minutes.' : text.slice(0, 200) };
  }
  // An expired session, or a guest session used outside its own booking.
  if (res.status === 401 && token) onUnauthorized?.();
  // The bot check (botPass.ts): show it once and try again.
  if (!retried && isBotCheck(res.status, json) && await refreshPass()) return api<T>(method, path, body, true);
  if (!res.ok) throw new ApiError(res.status, json);
  return json as T;
}
