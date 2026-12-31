// Test mode (demo fares) for the FyndMyTrip team: who may switch it on, and
// the one confirm-then-switch step used by Account and by an empty results
// list. See config.ts (applyTestMode) for what the switch changes.
import { Alert, Platform } from 'react-native';
import { TEST_AVAILABLE } from './config';
import { useApp } from './store';

// The platform's own team: they see the switch. Customers and agents never do.
export const TEAM_ROLES = ['super_admin', 'staff', 'partner_admin'];

export const isTeam = (user: any) => !!user && TEAM_ROLES.includes(String(user.role));

/** Returns ask(on, after?): confirms with the person, then switches. */
export function useAskTestMode() {
  const { setTestMode, toast } = useApp();
  return (on: boolean, after?: () => void) => {
    const go = () => {
      setTestMode(on).then(() => {
        toast(on ? 'Test mode on: demo fares from the demo site.' : 'Test mode off: live fares again.');
        after?.();
      });
    };
    const text = on
      ? 'The app will show the demo site\'s test flights, hotels, buses, cabs and other fares. Nothing booked there is real. You will be signed out, and you can search without signing in.'
      : 'The app goes back to live fares. You will be signed out of the demo site.';
    if (Platform.OS === 'web') { if (window.confirm(text)) go(); return; }
    Alert.alert(on ? 'Turn on test mode?' : 'Turn off test mode?', text, [{ text: 'Not now', style: 'cancel' }, { text: on ? 'Turn on' : 'Turn off', onPress: go }]);
  };
}

/** Team members on live see the "show test fares" offer. */
export const canOfferTestMode = (user: any, testMode: boolean) => TEST_AVAILABLE && !testMode && isTeam(user);
