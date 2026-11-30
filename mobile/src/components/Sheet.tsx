// Bottom sheet: slides up over the screen with a grab handle, a title and a
// close button. `full` makes it fill the screen (search pickers).
import React from 'react';
import { KeyboardAvoidingView, Modal, Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { C, T } from '../theme';

export function Sheet({ open, onClose, title, children, full, footer, testID }: {
  open: boolean; onClose: () => void; title?: string; children: React.ReactNode; full?: boolean; footer?: React.ReactNode; testID?: string;
}) {
  const ins = useSafeAreaInsets();
  return (
    <Modal visible={open} transparent animationType="slide" onRequestClose={onClose} statusBarTranslucent>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <Pressable style={st.scrim} onPress={onClose} accessibilityLabel="Close" />
        <View testID={testID} style={[st.sheet, full ? { top: Math.max(ins.top, 12) + 8 } : { maxHeight: '88%' }, { paddingBottom: footer ? 0 : Math.max(ins.bottom, 16) }]}>
          <View style={st.handle} />
          <View style={st.head}>
            <Text style={[T.h, { flex: 1, fontSize: 18 }]} accessibilityRole="header">{title}</Text>
            <Pressable onPress={onClose} accessibilityRole="button" accessibilityLabel="Close" hitSlop={10} style={st.close} testID={testID ? testID + '-close' : undefined}><Ionicons name="close" size={20} color={C.ink} /></Pressable>
          </View>
          <View style={full ? { flex: 1 } : { flexShrink: 1 }}>{children}</View>
          {footer ? <View style={[st.footer, { paddingBottom: Math.max(ins.bottom, 14) }]}>{footer}</View> : null}
        </View>
      </KeyboardAvoidingView>
    </Modal>
  );
}

const st = StyleSheet.create({
  scrim: { ...StyleSheet.absoluteFill, backgroundColor: 'rgba(15,23,42,0.45)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: '#fff', borderTopLeftRadius: 24, borderTopRightRadius: 24, overflow: 'hidden' },
  handle: { alignSelf: 'center', width: 40, height: 5, borderRadius: 3, backgroundColor: '#d5dae3', marginTop: 8 },
  head: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 16, paddingTop: 10, paddingBottom: 12 },
  close: { width: 34, height: 34, borderRadius: 17, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
  footer: { paddingHorizontal: 16, paddingTop: 12, borderTopWidth: 1, borderTopColor: C.hair, backgroundColor: '#fff' },
});
