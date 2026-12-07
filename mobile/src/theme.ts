// Design tokens for the app: brand colour, neutrals, radius, elevation and
// type scale. The main colour comes from the build settings (app.json
// extra.primaryColor, or APP_PRIMARY_COLOR for a white-label app), so a
// partner's own app is painted in their colour everywhere.
import Constants from 'expo-constants';
import { Platform, ViewStyle } from 'react-native';

const raw = String((Constants.expoConfig?.extra as any)?.primaryColor || '#ff234f');
const brand = /^#[0-9a-fA-F]{6}$/.test(raw) ? raw : '#ff234f';
// The dark colour of headers and partner screens: the partner's second brand
// colour in their own app (APP_SECONDARY_COLOR / brand.json secondary_color).
const raw2 = String((Constants.expoConfig?.extra as any)?.secondaryColor || '#14213d');
const dark = /^#[0-9a-fA-F]{6}$/.test(raw2) ? raw2 : '#14213d';

/** Mix a hex colour with white (t > 0) or black (t < 0). */
export function shade(hex: string, t: number) {
  const n = parseInt(hex.slice(1), 16);
  const ch = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map((c) => Math.round(t >= 0 ? c + (255 - c) * t : c * (1 + t)));
  return '#' + ch.map((c) => c.toString(16).padStart(2, '0')).join('');
}

export const C = {
  primary: brand,
  primaryDark: shade(brand, -0.18),
  primarySoft: shade(brand, 0.9),
  primaryTint: shade(brand, 0.95),
  ink: '#0f172a',
  text: '#1e293b',
  muted: '#64748b',
  faint: '#94a3b8',
  line: '#e7eaf0',
  hair: '#f1f3f7',
  bg: '#f3f5f9',
  card: '#ffffff',
  ok: '#15803d',
  okBg: '#dcfce7',
  warn: '#b45309',
  warnBg: '#fef3c7',
  err: '#dc2626',
  errBg: '#fee2e2',
  navy: dark,
  navySoft: shade(dark, 0.12),
  gold: '#f5b301',
};

export const R = 16;

/** Soft card shadow that looks the same on iOS, Android and web. */
export const elevate = (level = 1): ViewStyle => Platform.select({
  android: { elevation: level * 2 },
  default: { shadowColor: '#0f172a', shadowOpacity: 0.06 + level * 0.02, shadowRadius: 6 + level * 4, shadowOffset: { width: 0, height: level * 2 } },
}) as ViewStyle;

export const T = {
  display: { fontSize: 26, fontWeight: '800' as const, color: C.ink, letterSpacing: -0.4 },
  title: { fontSize: 20, fontWeight: '800' as const, color: C.ink, letterSpacing: -0.2 },
  h: { fontSize: 17, fontWeight: '700' as const, color: C.ink },
  body: { fontSize: 15, color: C.text },
  small: { fontSize: 13, color: C.muted },
  tiny: { fontSize: 11, color: C.muted, fontWeight: '600' as const, letterSpacing: 0.3, textTransform: 'uppercase' as const },
};

/** One colour per service for tiles and trip cards. */
export const SVC_COLOR: Record<string, string> = {
  flight: '#2563eb', hotel: '#9333ea', bus: '#ea580c', cab: '#0d9488', holiday: '#db2777',
  cruise: '#0284c7', activity: '#65a30d', insurance: '#4f46e5', visa: '#ca8a04',
};

/** A diagonal gradient fill (solid colour first, for any renderer that
 *  cannot paint CSS gradients). */
export const grad = (from: string, to: string, angle = 135): ViewStyle => ({
  backgroundColor: from,
  backgroundImage: `linear-gradient(${angle}deg, ${from} 0%, ${to} 100%)`,
} as ViewStyle);

/** Soft photo shade so white text stays readable on any picture. */
export const shadeBottom = { backgroundImage: 'linear-gradient(180deg, rgba(15,23,42,0) 35%, rgba(15,23,42,0.78) 100%)' } as ViewStyle;
