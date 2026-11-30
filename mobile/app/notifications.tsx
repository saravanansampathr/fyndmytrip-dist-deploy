// Notifications: payment due, trips coming up, confirmations, refunds and
// new offers. Opening the screen marks them as seen.
import React, { useCallback, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { router, useFocusEffect } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { flow, useApp } from '../src/store';
import { Note, loadInbox, markSeen, seenIds } from '../src/inbox';
import { Button, Empty, SkeletonCards } from '../src/components/ui';
import { C, elevate } from '../src/theme';

const TONE: Record<string, [string, string]> = { warn: [C.warnBg, C.warn], ok: [C.okBg, C.ok], brand: [C.primarySoft, C.primary], plain: ['#eef1f6', C.muted], err: [C.errBg, C.err] };

export default function Notifications() {
  const { user } = useApp();
  const [list, setList] = useState<Note[] | null>(null);
  const [seen, setSeen] = useState<string[]>([]);
  const [refreshing, setRefreshing] = useState(false);
  const load = useCallback(async () => {
    const [n, s] = await Promise.all([loadInbox(user), seenIds()]);
    setList(n); setSeen(s); markSeen(n.map((x) => x.id));
  }, [user?.id]);
  useFocusEffect(useCallback(() => { load(); }, [load]));

  const open = (n: Note) => {
    if (n.trip) { flow.trips[n.trip.id] = n.trip; router.push({ pathname: '/trip', params: { id: String(n.trip.id) } }); }
    else if (n.offer) router.navigate('/offers');
  };

  if (!list) return <SkeletonCards n={4} />;
  return (
    <FlatList
      data={list}
      keyExtractor={(n) => n.id}
      contentContainerStyle={{ padding: 16, paddingBottom: 32 }}
      refreshControl={<RefreshControl refreshing={refreshing} tintColor={C.primary} colors={[C.primary]} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}
      ListHeaderComponent={!user ? (
        <View style={[st.card, elevate(1), { alignItems: 'center' }]}>
          <Ionicons name="notifications-outline" size={22} color={C.primary} />
          <Text style={{ flex: 1, color: C.text }}>Sign in to get updates about your bookings here.</Text>
          <Button small kind="soft" title="Sign in" onPress={() => router.push('/login')} />
        </View>
      ) : undefined}
      ListEmptyComponent={<Empty icon="notifications-off-outline" title="You're all caught up" text="Booking updates and new offers will show up here." />}
      renderItem={({ item: n }) => {
        const [bg, fg] = TONE[n.tone] || TONE.plain;
        const unread = !seen.includes(n.id);
        return (
          <Pressable onPress={() => open(n)} style={({ pressed }) => [st.card, elevate(1), pressed && { opacity: 0.85 }]} testID="note" accessibilityRole="button">
            <View style={[st.ic, { backgroundColor: bg }]}><Ionicons name={n.icon as any} size={20} color={fg} /></View>
            <View style={{ flex: 1 }}>
              <Text style={{ fontWeight: '700', color: C.ink, fontSize: 15 }}>{n.title}</Text>
              <Text style={{ color: C.muted, fontSize: 13, marginTop: 2, lineHeight: 18 }}>{n.text}</Text>
            </View>
            {unread ? <View style={st.dot} accessibilityLabel="New" /> : null}
          </Pressable>
        );
      }}
    />
  );
}

const st = StyleSheet.create({
  card: { flexDirection: 'row', gap: 12, alignItems: 'flex-start', backgroundColor: '#fff', borderRadius: 16, padding: 14, marginBottom: 10 },
  ic: { width: 40, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center' },
  dot: { width: 9, height: 9, borderRadius: 5, backgroundColor: C.primary, marginTop: 6 },
});
