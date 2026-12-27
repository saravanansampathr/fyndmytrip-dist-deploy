// Travel assistant: the same assistant as the website chat window (backend
// AssistantEngine), on Android and iOS. Free voice: customers talk with the
// microphone key on their phone keyboard (Gboard and the iPhone keyboard both
// type what is said, in Indian languages too), and the speaker button reads
// replies aloud with the phone's own voices (expo-speech). No call charges. Search answers open the app's own
// results screen; booking answers open My Trips; anything else opens the
// website page in the in-app browser. The conversation is kept for a day so
// a reply from our team (polled every 15 s while open) is not lost.
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, KeyboardAvoidingView, Platform, Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { router, Stack, useFocusEffect } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';
import * as Speech from 'expo-speech';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { api } from '../src/api';
import { WEBSITE_URL } from '../src/config';
import { prefs } from '../src/storage';
import { SERVICES, defaults } from '../src/services';
import { startSearch } from '../src/nav';
import { C } from '../src/theme';

type Action = { label: string; url: string; search?: Record<string, any> };
type Msg = { key: string; role: 'user' | 'assistant' | 'staff'; text: string; actions?: Action[] };
type Chip = { label: string; text: string };

const KEY = 'fmt:assistant';
const VOICE_KEY = 'fmt:assistant:voice';
const LOCALE: Record<string, string> = { en: 'en-IN', hi: 'hi-IN', ta: 'ta-IN', te: 'te-IN', kn: 'kn-IN', ml: 'ml-IN', bn: 'bn-IN', mr: 'mr-IN', gu: 'gu-IN', pa: 'pa-IN', 'hi-Latn': 'hi-IN' };

/** Reads a reply aloud with the phone's own voice for that language (free, on the phone). */
function readAloud(text: string, lang: string) {
  const clean = String(text || '').replace(/https?:\/\/\S+/g, '').replace(/₹\s?([\d,]+)/g, '$1 rupees');
  if (!clean) return;
  Speech.stop();
  Speech.speak(clean, { language: LOCALE[lang] || 'en-IN' });
}
const LANGS: [string, string][] = [['', 'Auto'], ['en', 'English'], ['hi', 'हिन्दी'], ['ta', 'தமிழ்'], ['te', 'తెలుగు'], ['kn', 'ಕನ್ನಡ'], ['ml', 'മലയാളം'], ['bn', 'বাংলা'], ['mr', 'मराठी'], ['gu', 'ગુજરાતી']];

/**
 * Opens an assistant link: app screens where the app has them, otherwise that
 * page on this app's own website (WEBSITE_URL). Only the link's path and query
 * are used, never its host, so a link can't send anyone to another site.
 */
/** Travellers, class and return date the assistant understood (checked again here). */
function flightExtras(search?: Record<string, any>) {
  if (!search) return {};
  const n = (v: any, lo: number, hi: number) => Math.max(lo, Math.min(hi, parseInt(v, 10) || lo));
  const day = /^\d{4}-\d{2}-\d{2}$/;
  const round = search.trip_type === 'round_trip' && day.test(search.return_date || '');
  return {
    adults: n(search.adults, 1, 9), children: n(search.children, 0, 8), infants: n(search.infants, 0, 4),
    ...(['economy', 'premium_economy', 'business', 'first'].includes(search.cabin_class) ? { cabin_class: search.cabin_class } : {}),
    ...(round ? { trip_type: 'round_trip', return_date: search.return_date } : {}),
  };
}

export function openAssistantLink(url: string, search?: Record<string, any>) {
  let u: URL;
  try { u = new URL(url, WEBSITE_URL); } catch { return; }
  const q = Object.fromEntries(u.searchParams.entries());
  if (u.pathname === '/my-bookings') { router.navigate('/trips'); return; }
  if (u.pathname === '/flights' && q.from && q.to) {
    startSearch('flight', { ...defaults(SERVICES.flight), origin: q.from, destination: q.to, ...(q.date ? { departure_date: q.date } : {}), ...flightExtras(search) });
    return;
  }
  if (u.pathname === '/buses' && q.from && q.to) {
    startSearch('bus', { ...defaults(SERVICES.bus), origin: q.from, destination: q.to, ...(q.date ? { departure_date: q.date } : {}) });
    return;
  }
  if (u.pathname === '/hotels' && q.city) {
    startSearch('hotel', { ...defaults(SERVICES.hotel), city: q.city, ...(q.check_in ? { check_in_date: q.check_in, check_out_date: q.check_out || q.check_in } : {}) });
    return;
  }
  WebBrowser.openBrowserAsync(WEBSITE_URL + u.pathname + u.search);
}

