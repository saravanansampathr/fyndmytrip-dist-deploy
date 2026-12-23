// The look a tenant picked in the portal (Template gallery → Customise), read from
// /whitelabel/current at app start: the search button's text and its shape. Colours in a
// partner's own app come from its build (scripts/partner-brand.js), so they are not read here.
import type { ViewStyle } from 'react-native';

const SAFE = /^[^<>"\\\u0000-\u001f]{1,24}$/;

/** The partner's own search button text, if they set one (max 24 characters, like the portal). */
export function ctaLabel(brand: any): string {
  const t = String(brand?.theme?.cta_label || '').trim();
  return SAFE.test(t) ? t : '';
}

/** Button corners for the partner's chosen shape: pill, rounded (default) or square. */
export function ctaShape(brand: any): ViewStyle {
  const b = brand?.theme?.button_style;
  return b === 'pill' ? { borderRadius: 999 } : b === 'square' ? { borderRadius: 4 } : {};
}
