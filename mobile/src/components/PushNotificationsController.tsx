import { useRouter } from 'expo-router';
import { useEffect } from 'react';

import { useAuth } from '@/src/auth/AuthContext';
import {
  addNotificationResponseListener,
  configurePushNotifications,
  hasPushPermission,
  isPushPreferenceEnabled,
  registerForPushNotifications,
} from '@/src/notifications/pushNotifications';

const SCREENS: Record<string, string> = {
  vouchers: '/vouchers',
  reports: '/reports',
  subscription: '/subscription',
  'subscription-requests': '/subscription-requests',
  'router-status': '/router-status',
};

/** Registers the device token for the signed-in user and handles notification taps. */
export function PushNotificationsController() {
  const router = useRouter();
  const { user } = useAuth();
  const userId = user?.id;

  useEffect(() => {
    configurePushNotifications();
  }, []);

  useEffect(() => {
    if (!userId) return;

    void (async () => {
      const enabled = await isPushPreferenceEnabled();

      // Only register silently on launch. The permission prompt is triggered by
      // the Account switch so it appears in response to a direct user action.
      if (enabled && await hasPushPermission()) {
        await registerForPushNotifications({ prompt: false });
      }
    })();
  }, [userId]);

  useEffect(() => addNotificationResponseListener((data) => {
    const kind = typeof data.screen === 'string' ? data.screen : null;

    if (kind === 'vouchers' && typeof data.voucher_id === 'string') {
      router.push(`/vouchers/${data.voucher_id}` as Parameters<typeof router.push>[0]);
      return;
    }

    if (kind === 'router-status' && typeof data.router_id === 'string') {
      router.push(`/routers/${data.router_id}` as Parameters<typeof router.push>[0]);
      return;
    }

    const screen = kind ? SCREENS[kind] : null;

    if (screen) {
      router.push(screen as Parameters<typeof router.push>[0]);
    }
  }), [router]);

  return null;
}
