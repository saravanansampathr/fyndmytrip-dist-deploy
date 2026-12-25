// Older link to the travellers step. Travellers are now filled in on the trip's
// own page (details), so this screen shows the same form for a pick in progress.
import React, { useRef, useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView } from 'react-native';
import { useLocalSearchParams } from 'expo-router';
import { SERVICES, serviceFor } from '../src/services';
import { flow } from '../src/store';
import { money } from '../src/money';
import { Button, Empty, StickyBar, Trust } from '../src/components/ui';
import { TravellerForm, TravellerFormHandle } from '../src/components/TravellerForm';

export default function Travellers() {
  const { svc: key } = useLocalSearchParams<{ svc: string }>();
  const svc = serviceFor(key);
  const pick = flow.pick;
  const form = useRef<TravellerFormHandle>(null);
  const [busy, setBusy] = useState(false);
  if (!pick || pick.svc !== svc.key) return <Empty title="Please start your search again" />;
  return (
    <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={90}>
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 130 }} keyboardShouldPersistTaps="handled">
        <TravellerForm ref={form} svc={svc} pick={pick} />
        <Trust />
      </ScrollView>
      <StickyBar label="Estimated" amount={money(pick.estimate)}>
        <Button title="Continue to payment" icon="arrow-forward" busy={busy} onPress={async () => { setBusy(true); await form.current?.submit(); setBusy(false); }} testID="to-payment" />
      </StickyBar>
    </KeyboardAvoidingView>
  );
}
