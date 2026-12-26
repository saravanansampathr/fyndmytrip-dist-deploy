// Optional passport upload in the app. The shared reader (served by the API at
// /ocr/fmt-passport.js, the same one the website uses) runs in a WebView: it
// reads the passport on the phone, the API checks and stores it encrypted,
// the traveller reviews and edits, and the confirmed details come back here.
import React, { useState } from 'react';
import { Modal, Pressable, Text, View } from 'react-native';
import { WebView } from 'react-native-webview';
import { Ionicons } from '@expo/vector-icons';
import { API_BASE, STOREFRONT_HOST } from '../config';
import { getToken } from '../api';
import { botHeaders } from '../botPass';
import { C } from '../theme';

export type PassportProps = {
  module: string; travelDate?: string; testID?: string;
  onConfirm: (fields: Record<string, string>, scan: any) => void; onRemove: () => void;
};

export const OCR_BASE = API_BASE.replace(/\/api$/, '') + '/ocr/';
/** The only site this WebView may show or hear from: our API (where the reader is served). */
const API_ORIGIN = (API_BASE.match(/^https?:\/\/[^/]+/) || [''])[0];
const inlineJson = (v: unknown) => JSON.stringify(v).replace(/</g, '\\u003c').replace(/\u2028|\u2029/g, '');

/** The page the WebView shows; also used by the web build's tests. */
export function passportHtml(module: string, travelDate?: string) {
  const conf = inlineJson({ apiBase: API_BASE, assetBase: OCR_BASE, token: getToken(), host: STOREFRONT_HOST, bot: botHeaders(), module, travelDate: travelDate || null });
  return `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;padding:14px;font-family:-apple-system,Roboto,sans-serif;background:#fff}</style></head><body><div id="pp"></div>
<script>
  var c = ${conf};
  var post = function (m) { (window.ReactNativeWebView || window.parent).postMessage(JSON.stringify(m), '*'); };
  var s = document.createElement('script'); s.src = c.assetBase + 'fmt-passport.js';
  s.onload = function () {
    FmtPassport.configure({ apiBase: c.apiBase, assetBase: c.assetBase, authToken: function () { return c.token; }, headers: Object.assign({ 'X-Storefront-Host': c.host, 'X-Client': 'fyndmytrip-app' }, c.bot || {}) });
    FmtPassport.mount(document.getElementById('pp'), { module: c.module, travelDate: c.travelDate || undefined, title: 'Upload passport (optional)',
      hint: 'Take a photo of the photo page or choose a PDF. We read it, fill in the details and you check them.',
      onConfirm: function (f, scan) { post({ type: 'confirm', fields: f, scan: scan && { id: scan.id, status: scan.status } }); } });
  };
  s.onerror = function () { post({ type: 'error', message: 'Could not load the passport reader. Check your connection and try again.' }); };
  document.head.appendChild(s);
</script></body></html>`;
}

export function PassportScan({ module, travelDate, onConfirm, onRemove, testID }: PassportProps) {
  const [open, setOpen] = useState(false);
  const [done, setDone] = useState<string | null>(null);
  const [err, setErr] = useState<string | null>(null);
  return (
    <View style={{ borderWidth: 1, borderStyle: 'dashed', borderColor: C.line, borderRadius: 12, padding: 12, marginBottom: 12, backgroundColor: C.primaryTint }} testID={testID}>
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10 }}>
        <Ionicons name={done ? 'checkmark-circle' : 'id-card-outline'} size={22} color={done ? C.ok : C.primaryDark} />
        <View style={{ flex: 1 }}>
          <Text style={{ fontWeight: '700', color: C.ink }}>{done ? 'Passport details added' : 'Upload passport (optional)'}</Text>
          <Text style={{ color: C.muted, fontSize: 12 }}>{done || 'We read it and fill in the details below for you to check.'}</Text>
        </View>
        <Pressable onPress={() => { setErr(null); setOpen(true); }} accessibilityRole="button" style={{ paddingHorizontal: 12, paddingVertical: 8, borderRadius: 8, backgroundColor: C.primary }} testID={testID && `${testID}-open`}>
          <Text style={{ color: '#fff', fontWeight: '700' }}>{done ? 'Again' : 'Upload'}</Text>
        </Pressable>
      </View>
      {done ? <Pressable onPress={() => { setDone(null); onRemove(); }} style={{ marginTop: 8 }}><Text style={{ color: C.primaryDark, fontWeight: '600', fontSize: 12 }}>Remove upload</Text></Pressable> : null}
      {err ? <Text style={{ color: C.err, fontSize: 12, marginTop: 6 }}>{err}</Text> : null}
      <Modal visible={open} animationType="slide" onRequestClose={() => setOpen(false)}>
        <View style={{ flex: 1, paddingTop: 44, backgroundColor: '#fff' }}>
          <View style={{ flexDirection: 'row', alignItems: 'center', paddingHorizontal: 14, paddingBottom: 8 }}>
            <Text style={{ flex: 1, fontWeight: '700', fontSize: 16, color: C.ink }}>Passport</Text>
            <Pressable onPress={() => setOpen(false)} accessibilityLabel="Close"><Ionicons name="close" size={26} color={C.ink} /></Pressable>
          </View>
          {/* Locked to our API's own page: it holds the sign-in, so no other page may load
              here, get the camera without asking, or send us messages. */}
          <WebView originWhitelist={[API_ORIGIN]} source={{ html: passportHtml(module, travelDate), baseUrl: OCR_BASE }} javaScriptEnabled domStorageEnabled
            allowFileAccess={false} allowFileAccessFromFileURLs={false} allowUniversalAccessFromFileURLs={false}
            mediaCapturePermissionGrantType="grantIfSameHostElsePrompt" setSupportMultipleWindows={false}
            onShouldStartLoadWithRequest={(r) => r.url.startsWith(API_ORIGIN + '/') || r.url === API_ORIGIN || /^(about:blank|data:|blob:)/.test(r.url)}
            onMessage={(e) => {
              if (!String(e.nativeEvent.url || '').startsWith(API_ORIGIN)) return;
              try {
                const m = JSON.parse(e.nativeEvent.data);
                if (m.type === 'confirm') {
                  const f = m.fields || {};
                  setDone([[f.first_name, f.last_name].filter(Boolean).join(' '), f.passport_number].filter(Boolean).join(' · ') + '. You can still edit below.');
                  setOpen(false); onConfirm(f, m.scan);
                } else if (m.type === 'error') { setErr(m.message); setOpen(false); }
              } catch { /* ignore */ }
            }} />
        </View>
      </Modal>
    </View>
  );
}
