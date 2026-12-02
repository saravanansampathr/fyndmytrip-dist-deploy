// Web build (tests and the browser preview): mount the shared reader in the page.
import React, { useEffect, useRef, useState } from 'react';
import { Text, View } from 'react-native';
import { API_BASE, STOREFRONT_HOST } from '../config';
import { getToken } from '../api';
import { botHeaders } from '../botPass';
import { C } from '../theme';
import type { PassportProps } from './PassportScan';

const OCR_BASE = API_BASE.replace(/\/api$/, '') + '/ocr/';
let loading: Promise<any> | null = null;
function load(): Promise<any> {
  const w = window as any;
  if (w.FmtPassport) return Promise.resolve(w.FmtPassport);
  return loading || (loading = new Promise((ok, no) => {
    const s = document.createElement('script'); s.src = OCR_BASE + 'fmt-passport.js'; s.async = true;
    s.onload = () => ok(w.FmtPassport); s.onerror = () => { loading = null; no(new Error('Could not load the passport reader. Check your connection and try again.')); };
    document.head.appendChild(s);
  }));
}

export function PassportScan({ module, travelDate, onConfirm, onRemove, testID }: PassportProps) {
  const ref = useRef<any>(null);
  const cb = useRef({ onConfirm, onRemove }); cb.current = { onConfirm, onRemove };
  const [err, setErr] = useState<string | null>(null);
  useEffect(() => {
    let off = false; let h: any = null;
    load().then((P) => {
      if (off || !ref.current) return;
      P.configure({ apiBase: API_BASE, assetBase: OCR_BASE, authToken: getToken, headers: { 'X-Storefront-Host': STOREFRONT_HOST, 'X-Client': 'fyndmytrip-app', ...botHeaders() } });
      h = P.mount(ref.current, { module, travelDate, title: 'Upload passport (optional)', hint: 'Photo or PDF of the photo page. We read it, fill in the details below and you check them.',
        onConfirm: (f: any, s: any) => cb.current.onConfirm(f, s), onRemove: () => cb.current.onRemove() });
    }).catch((e) => { if (!off) setErr(e.message); });
    return () => { off = true; if (h) h.destroy(); };
  }, [module]);
  return (
    <View style={{ marginBottom: 12 }} testID={testID}>
      <View ref={ref} />
      {err ? <Text style={{ color: C.err, fontSize: 12 }}>{err}</Text> : null}
    </View>
  );
}
