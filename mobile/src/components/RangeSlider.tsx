// A slider with one or two thumbs (price range, "no longer than"). Drag a
// thumb or tap the track; values snap to `step`. Works with touch on phones
// and with the mouse on the web build.
import React, { useMemo, useRef, useState } from 'react';
import { LayoutChangeEvent, PanResponder, StyleSheet, View } from 'react-native';
import { C } from '../theme';

const THUMB = 26;

export function RangeSlider({ min, max, step = 1, low, high, onChange, single, testID }: {
  min: number; max: number; step?: number; low: number; high: number; single?: boolean;
  onChange: (low: number, high: number, done: boolean) => void; testID?: string;
}) {
  const [w, setW] = useState(0);
  const span = Math.max(1, max - min);
  const snap = (v: number) => Math.min(max, Math.max(min, Math.round((v - min) / step) * step + min));
  const toX = (v: number) => ((v - min) / span) * w;
  // Latest values for the responders (they are made once).
  const live = useRef({ low, high, w, onChange, active: 'high' as 'low' | 'high', startX: 0 });
  live.current.low = low; live.current.high = high; live.current.w = w; live.current.onChange = onChange;

  const pan = useMemo(() => PanResponder.create({
    onStartShouldSetPanResponder: () => true,
    onMoveShouldSetPanResponder: () => true,
    onPanResponderTerminationRequest: () => false,
    onPanResponderGrant: (e) => {
      const x = e.nativeEvent.locationX;
      const L = live.current;
      const lx = ((L.low - min) / span) * L.w, hx = ((L.high - min) / span) * L.w;
      L.active = single ? 'high' : (x < lx || Math.abs(x - lx) < Math.abs(x - hx)) ? 'low' : 'high';
      L.startX = x;
      move(x, false);
    },
    onPanResponderMove: (_e, g) => move(live.current.startX + g.dx, false),
    onPanResponderRelease: (_e, g) => move(live.current.startX + g.dx, true),
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }), [min, max, step, single]);

  function move(x: number, done: boolean) {
    const L = live.current;
    const v = toVLive(x, L.w);
    if (L.active === 'low') L.onChange(Math.min(v, L.high), L.high, done);
    else L.onChange(single ? min : L.low, Math.max(v, single ? min : L.low), done);
  }
  function toVLive(x: number, width: number) {
    return snap(min + (Math.min(width, Math.max(0, x)) / Math.max(1, width)) * span);
  }

  const lx = single ? 0 : toX(low), hx = toX(high);
  return (
    <View style={st.wrap} onLayout={(e: LayoutChangeEvent) => setW(e.nativeEvent.layout.width - THUMB)} testID={testID}
      accessible accessibilityRole="adjustable" accessibilityValue={{ min, max, now: high }}
      accessibilityActions={[{ name: 'increment' }, { name: 'decrement' }]}
      onAccessibilityAction={(e) => { const d = e.nativeEvent.actionName === 'increment' ? step : -step; onChange(single ? min : low, snap(high + d), true); }}>
      <View style={{ marginHorizontal: THUMB / 2 }} pointerEvents="box-only" {...pan.panHandlers}>
        <View style={st.hit}>
          <View style={st.track} />
          <View style={[st.fill, { left: lx, width: Math.max(0, hx - lx) }]} />
          {!single ? <View style={[st.thumb, { left: lx - THUMB / 2 }]} testID={testID ? testID + '-low' : undefined} /> : null}
          <View style={[st.thumb, { left: hx - THUMB / 2 }]} testID={testID ? testID + '-high' : undefined} />
        </View>
      </View>
    </View>
  );
}

const st = StyleSheet.create({
  wrap: { paddingVertical: 4 },
  hit: { height: 36, justifyContent: 'center' },
  track: { height: 4, borderRadius: 2, backgroundColor: C.line },
  fill: { position: 'absolute', height: 4, borderRadius: 2, backgroundColor: C.primary },
  thumb: { position: 'absolute', top: 5, width: THUMB, height: THUMB, borderRadius: THUMB / 2, backgroundColor: '#fff', borderWidth: 2, borderColor: C.primary, shadowColor: '#0f172a', shadowOpacity: 0.18, shadowRadius: 4, shadowOffset: { width: 0, height: 2 }, elevation: 3 },
});
