// One icon per service, drawn the same way on every screen: a filled,
// unmistakable glyph (a plane, a bed, a bus, a taxi, an island, a ship, a
// ferris wheel, an insured plane, a passport) instead of thin outlines.
//   solid  white glyph on the service's colour gradient (Home tiles, search tabs)
//   soft   service-coloured glyph on a light tint (cards and lists)
//   plain  the glyph alone
import React from 'react';
import { View, ViewStyle } from 'react-native';
import { MaterialCommunityIcons } from '@expo/vector-icons';
import { SVC_COLOR, grad, shade } from '../theme';

export const SVC_GLYPH: Record<string, keyof typeof MaterialCommunityIcons.glyphMap> = {
  flight: 'airplane', hotel: 'bed', bus: 'bus', cab: 'taxi', holiday: 'island',
  cruise: 'ferry', activity: 'ferris-wheel', insurance: 'shield-airplane', visa: 'passport',
};

export function ServiceIcon({ svc, size = 48, variant = 'solid', color, style }: { svc: string; size?: number; variant?: 'solid' | 'soft' | 'plain'; color?: string; style?: ViewStyle }) {
  const c = SVC_COLOR[svc] || '#64748b';
  const glyph = SVC_GLYPH[svc] || 'compass';
  if (variant === 'plain') return <MaterialCommunityIcons name={glyph} size={size} color={color || c} />;
  const g = Math.round(size * 0.54);
  const box: ViewStyle = { width: size, height: size, borderRadius: Math.round(size * 0.32), alignItems: 'center', justifyContent: 'center' };
  if (variant === 'soft') {
    return <View style={[box, { backgroundColor: shade(c, 0.88) }, style]}><MaterialCommunityIcons name={glyph} size={g} color={shade(c, -0.08)} /></View>;
  }
  return (
    <View style={[box, grad(shade(c, 0.12), shade(c, -0.22), 145), { shadowColor: c, shadowOpacity: 0.28, shadowRadius: 8, shadowOffset: { width: 0, height: 4 }, elevation: 3 }, style]}>
      <View pointerEvents="none" style={{ position: 'absolute', top: 0, left: 0, right: 0, height: size * 0.5, borderTopLeftRadius: box.borderRadius, borderTopRightRadius: box.borderRadius, backgroundColor: 'rgba(255,255,255,0.10)' }} />
      <MaterialCommunityIcons name={glyph} size={g} color="#fff" />
    </View>
  );
}
