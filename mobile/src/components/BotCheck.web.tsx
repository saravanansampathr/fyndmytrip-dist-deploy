// Web build (tests and the browser preview): run the provider's check in the
// page itself, like the website's bot-check.js, see botPass.ts.
import { useEffect } from 'react';
import { API_BASE } from '../config';
import { setBotSolver } from '../botPass';

let script: Promise<void> | null = null;
function load(src: string) {
  return script || (script = new Promise<void>((ok, no) => {
    const s = document.createElement('script'); s.src = src; s.async = true; s.onload = () => ok(); s.onerror = () => { script = null; no(new Error('load')); };
    document.head.appendChild(s);
  }));
}

async function solve(): Promise<string | null> {
  const cfg = await fetch(API_BASE + '/bot-check', { headers: { Accept: 'application/json' } }).then((r) => r.json()).catch(() => null);
  if (!cfg || !cfg.enabled) return null;
  await load(cfg.script);
  const w = window as any;
  const lib = () => (cfg.provider === 'turnstile' ? w.turnstile : cfg.provider === 'hcaptcha' ? w.hcaptcha : w.grecaptcha);
  while (!lib() || !lib().render) await new Promise((r) => setTimeout(r, 100));
  let box = document.getElementById('fmt-bot-check');
  if (!box) {
    box = document.createElement('div'); box.id = 'fmt-bot-check';
    box.style.cssText = 'position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483000';
    document.body.appendChild(box);
  }
  box.innerHTML = '';
  return new Promise((resolve) => {
    const opts: any = { sitekey: cfg.site_key, callback: (t: string) => resolve(t), 'error-callback': () => resolve(null), 'expired-callback': () => resolve(null) };
    if (cfg.provider === 'turnstile') { opts.appearance = 'interaction-only'; lib().render(box, opts); }
    else { opts.size = 'invisible'; const id = lib().render(box, opts); lib().execute(id); }
  });
}

export function BotCheck() {
  useEffect(() => { setBotSolver(solve); return () => setBotSolver(null); }, []);
  return null;
}
