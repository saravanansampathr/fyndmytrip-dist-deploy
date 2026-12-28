// Sign in (password or one-time code), create an account, or reset a forgotten
// password: the full screen, opened from booking steps and notifications.
// The form itself is src/components/AuthForm.tsx (also shown straight on the
// Account, My Trips, Wallet and Dashboard tabs when signed out).
import React from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import { Ionicons } from '@expo/vector-icons';
import { router, useLocalSearchParams } from 'expo-router';
import { isPartner } from '../src/roles';
import { AuthFields, useAuthFlow, WhoSwitch } from '../src/components/AuthForm';
import { C } from '../src/theme';
import { BrandLogo } from '../src/components/BrandLogo';

export default function Login() {
  const { mode: m0, who: w0 } = useLocalSearchParams<{ mode?: string; who?: string }>();
  const flow = useAuthFlow({
    mode: m0, who: w0,
    onSignedIn: (user, who) => {
      if (isPartner(user) && who === 'partner') { if (router.canDismiss()) router.dismissAll(); router.replace('/partner'); return; }
      if (router.canGoBack()) router.back(); else router.replace('/');
    },
  });
  const ins = useSafeAreaInsets();
  const P = flow.P;
  const close = () => (router.canGoBack() ? router.back() : router.replace('/'));
  return (
    <KeyboardAvoidingView style={{ flex: 1, backgroundColor: C.bg }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <StatusBar style="light" />
      <ScrollView contentContainerStyle={{ paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <View style={{ backgroundColor: P ? C.navy : C.primary, paddingTop: ins.top + 10, paddingHorizontal: 16, paddingBottom: 56, borderBottomLeftRadius: 28, borderBottomRightRadius: 28 }}>
          <View style={{ flexDirection: 'row', alignItems: 'center' }}>
            <View style={{ flex: 1 }}>
              <BrandLogo surface={P ? 'dark' : 'brand'} height={26} />
            </View>
            <Pressable onPress={close} accessibilityRole="button" accessibilityLabel="Close" hitSlop={10} testID="login-close" style={{ width: 36, height: 36, borderRadius: 18, backgroundColor: 'rgba(255,255,255,0.18)', alignItems: 'center', justifyContent: 'center' }}><Ionicons name="close" size={20} color="#fff" /></Pressable>
          </View>
          <Text style={{ color: '#fff', fontSize: 26, fontWeight: '800', marginTop: 22, letterSpacing: -0.4 }} accessibilityRole="header">{flow.title}</Text>
          <Text style={{ color: 'rgba(255,255,255,0.85)', marginTop: 4 }}>{flow.subtitle}</Text>
          <View style={{ marginTop: 18 }}>
            <WhoSwitch flow={flow} dark />
          </View>
        </View>
        <View style={{ paddingHorizontal: 16, marginTop: -34 }}>
          <AuthFields flow={flow} />
        </View>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}
