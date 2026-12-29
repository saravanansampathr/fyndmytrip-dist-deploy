// Razorpay Checkout inside the app: Razorpay's standard checkout.js runs in a
// WebView and posts the result back. Only used when the admin has saved
// Razorpay keys (otherwise the API answers mode "simulated").
import React from 'react';
import { Linking, Modal, View } from 'react-native';
import { WebView } from 'react-native-webview';

export type RzpOptions = { key_id: string; order_id: string; amount: number; currency: string; name?: string; description?: string; prefill?: any; lock_method?: Record<string, boolean> | null };

export function RazorpaySheet({ opts, onDone }: { opts: RzpOptions | null; onDone: (r: { ok: boolean; data?: any; error?: string }) => void }) {
  if (!opts) return null;
  // Escaped for an inline <script>: a name like "</script><script>…" stays text.
  const cfg = JSON.stringify({ key: opts.key_id, order_id: opts.order_id, amount: opts.amount, currency: opts.currency, name: opts.name, description: opts.description, prefill: opts.prefill || {}, ...(opts.lock_method ? { method: opts.lock_method } : {}) }).replace(/</g, '\\u003c').replace(/\u2028|\u2029/g, '');
  const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="background:#fff">
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
  var post = function (m) { window.ReactNativeWebView.postMessage(JSON.stringify(m)); };
  var o = ${cfg};
  o.handler = function (r) { post({ ok: true, data: r }); };
  o.modal = { ondismiss: function () { post({ ok: false, error: 'Payment was cancelled. Your booking is still on hold, so you can pay again.' }); } };
  try { var rz = new Razorpay(o); rz.on('payment.failed', function (e) { post({ ok: false, error: (e && e.error && e.error.description) || 'Payment failed.' }); }); rz.open(); }
  catch (e) { post({ ok: false, error: 'Could not open the payment page. Check your connection.' }); }
</script></body></html>`;
  return (
    <Modal visible animationType="slide" onRequestClose={() => onDone({ ok: false, error: 'Payment was cancelled. Your booking is still on hold, so you can pay again.' })}>
      <View style={{ flex: 1, paddingTop: 40, backgroundColor: '#fff' }}>
        {/* Bank 3-D Secure pages open here too, so https pages may load; only Razorpay's own
            page may report the result (the server checks Razorpay's signature anyway). UPI
            app links go to the UPI app; nothing else leaves the payment window. */}
        <WebView originWhitelist={['https://*']} source={{ html, baseUrl: 'https://checkout.razorpay.com' }} javaScriptEnabled setSupportMultipleWindows={false}
          allowFileAccess={false}
          onShouldStartLoadWithRequest={(r) => {
            if (/^https:\/\//.test(r.url) || /^(about:blank|data:|blob:)/.test(r.url)) return true;
            if (/^(upi|intent|tez|phonepe|paytmmp|gpay|credpay):/i.test(r.url)) { Linking.openURL(r.url).catch(() => {}); }
            return false;
          }}
          onMessage={(e) => {
            if (!/^https:\/\/(checkout|api)\.razorpay\.com(\/|$)/.test(String(e.nativeEvent.url || ''))) return;
            try { onDone(JSON.parse(e.nativeEvent.data)); } catch { onDone({ ok: false, error: 'Payment failed.' }); }
          }} />
      </View>
    </Modal>
  );
}