export default function Assistant() {
  const ins = useSafeAreaInsets();
  const [msgs, setMsgs] = useState<Msg[]>([]);
  const [chips, setChips] = useState<Chip[]>([]);
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const [lang, setLang] = useState('');
  const [title, setTitle] = useState('Travel assistant');
  const [voice, setVoice] = useState(false);
  const voiceRef = useRef(false);
  const toggleVoice = () => { const on = !voiceRef.current; voiceRef.current = on; setVoice(on); prefs.set(VOICE_KEY, on ? '1' : '0'); if (!on) Speech.stop(); };
  useEffect(() => { prefs.get(VOICE_KEY).then((v) => { voiceRef.current = v === '1'; setVoice(v === '1'); }); return () => { Speech.stop(); }; }, []);
  const conv = useRef<string | null>(null);
  const lastId = useRef(0);
  const scroll = useRef<any>(null);

  const push = (m: Omit<Msg, 'key'>) => setMsgs((l) => [...l, { ...m, key: String(Date.now()) + Math.random() }]);

  const send = useCallback(async (t: string, silent = false) => {
    const msg = t.trim();
    if (!msg || busy) return;
    setBusy(true); setText(''); setChips([]);
    if (!silent) push({ role: 'user', text: msg });
    try {
      const r = await api<any>('POST', '/assistant/messages', { conversation_id: conv.current, message: msg, language: lang || null, channel: 'app' });
      const d = r.data || {};
      if (d.conversation_id && d.conversation_id !== conv.current) { conv.current = d.conversation_id; prefs.set(KEY, JSON.stringify({ id: d.conversation_id, at: Date.now() })); }
      if (!silent && d.user_text && d.user_text !== msg) {
        // Show what was kept: card numbers, OTPs and ID numbers masked.
        setMsgs((l) => l.map((m, i) => (i === l.length - 1 && m.role === 'user' ? { ...m, text: d.user_text } : m)));
      }
      push({ role: 'assistant', text: d.reply, actions: d.actions });
      if (voiceRef.current) readAloud(d.reply, lang || d.language || 'en');
      setChips(d.quick_replies || []);
    } catch (e: any) {
      push({ role: 'assistant', text: e?.status === 429 ? 'You are sending messages quickly. Please wait a moment and try again.' : 'Sorry, something went wrong. Please try again.' });
    } finally { setBusy(false); }
  }, [busy, lang]);

  // Start: config, then the saved conversation (less than a day old) or a greeting.
  useEffect(() => {
    (async () => {
      try {
        const c = (await api<any>('GET', '/assistant/config', { channel: 'app' })).data || {};
        if (c.name || c.brand) setTitle(c.name || `${c.brand} assistant`);
        if (c.enabled === false) { push({ role: 'assistant', text: 'The assistant is not available right now. Please use Contact us in Account.' }); return; }
        const saved = JSON.parse((await prefs.get(KEY)) || 'null');
        if (saved?.id && Date.now() - saved.at < 86400000) {
          const r = (await api<any>('GET', `/assistant/conversations/${saved.id}`)).data;
          conv.current = saved.id;
          (r.messages || []).forEach((m: any) => { lastId.current = Math.max(lastId.current, m.id); push({ role: m.role, text: m.text, actions: m.actions }); });
          if ((r.messages || []).length) return;
        }
        await send('Hi', true);
        setChips(c.chips || []);
      } catch {
        conv.current = null;
        await send('Hi', true);
      }
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // A reply from our team arrives here while the screen is open.
  useFocusEffect(useCallback(() => {
    const t = setInterval(async () => {
      if (!conv.current) return;
      try {
        const r = (await api<any>('GET', `/assistant/conversations/${conv.current}`, { after: lastId.current })).data;
        (r.messages || []).forEach((m: any) => { lastId.current = Math.max(lastId.current, m.id); if (m.role === 'staff') push({ role: 'staff', text: m.text, actions: m.actions }); });
      } catch { /* next time */ }
    }, 15000);
    return () => clearInterval(t);
  }, []));

  useEffect(() => { setTimeout(() => scroll.current?.scrollToEnd?.({ animated: true }), 60); }, [msgs, busy]);

  return (
    <KeyboardAvoidingView style={{ flex: 1, backgroundColor: C.bg }} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={Platform.OS === 'ios' ? 90 : 0}>
      <Stack.Screen options={{ title, headerRight: () => (
        <Pressable onPress={toggleVoice} hitSlop={10} accessibilityRole="switch" accessibilityState={{ checked: voice }} accessibilityLabel="Read replies aloud" testID="asst-voice" style={{ paddingHorizontal: 6 }}>
          <Ionicons name={voice ? 'volume-high' : 'volume-mute-outline'} size={24} color={voice ? C.primary : C.ink} />
        </Pressable>
      ) }} />
      <ScrollView horizontal showsHorizontalScrollIndicator={false} style={st.langs} contentContainerStyle={{ paddingHorizontal: 12, gap: 6 }}>
        {LANGS.map(([code, label]) => (
          <Pressable key={code || 'auto'} onPress={() => setLang(code)} style={[st.lang, lang === code && st.langOn]} accessibilityRole="button" accessibilityState={{ selected: lang === code }} testID={`asst-lang-${code || 'auto'}`}>
            <Text style={[st.langText, lang === code && { color: '#fff' }]}>{label}</Text>
          </Pressable>
        ))}
      </ScrollView>
      <ScrollView ref={scroll} style={{ flex: 1 }} contentContainerStyle={{ padding: 12, gap: 8 }} testID="asst-list">
        {msgs.map((m) => (
          <View key={m.key} style={[st.bubble, m.role === 'user' ? st.me : m.role === 'staff' ? st.staff : st.bot]}>
            {m.role === 'staff' ? <Text style={st.who}>Our team</Text> : null}
            <Text style={[st.text, m.role === 'user' && { color: '#fff' }]} selectable>{m.text}</Text>
            {(m.actions || []).map((a) => (
              <Pressable key={a.url} onPress={() => openAssistantLink(a.url, a.search)} style={st.action} accessibilityRole="link" testID="asst-action">
                <Text style={st.actionText}>{a.label}</Text>
              </Pressable>
            ))}
          </View>
        ))}
        {busy ? <View style={[st.bubble, st.bot]}><ActivityIndicator color={C.primary} /></View> : null}
      </ScrollView>
      {chips.length ? (
        <View style={st.chips}>
          {chips.slice(0, 4).map((c) => (
            <Pressable key={c.label} onPress={() => send(c.text || c.label)} style={st.chip} accessibilityRole="button"><Text style={st.chipText}>{c.label}</Text></Pressable>
          ))}
        </View>
      ) : null}
      <View style={[st.bar, { paddingBottom: Math.max(ins.bottom, 10) }]}>
        <TextInput value={text} onChangeText={setText} placeholder="Ask about flights, hotels, a booking, visas…" placeholderTextColor={C.faint}
          style={st.input} maxLength={600} returnKeyType="send" onSubmitEditing={() => send(text)} accessibilityLabel="Your message" testID="asst-input" />
        <Pressable onPress={() => send(text)} style={[st.send, (!text.trim() || busy) && { opacity: 0.5 }]} disabled={!text.trim() || busy} accessibilityRole="button" accessibilityLabel="Send" testID="asst-send">
          <Text style={st.sendText}>Send</Text>
        </Pressable>
      </View>
      <Text style={st.note}>Never share card numbers, CVV, OTPs or passwords in chat. To talk, tap the mic on your keyboard.</Text>
    </KeyboardAvoidingView>
  );
}

const st = StyleSheet.create({
  langs: { flexGrow: 0, paddingVertical: 8, backgroundColor: '#fff', borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#e2e8f0' },
  lang: { paddingHorizontal: 12, paddingVertical: 6, borderRadius: 999, borderWidth: 1, borderColor: '#cbd5e1', backgroundColor: '#fff' },
  langOn: { backgroundColor: C.navy, borderColor: C.navy },
  langText: { fontSize: 13, color: C.text, fontWeight: '600' },
  bubble: { maxWidth: '86%', paddingHorizontal: 12, paddingVertical: 9, borderRadius: 14 },
  bot: { alignSelf: 'flex-start', backgroundColor: '#fff', borderWidth: 1, borderColor: '#e2e8f0', borderBottomLeftRadius: 4 },
  staff: { alignSelf: 'flex-start', backgroundColor: '#fff7ed', borderWidth: 1, borderColor: '#fed7aa', borderBottomLeftRadius: 4 },
  me: { alignSelf: 'flex-end', backgroundColor: C.navy, borderBottomRightRadius: 4 },
  who: { fontSize: 11, fontWeight: '700', color: '#9a3412', marginBottom: 2 },
  text: { fontSize: 15, lineHeight: 21, color: C.ink },
  action: { marginTop: 8, backgroundColor: C.primary, borderRadius: 8, paddingVertical: 8, paddingHorizontal: 12, alignSelf: 'flex-start' },
  actionText: { color: '#fff', fontWeight: '700', fontSize: 14 },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, paddingHorizontal: 12, paddingBottom: 6 },
  chip: { borderWidth: 1, borderColor: '#cbd5e1', backgroundColor: '#fff', borderRadius: 999, paddingHorizontal: 12, paddingVertical: 6 },
  chipText: { color: C.navy, fontSize: 13, fontWeight: '600' },
  bar: { flexDirection: 'row', gap: 8, paddingHorizontal: 10, paddingTop: 10, backgroundColor: '#fff', borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: '#e2e8f0' },
  input: { flex: 1, minHeight: 44, borderWidth: 1, borderColor: '#cbd5e1', borderRadius: 12, paddingHorizontal: 12, fontSize: 15, color: C.ink },
  send: { backgroundColor: C.primary, borderRadius: 12, paddingHorizontal: 16, justifyContent: 'center' },
  sendText: { color: '#fff', fontWeight: '700', fontSize: 15 },
  note: { fontSize: 11, color: C.muted, paddingHorizontal: 12, paddingBottom: 8, backgroundColor: '#fff' },
});
