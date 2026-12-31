// Bot check for the app (same check as the website, see backend BotGuard).
// Searches, sign-in, sign-up, leads and guest bookings carry a 30-minute
// "human pass". When the API answers 422 with bot_check, refreshPass() asks
// the check component (components/BotCheck) to show the check, swaps the
// token for a pass and the call is tried once more. Off while the API has no
// check configured.
import { API_BASE } from './config';

type Pass = { pass: string; expires_at: number };
let current: Pass | null = null;
let solver: (() => Promise<string | null>) | null = null;
let pending: Promise<Pass | null> | null = null;

// A pass is signed by the server that gave it: drop it when the app moves
// between the live and demo servers (test mode).
export const clearPass = () => { current = null; };

export const setBotSolver = (fn: (() => Promise<string | null>) | null) => { solver = fn; };

export function botHeaders(): Record<string, string> {
  return current && current.expires_at * 1000 > Date.now() + 60000 ? { 'X-Human-Pass': current.pass } : {};
}

export const isBotCheck = (status: number, body: any) => status === 422 && !!(body && body.bot_check);

export function refreshPass(): Promise<Pass | null> {
  if (pending) return pending;
  current = null;
  pending = (async () => {
    if (!solver) return null;
    const token = await solver();
    if (!token) return null;
    const res = await fetch(API_BASE + '/bot-check', {
      method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Client': 'fyndmytrip-app' },
      body: JSON.stringify({ captcha_token: token }),
    });
    const j = await res.json().catch(() => null);
    current = j && j.pass ? { pass: j.pass, expires_at: j.expires_at } : null;
    return current;
  })().catch(() => null).finally(() => { pending = null; });
  return pending;
}
