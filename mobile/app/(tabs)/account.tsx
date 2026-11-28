import { useRouter } from 'expo-router';
import { Alert, View } from 'react-native';
import { useEffect, useState } from 'react';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import { canApproveSubscriptions, roleLabel } from '@/src/auth/permissions';
import {
  Badge,
  Button,
  Card,
  ConfirmModal,
  ErrorState,
  InfoRow,
  ListRow,
  LoadingState,
  PageHeader,
  Screen,
  Section,
  SwitchRow,
} from '@/src/components/ui';
import { useAction } from '@/src/hooks/useAction';
import { useResource } from '@/src/hooks/useResource';
import { formatDate, statusTone } from '@/src/format';
import {
  isPushEnabled,
  isPushSupported,
  setPushNotificationsEnabled,
} from '@/src/notifications/pushNotifications';
import {
  appUpdatesEnabled,
  checkForAppUpdate,
  reloadForAppUpdate,
} from '@/src/updates/appUpdates';

export default function AccountScreen() {
  const router = useRouter();
  const { user, logout, deactivateAccount, refresh } = useAuth();
  const isAdmin = canApproveSubscriptions(user);
  const [confirmation, setConfirmation] = useState<'logout' | 'deactivate' | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [notificationsEnabled, setNotificationsEnabled] = useState(false);
  const [savingNotifications, setSavingNotifications] = useState(false);

  useEffect(() => {
    let active = true;

    void isPushEnabled().then((enabled) => {
      if (active) setNotificationsEnabled(enabled && user?.notifications_enabled !== false);
    });

    return () => {
      active = false;
    };
  }, [user?.id, user?.notifications_enabled]);

  const subscription = useResource(() => api.subscription.mine(), []);
  const admins = useResource(
    async () => (isAdmin ? api.subscription.index({ per_page: 10 }) : null),
    [isAdmin],
  );

  const signOut = useAction(logout);
  const deactivateAccountAction = useAction(deactivateAccount);
  const updateCheck = useAction(checkForAppUpdate);

  async function runUpdateCheck(): Promise<void> {
    const result = await updateCheck.run();

    if (result === null) {
      setNotice('The update check could not be completed.');
      return;
    }

    if (result === 'downloaded') {
      Alert.alert('Update ready', 'Restart the app to apply the latest version.', [
        { text: 'Later' },
        { text: 'Restart', onPress: () => void reloadForAppUpdate() },
      ]);
      return;
    }

    if (result === 'current') {
      setNotice('You are on the latest version.');
      return;
    }

    setNotice('Updates are not enabled in this build. Rebuild once with EAS Updates configured.');
  }

  async function handleNotificationToggle(value: boolean): Promise<void> {
    if (savingNotifications) return;

    setSavingNotifications(true);

    try {
      const enabled = await setPushNotificationsEnabled(value);
      setNotificationsEnabled(enabled);
      await refresh().catch(() => undefined);

      if (enabled === value) {
        setNotice(value ? 'Push notifications enabled.' : 'Push notifications turned off.');
      } else {
        setNotice('Allow notifications in your device settings, then try again.');
      }
    } finally {
      setSavingNotifications(false);
    }
  }

  async function runConfirmed(): Promise<void> {
    if (!confirmation) return;

    const kind = confirmation;

    if (kind === 'logout') {
      const result = await signOut.run();
      setConfirmation(null);

      if (result !== null) {
        router.replace('/login');
      } else {
        setNotice('Sign out failed. Please try again.');
      }
      return;
    }

    const result = await deactivateAccountAction.run();
    setConfirmation(null);

    if (result !== null) {
      router.replace('/login');
    } else {
      setNotice('The account could not be deactivated. Please try again.');
    }
  }

  return (
    <Screen header={<PageHeader back title={roleLabel(user)} subtitle={user?.email ?? 'Signed in'} />}>
      {notice ? (
        <Card>
          <InfoRow label="Result" value={notice} />
        </Card>
      ) : null}

      <Section title="Profile">
        <Card>
          <InfoRow label="Name" value={user?.name ?? '—'} />
          <InfoRow label="Email" value={user?.email ?? '—'} />
          <InfoRow label="Phone" value={user?.phone ?? '—'} />
          <InfoRow label="Status" value={<Badge label={user?.status ?? 'active'} tone={statusTone(user?.status)} />} />
          <InfoRow label="Roles" value={user?.roles.join(', ') || '—'} />
        </Card>
      </Section>

      <Section title="Printing">
        <Card>
          <ListRow
            title="Bluetooth printer"
            subtitle="Select a printer and paper width for voucher printing"
            onPress={() => router.push('/printer-settings')}
          />
        </Card>
      </Section>

      <Section title="Notifications">
        <Card>
          {isPushSupported() ? (
            <SwitchRow
              label="Push notifications"
              description="Subscription, voucher, and router alerts"
              value={notificationsEnabled}
              onValueChange={(value) => void handleNotificationToggle(value)}
            />
          ) : (
            <InfoRow label="Push notifications" value="Not available on this platform" />
          )}
          <ListRow
            title="Notification history"
            subtitle="Review alerts and unread items"
            onPress={() => router.push('/notifications')}
          />
        </Card>
      </Section>

      <Section title="App updates">
        <Card>
          <ListRow
            title="Check for updates"
            subtitle={
              appUpdatesEnabled()
                ? 'New versions also download automatically on launch'
                : 'Rebuild once with EAS Updates configured'
            }
            onPress={() => void runUpdateCheck()}
          />
          {updateCheck.error ? <ErrorState message={updateCheck.error.message} /> : null}
        </Card>
      </Section>

      <Section title="Subscription">
        <Card>
          {subscription.loading && !subscription.data ? <LoadingState /> : null}
          {subscription.error ? <ErrorState message={subscription.error.message} onRetry={() => void subscription.reload()} /> : null}
          {subscription.data ? (
            <>
              <ListRow
                title="Manage subscription"
                subtitle="Request renewal and view history"
                onPress={() => router.push('/subscription')}
              />
              <View style={{ height: 12 }} />
              <Badge
                label={subscription.data.has_active_subscription ? 'Active' : subscription.data.pending ? 'Pending' : 'Needs renewal'}
                tone={statusTone(subscription.data.has_active_subscription ? 'active' : subscription.data.pending ? 'pending' : 'expired')}
              />
              <View style={{ height: 12 }} />
              <InfoRow label="Requires subscription" value={subscription.data.requires_subscription ? 'Yes' : 'No'} />
              <InfoRow label="Type" value={subscription.data.active?.type_label ?? '—'} />
              <InfoRow label="Active until" value={formatDate(subscription.data.active?.expires_at)} />
            </>
          ) : null}
        </Card>
      </Section>

      {isAdmin ? (
        <Section title="Subscribers">
          <Card>
            <ListRow
              title="Subscription requests"
              subtitle="Review pending, approved, and rejected requests"
              onPress={() => router.push('/subscription-requests')}
            />
            {admins.loading && !admins.data ? <LoadingState label="Loading subscribers…" /> : null}
            {admins.error ? <ErrorState message={admins.error.message} onRetry={() => void admins.reload()} /> : null}
            {admins.data?.items.length ? (
              admins.data.items.map((admin) => (
                <ListRow
                  key={String(admin.id)}
                  title={admin.name}
                  subtitle={`${admin.email} · ${admin.has_active_subscription ? 'active subscription' : 'needs subscription'}`}
                  trailing={<Badge label={admin.status ?? 'active'} tone={statusTone(admin.status)} />}
                  onPress={() => router.push(`/subscriptions/${admin.id}`)}
                />
              ))
            ) : admins.data ? (
              <ListRow title="No subscribers found." subtitle="" />
            ) : null}
          </Card>
        </Section>
      ) : null}

      <Section title="Session">
        <Card>
          <Button
            label="Sign out"
            variant="secondary"
            loading={signOut.pending}
            disabled={confirmation !== null}
            onPress={() => setConfirmation('logout')}
          />
          {signOut.error ? <ErrorState message={signOut.error.message} /> : null}
          <View style={{ height: 12 }} />
          <Button
            label="Delete Account"
            variant="danger"
            loading={deactivateAccountAction.pending}
            disabled={confirmation !== null}
            onPress={() => setConfirmation('deactivate')}
          />
          {deactivateAccountAction.error ? <ErrorState message={deactivateAccountAction.error.message} /> : null}
          <InfoRow label="Effect" value="Deactivates your account, destroys all tokens, and signs you out of every device." />
        </Card>
      </Section>

      <ConfirmModal
        visible={confirmation !== null}
        title={confirmation === 'deactivate' ? 'Delete account?' : 'Sign out?'}
        message={
          confirmation === 'deactivate'
            ? 'Your account will be deactivated, all of your API tokens will be destroyed, and you will be signed out. An administrator can reactivate it.'
            : 'This destroys your API token and returns you to the sign-in screen.'
        }
        confirmLabel={confirmation === 'deactivate' ? 'Delete account' : 'Sign out'}
        destructive={confirmation === 'deactivate'}
        loading={confirmation === 'deactivate' ? deactivateAccountAction.pending : signOut.pending}
        onCancel={() => setConfirmation(null)}
        onConfirm={() => void runConfirmed()}
      />
    </Screen>
  );
}
