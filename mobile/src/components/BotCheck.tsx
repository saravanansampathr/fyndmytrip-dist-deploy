// Shows the website's "I am not a robot" check (Cloudflare Turnstile, usually
// a second with nothing to tick) in a small sheet when the API asks for it,
// see botPass.ts. The page comes from the API (/bot-check/widget) so every
// partner app uses the same check without its own keys.
import React, { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Modal, Pressable, Text, View } from 'react-native';
import { WebView } from 'react-native-webview';
import { API_BASE } from '../config';
import { setBotSolver } from '../botPass';
import { C } from '../theme';

export function BotCheck() {
  const [open, setOpen] = useState(false);
  const done = useRef<((t: string | null) => void) | null>(null);
  useEffect(() => {
    setBotSolver(() => new Promise<string | null>((resolve) => { done.current = resolve; setOpen(true); }));
    return () => setBotSolver(null);
  }, []);
  const finish = (t: string | null) => { setOpen(false); const d = done.current; done.current = null; d?.(t); };
  return (
    <Modal visible={open} transparent animationType="fade" onRequestClose={() => finish(null)}>
      <View style={{ flex: 1, backgroundColor: 'rgba(11,37,69,0.35)', justifyContent: 'flex-end' }}>
        <View style={{ backgroundColor: '#fff', borderTopLeftRadius: 16, borderTopRightRadius: 16, paddingBottom: 24 }} testID="bot-check">
          <View style={{ flexDirection: 'row', alignItems: 'center', padding: 14 }}>
            <Text style={{ flex: 1, fontWeight: '700', color: C.ink }}>Checking you are not a robot</Text>
            <Pressable onPress={() => finish(null)} accessibilityRole="button"><Text style={{ color: C.primaryDark, fontWeight: '600' }}>Cancel</Text></Pressable>
          </View>
          <View style={{ height: 120 }}>
            {open ? (
              <WebView source={{ uri: API_BASE + '/bot-check/widget' }} javaScriptEnabled domStorageEnabled setSupportMultipleWindows={false}
                startInLoadingState renderLoading={() => <ActivityIndicator color={C.primary} style={{ marginTop: 30 }} />}
                onMessage={(e) => {
                  try {
                    const m = JSON.parse(e.nativeEvent.data);
                    if (m.token) finish(m.token); else if (m.skip || m.error) finish(null);
                  } catch { /* ignore */ }
                }}
                onError={() => finish(null)} />
            ) : null}
          </View>
        </View>
      </View>
    </Modal>
  );
}
