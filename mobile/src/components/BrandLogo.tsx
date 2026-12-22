// The brand's logo, drawn straight on the surface behind it: no white box.
// `surface` says what it sits on, and the logo picks the version that reads
// there:
//   light  white cards and pages: the full-colour logo
//   brand  the brand-colour headers (Home, customer sign-in): all white
//   dark   the dark partner headers: white, with the brand accent kept
// FyndMyTrip's own app ships those three transparent versions (assets/
// logo-color, logo-white, logo-ondark). A white-label partner's logo comes
// from their account (logo_url); on a coloured header it is painted white
// when the file can be transparent (PNG, WebP, SVG, GIF), and a JPEG, which
// always has a solid background, gives way to the brand name in white text.
import React, { useEffect, useState } from 'react';
import { Image, ImageStyle, Text } from 'react-native';
import { useApp } from '../store';
import { WHITE_LABEL } from '../config';
import { C } from '../theme';

export type Surface = 'light' | 'brand' | 'dark';

const OWN = {
  light: require('../../assets/logo-color.png'),
  brand: require('../../assets/logo-white.png'),
  dark: require('../../assets/logo-ondark.png'),
};
const OWN_RATIO = 911 / 161; // logo files with the ™ drawn in (brand/add_trademark.py)

/** Can this logo file have a transparent background? */
export const canBeTransparent = (url: string) => /\.(png|webp|svg|gif)$/i.test(String(url).split(/[?#]/)[0]) || /^data:image\/(png|webp|svg|gif)/i.test(String(url));

export function BrandLogo({ surface = 'light', height = 26, maxWidth = 170, testID }: { surface?: Surface; height?: number; maxWidth?: number; testID?: string }) {
  const { brand } = useApp();
  const url: string | undefined = WHITE_LABEL ? brand.logo_url || undefined : undefined;
  const [ratio, setRatio] = useState(4);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    setFailed(false);
    if (url) Image.getSize(url, (w, h) => h && setRatio(w / h), () => setFailed(true));
  }, [url]);

  if (!WHITE_LABEL) {
    const w = Math.min(maxWidth, height * OWN_RATIO);
    return <Image source={OWN[surface]} style={{ width: w, height: w / OWN_RATIO }} resizeMode="contain" accessibilityRole="image" accessibilityLabel={brand.name} testID={testID || 'brand-logo'} />;
  }
  const onColour = surface !== 'light';
  if (!url || failed || (onColour && !canBeTransparent(url))) {
    return <Text style={{ fontSize: height * 0.78, fontWeight: '800', letterSpacing: -0.3, color: onColour ? '#fff' : C.ink }} numberOfLines={1} testID={testID || 'brand-name'}>{brand.name}</Text>;
  }
  const w = Math.min(maxWidth, height * ratio);
  const style: ImageStyle = onColour ? { width: w, height: w / ratio, tintColor: '#fff' } : { width: w, height: w / ratio };
  return <Image source={{ uri: url }} style={style} resizeMode="contain" accessibilityRole="image" accessibilityLabel={brand.name} testID={testID || 'brand-logo'} />;
}
