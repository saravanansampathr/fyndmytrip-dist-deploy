import React from 'react';
import { ActivityIndicator, Platform, View } from 'react-native';
import { Tabs } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { C } from '../../src/theme';
import { useApp } from '../../src/store';

const icon = (on: string, off: string) => ({ color, focused }: { color: any; focused: boolean }) => <Ionicons name={(focused ? on : off) as any} color={color as string} size={24} />;

export default function TabsLayout() {
  const { partner, ready } = useApp();
  const ins = useSafeAreaInsets();
  // Wait until the saved sign-in is restored, so a partner's tabs exist
  // before the first screen is chosen.
  if (!ready) return <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: C.bg }}><ActivityIndicator color={C.primary} /></View>;
  return (
    <Tabs screenOptions={{
      headerShown: false, tabBarActiveTintColor: C.primary, tabBarInactiveTintColor: '#7b8496',
      tabBarLabelStyle: { fontSize: 11, fontWeight: '600', marginBottom: Platform.OS === 'web' ? 4 : 0 },
      tabBarStyle: { height: 62 + ins.bottom, paddingTop: 6, paddingBottom: Math.max(ins.bottom, 6), borderTopColor: C.hair, backgroundColor: '#fff' },
      sceneStyle: { backgroundColor: C.bg },
    }}>
      <Tabs.Screen name="index" options={{ title: 'Home', tabBarButtonTestID: 'tab-home', tabBarIcon: icon('home', 'home-outline') }} />
      <Tabs.Screen name="partner" options={{ title: 'Dashboard', href: partner ? undefined : null, tabBarButtonTestID: 'tab-partner', tabBarIcon: icon('grid', 'grid-outline') }} />
      <Tabs.Screen name="trips" options={{ title: partner ? 'Bookings' : 'My Trips', tabBarButtonTestID: 'tab-trips', tabBarIcon: icon('briefcase', 'briefcase-outline') }} />
      <Tabs.Screen name="offers" options={{ title: 'Offers', href: partner ? null : undefined, tabBarButtonTestID: 'tab-offers', tabBarIcon: icon('pricetags', 'pricetags-outline') }} />
      <Tabs.Screen name="wallet" options={{ title: 'Wallet', tabBarButtonTestID: 'tab-wallet', tabBarIcon: icon('wallet', 'wallet-outline') }} />
      <Tabs.Screen name="account" options={{ title: 'Account', tabBarButtonTestID: 'tab-account', tabBarIcon: icon('person-circle', 'person-circle-outline') }} />
    </Tabs>
  );
}
