// Large-title header for the main tabs (My Trips, Offers, Wallet, Account),
// like the iOS / Material large app bar. `brand` paints it in the brand colour.
import React from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Ionicons } from '@expo/vector-icons';
import { C } from '../theme';

export function TabHeader({ title, sub, right, brand, children }: { title: string; sub?: string; right?: React.ReactNode; brand?: boolean; children?: React.ReactNode }) {
  const ins = useSafeAreaInsets();
  const fg = brand ? '#fff' : C.ink;
  return (
    <View style={[st.wrap, { paddingTop: ins.top + 10 }, brand && { backgroundColor: C.primary, borderBottomWidth: 0 }]}>
      <View style={{ flexDirection: 'row', alignItems: 'center' }}>
        <View style={{ flex: 1 }}>
          <Text accessibilityRole="header" style={[st.title, { color: fg }]}>{title}</Text>
          {sub ? <Text style={[st.sub, brand && { color: 'rgba(255,255,255,0.85)' }]} numberOfLines={1}>{sub}</Text> : null}
        </View>
        {right}
      </View>
      {children}
    </View>
  );
}

export function IconButton({ icon, onPress, label, light, badge, testID }: { icon: any; onPress: () => void; label: string; light?: boolean; badge?: number; testID?: string }) {
  return (
    <Pressable onPress={onPress} accessibilityRole="button" accessibilityLabel={label} hitSlop={8} testID={testID} style={[st.ib, light && { backgroundColor: 'rgba(255,255,255,0.18)' }]}>
      <Ionicons name={icon} size={21} color={light ? '#fff' : C.ink} />
      {badge ? <View style={st.badge}><Text style={st.badgeT} testID={testID ? testID + '-badge' : undefined}>{badge > 9 ? '9+' : badge}</Text></View> : null}
    </Pressable>
  );
}

const st = StyleSheet.create({
  wrap: { backgroundColor: '#fff', paddingHorizontal: 16, paddingBottom: 12, borderBottomWidth: 1, borderBottomColor: C.hair },
  title: { fontSize: 28, fontWeight: '800', letterSpacing: -0.5 },
  sub: { fontSize: 13, color: C.muted, marginTop: 2 },
  ib: { width: 40, height: 40, borderRadius: 20, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center', marginLeft: 8 },
  badge: { position: 'absolute', top: 4, right: 4, minWidth: 17, height: 17, borderRadius: 9, backgroundColor: C.gold, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 3, borderWidth: 1.5, borderColor: '#fff' },
  badgeT: { fontSize: 9.5, fontWeight: '800', color: C.ink },
});
