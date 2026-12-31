// The pieces that keep a screen's header and service icons in view while it
// scrolls, as the big OTA apps do: the screen keeps its brand top bar fixed
// above the scroll view, and once its own grid of service tiles scrolls out
// of sight, a compact row of the same services slides in under that bar.
//
//   const sticky = useStickyAfter(gridEnd);      // gridEnd: bottom of the grid in the scroll content
//   <Animated.ScrollView onScroll={sticky.onScroll} scrollEventThrottle={16}>
//   <ServiceStrip services={order} top={barHeight} show={sticky} onPress={openSearch} />
import React, { useEffect, useRef, useState } from 'react';
import { Animated, NativeScrollEvent, NativeSyntheticEvent, Pressable, ScrollView, StyleSheet, Text } from 'react-native';
import { SERVICES } from '../services';
import { C, elevate } from '../theme';
import { ServiceIcon } from './ServiceIcon';

export type Sticky = { y: Animated.Value; on: boolean; shown: Animated.Value; at: number; onScroll: (e: NativeSyntheticEvent<NativeScrollEvent>) => void };

/** Tracks the scroll offset, and whether it has passed `at` (the bottom of
 * what the strip stands in for), less `cover`: the strip is about 64 points
 * tall, so from there on it hides what is left of the tiles. `shown` then
 * animates 0 to 1 in a quick fade, never stopping half way, so the strip
 * and the tiles never show through each other, even on a page too short to
 * scroll the tiles all the way out. */
export function useStickyAfter(at: number, cover = 64): Sticky {
  const y = useRef(new Animated.Value(0)).current;
  const shown = useRef(new Animated.Value(0)).current;
  const [on, setOn] = useState(false);
  useEffect(() => { Animated.timing(shown, { toValue: on ? 1 : 0, duration: 160, useNativeDriver: true }).start(); }, [on, shown]);
  const was = useRef(false);
  const atRef = useRef(at); atRef.current = at;
  // A plain function, never Animated.event with the native driver: on a
  // phone that returns an object, not a function, and a screen that calls
  // two of these from one onScroll (the partner Dashboard) crashed the app
  // on Android (Dec 29). The fade itself still runs on the native driver.
  const onScroll = useRef((e: NativeSyntheticEvent<NativeScrollEvent>) => {
    const { contentOffset, layoutMeasurement, contentSize } = e.nativeEvent;
    y.setValue(contentOffset.y);
    // At the very bottom of a short page (tall phones, few bookings) the
    // tiles can stop part-way under the top bar: show the row there too.
    const atEnd = !!layoutMeasurement && !!contentSize && contentOffset.y + layoutMeasurement.height >= contentSize.height - 4;
    const v = contentOffset.y > atRef.current - cover || (atEnd && contentOffset.y > atRef.current - cover - 96);
    if (v !== was.current) { was.current = v; setOn(v); }
  }).current;
  return { y, on, shown, at, onScroll };
}


export function ServiceStrip({ services, top, show, onPress, testID = 'sticky-services', idPrefix = 'sticky-svc' }: {
  services: string[]; top: number; show: Sticky; onPress: (svc: string) => void; testID?: string; idPrefix?: string;
}) {
  if (!services.length) return null;
  const o = show.shown;
  return (
    <Animated.View pointerEvents={show.on ? 'auto' : 'none'} accessibilityElementsHidden={!show.on} importantForAccessibility={show.on ? 'auto' : 'no-hide-descendants'}
      style={[st.strip, elevate(2), { top, opacity: o, transform: [{ translateY: o.interpolate({ inputRange: [0, 1], outputRange: [-10, 0] }) }] }]} testID={testID}>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ paddingHorizontal: 10, gap: 2, flexGrow: 1, justifyContent: services.length <= 5 ? 'space-around' : 'flex-start' }}>
        {services.map((k) => (
          <Pressable key={k} testID={`${idPrefix}-${k}`} accessibilityRole="button" accessibilityLabel={`Book ${SERVICES[k].label}`} onPress={() => onPress(k)} style={({ pressed }) => [st.tile, pressed && { opacity: 0.6 }]}>
            <ServiceIcon svc={k} size={30} />
            <Text style={st.t} numberOfLines={1}>{SERVICES[k].label}</Text>
          </Pressable>
        ))}
      </ScrollView>
    </Animated.View>
  );
}

const st = StyleSheet.create({
  strip: { position: 'absolute', left: 0, right: 0, zIndex: 2, backgroundColor: '#fff', paddingVertical: 7, borderBottomLeftRadius: 18, borderBottomRightRadius: 18 },
  tile: { width: 66, alignItems: 'center', paddingVertical: 2 },
  t: { fontSize: 10.5, fontWeight: '700', color: C.ink, marginTop: 4 },
});
