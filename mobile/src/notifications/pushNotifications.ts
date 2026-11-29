import Constants from 'expo-constants';
import * as Notifications from 'expo-notifications';
import * as SecureStore from 'expo-secure-store';
import { Linking, Platform } from 'react-native';

import { api } from '@/src/api/endpoints';

const PUSH_TOKEN_KEY = 'mmutech.push.token';
const PUSH_PREFERENCE_KEY = 'mmutech.push.enabled';

let currentToken: string | null = null;
let configured = false;

export function isPushSupported(): boolean {
  return Platform.OS === 'ios' || Platform.OS === 'android';
}

async function readStoredToken(): Promise<string | null> {
  try {
    return await SecureStore.getItemAsync(PUSH_TOKEN_KEY);
  } catch {
    return null;
  }
}

async function writeStoredToken(token: string): Promise<void> {
  try {
    await SecureStore.setItemAsync(PUSH_TOKEN_KEY, token);
  } catch {
    // Registration with the API still succeeded; storage is only a cache.
  }
}

async function clearStoredToken(): Promise<void> {
  try {
    await SecureStore.deleteItemAsync(PUSH_TOKEN_KEY);
  } catch {
    // Ignore storage failures; the in-memory token is cleared separately.
  }
}

/** Configure foreground presentation and the Android channel once. */
export function configurePushNotifications(): void {
  if (!isPushSupported() || configured) return;
  configured = true;

  Notifications.setNotificationHandler({
    handleNotification: async () => ({
      shouldShowBanner: true,
      shouldShowList: true,
      shouldPlaySound: true,
      shouldSetBadge: false,
    }),
  });

  if (Platform.OS === 'android') {
    void Notifications.setNotificationChannelAsync('default', {
      name: 'NetVouch alerts',
      importance: Notifications.AndroidImportance.HIGH,
      vibrationPattern: [0, 250, 250, 250],
      lightColor: '#2563EB',
      sound: 'default',
    });
  }
}

async function readPushPreference(): Promise<boolean> {
  if (!isPushSupported()) return false;

  try {
    const stored = await SecureStore.getItemAsync(PUSH_PREFERENCE_KEY);

    // Existing installs default to enabled; only an explicit Off is persisted.
    return stored === null || stored === 'true';
  } catch {
    return true;
  }
}

async function writePushPreference(enabled: boolean): Promise<void> {
  try {
    await SecureStore.setItemAsync(PUSH_PREFERENCE_KEY, enabled ? 'true' : 'false');
  } catch {
    // Ignore storage failures; the in-memory toggle still applies this session.
  }
}

/** Whether this device currently has a token registered with the API. */
export async function isPushRegistered(): Promise<boolean> {
  if (!isPushSupported()) return false;

  return Boolean(currentToken ?? (await readStoredToken()));
}

/** The saved user preference, independent of registration success. */
export async function isPushPreferenceEnabled(): Promise<boolean> {
  return readPushPreference();
}

/** True only when the user wants pushes and this device is registered. */
export async function isPushEnabled(): Promise<boolean> {
  if (!isPushSupported()) return false;

  const [preference, registered] = await Promise.all([
    readPushPreference(),
    isPushRegistered(),
  ]);

  return preference && registered;
}

/**
 * Ask the operating system for notification permission. This is called from the
 * Account toggle so the native dialog appears in response to the user action.
 */
export async function requestPushPermission(): Promise<boolean> {
  if (!isPushSupported()) return false;

  configurePushNotifications();

  try {
    const status = await Notifications.requestPermissionsAsync();

    return status.granted
      || status.ios?.status === Notifications.IosAuthorizationStatus.PROVISIONAL;
  } catch {
    return false;
  }
}

/** Persist the preference and apply it immediately. Returns the resulting state. */
export async function setPushNotificationsEnabled(enabled: boolean): Promise<boolean> {
  if (!isPushSupported()) return false;

  if (enabled && ! await requestPushPermission()) {
    // Keep the saved preference in sync with the device so a denied prompt does
    // not silently queue notifications the user cannot see.
    await api.notifications.updatePreference(false).catch(() => undefined);
    await writePushPreference(false);
    await unregisterPushNotifications();

    return false;
  }

  // The account-level preference controls both queued in-app notifications and
  // Expo delivery, so web and mobile toggles stay in sync.
  await api.notifications.updatePreference(enabled).catch(() => undefined);
  await writePushPreference(enabled);

  if (!enabled) {
    await unregisterPushNotifications();
    return false;
  }

  return Boolean(await registerForPushNotifications({ prompt: false }));
}

export async function hasPushPermission(): Promise<boolean> {
  if (!isPushSupported()) return false;

  try {
    const status = await Notifications.getPermissionsAsync();

    return status.granted
      || status.ios?.status === Notifications.IosAuthorizationStatus.PROVISIONAL;
  } catch {
    return false;
  }
}

/** Open the device settings screen so a previously denied prompt can be revisited. */
export async function openPushSettings(): Promise<boolean> {
  if (!isPushSupported()) return false;

  try {
    await Linking.openSettings();
    return true;
  } catch {
    return false;
  }
}

/**
 * Ask for permission, obtain the Expo push token, and register it with the API.
 * Pass `prompt: false` when the caller already requested permission so the OS
 * dialog is tied directly to the user's enable action. Returns null when the
 * device cannot receive push notifications; callers must treat that as a normal
 * outcome rather than an error.
 */
export async function registerForPushNotifications(
  options: { prompt?: boolean } = {},
): Promise<string | null> {
  if (!isPushSupported()) return null;
  configurePushNotifications();

  try {
    let permission = await Notifications.getPermissionsAsync();
    let granted = permission.granted
      || permission.ios?.status === Notifications.IosAuthorizationStatus.PROVISIONAL;

    if (!granted && options.prompt === false) return null;

    if (!granted) {
      permission = await Notifications.requestPermissionsAsync();
      granted = permission.granted
        || permission.ios?.status === Notifications.IosAuthorizationStatus.PROVISIONAL;
    }

    if (!granted) return null;

    const projectId = (Constants.expoConfig?.extra?.eas as { projectId?: string } | undefined)?.projectId;
    const expoToken = await Notifications.getExpoPushTokenAsync(
      projectId ? { projectId } : undefined,
    );
    const token = expoToken.data;

    if (!token || currentToken === token) return token || null;

    const previous = currentToken ?? (await readStoredToken());

    if (previous && previous !== token) {
      await api.notifications.unregister(previous).catch(() => undefined);
    }

    await api.notifications.register({
      token,
      platform: Platform.OS,
      device_name: `NetVouch ${Platform.OS}`,
    });

    currentToken = token;
    await writeStoredToken(token);

    return token;
  } catch {
    return null;
  }
}

/** Stop pushes on this device. Safe to call when no token was registered. */
export async function unregisterPushNotifications(): Promise<void> {
  const token = currentToken ?? (await readStoredToken());
  currentToken = null;
  await clearStoredToken();

  if (!token || !isPushSupported()) return;

  try {
    await api.notifications.unregister(token);
  } catch {
    // Best effort: the token may already be gone or the session expired.
  }
}

/** Listen for notification taps and forward their routing data. */
export function addNotificationResponseListener(
  listener: (data: Record<string, unknown>) => void,
): () => void {
  if (!isPushSupported()) return () => undefined;

  const subscription = Notifications.addNotificationResponseReceivedListener((response) => {
    listener(response.notification.request.content.data ?? {});
  });

  return () => subscription.remove();
}
