import React from 'react';
import { Platform } from 'react-native';
import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { AppProvider } from '../src/store';
import { BotCheck } from '../src/components/BotCheck';
import { C } from '../src/theme';
import { UpdateGate } from '../src/UpdateGate';

export default function RootLayout() {
  return (
    <SafeAreaProvider>
      <UpdateGate>
      <AppProvider>
        <StatusBar style="dark" />
        <BotCheck />
        <Stack screenOptions={{
          headerTintColor: C.ink, headerTitleStyle: { fontWeight: '700', fontSize: 17 }, headerShadowVisible: false,
          headerStyle: { backgroundColor: '#fff' }, contentStyle: { backgroundColor: C.bg }, headerBackButtonDisplayMode: 'minimal',
          animation: Platform.OS === 'android' ? 'slide_from_right' : 'default',
        }}>
          <Stack.Screen name="(tabs)" options={{ headerShown: false }} />
          <Stack.Screen name="search" options={{ title: 'Search' }} />
          <Stack.Screen name="results" options={{ title: 'Results' }} />
          <Stack.Screen name="details" options={{ title: 'Review' }} />
          <Stack.Screen name="travellers" options={{ title: 'Traveller details' }} />
          <Stack.Screen name="payment" options={{ title: 'Payment' }} />
          <Stack.Screen name="done" options={{ headerShown: false, gestureEnabled: false }} />
          <Stack.Screen name="trip" options={{ title: 'Trip details' }} />
          <Stack.Screen name="profile" options={{ title: 'Profile' }} />
          <Stack.Screen name="notifications" options={{ title: 'Notifications' }} />
          <Stack.Screen name="topup" options={{ title: 'Add money' }} />
          <Stack.Screen name="assistant" options={{ title: 'Travel assistant' }} />
          <Stack.Screen name="login" options={{ headerShown: false, presentation: 'modal' }} />
        </Stack>
      </AppProvider>
      </UpdateGate>
    </SafeAreaProvider>
  );
}
