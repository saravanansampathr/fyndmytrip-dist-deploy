// A picker or list opened from a screen (cities, dates, travellers, filters,
// options). It opens as its own plain full screen with a Back arrow and a title,
// never as a panel floating over the screen behind it (Dec 23 2026: one screen
// at a time, so nobody is unsure where they are). The name stays Sheet so every
// screen that opens one keeps working unchanged.
import React from 'react';
import { KeyboardAvoidingView, Modal, Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { C, T } from '../theme';

export function Sheet({ open, onClose, title, children, footer, testID }: {
  open: boolean; onClose: () => void; title?: string; children: React.ReactNode; full?: boolean; footer?: React.ReactNode; testID?: string;
}) {
  const ins = useSafeAreaInsets();
  return (
    <Modal visible={open} animationType="slide" onRequestClose={onClose} presentationStyle="fullScreen" statusBarTranslucent>
      <KeyboardAvoidingView style={{ flex: 1, backgroundColor: '#fff' }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <View testID={testID} style={[st.page, { paddingTop: Math.max(ins.top, 12), paddingBottom: footer ? 0 : Math.max(ins.bottom, 12) }]}>
          <View style={st.head}>
            <Pressable onPress={onClose} accessibilityRole="button" accessibilityLabel="Back" hitSlop={12} style={st.back} testID={testID ? testID + '-close' : undefined}>
              <Ionicons name="arrow-back" size={22} color={C.ink} />
            </Pressable>
            <Text style={[T.h, st.title]} accessibilityRole="header" numberOfLines={1}>{title}</Text>
          </View>
          <View style={{ flex: 1 }}>{children}</View>
          {footer ? <View style={[st.footer, { paddingBottom: Math.max(ins.bottom, 14) }]}>{footer}</View> : null}
        </View>
      </KeyboardAvoidingView>
    </Modal>
  );
}

const st = StyleSheet.create({
  page: { flex: 1, backgroundColor: '#fff' },
  head: { flexDirection: 'row', alignItems: 'center', gap: 6, paddingHorizontal: 8, paddingTop: 6, paddingBottom: 10, borderBottomWidth: 1, borderBottomColor: C.hair },
  back: { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center' },
  title: { flex: 1, fontSize: 18 },
  footer: { paddingHorizontal: 16, paddingTop: 12, borderTopWidth: 1, borderTopColor: C.hair, backgroundColor: '#fff' },
});
