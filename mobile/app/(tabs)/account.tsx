import { useRouter } from 'expo-router';
import { Bell, LockKeyhole, Printer, ShieldCheck, Ticket, type LucideIcon } from 'lucide-react-native';
import { Alert, Pressable, StyleSheet, Text, View } from 'react-native';
import { useEffect, useState } from 'react';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import { canApproveSubscriptions, roleLabel } from '@/src/auth/permissions';
import {
  Avatar,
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
  openPushSettings,
  setPushNotificationsEnabled,
} from '@/src/notifications/pushNotifications';
import {
  appUpdatesEnabled,
  checkForAppUpdate,
  reloadForAppUpdate,
} from '@/src/updates/appUpdates';
import { theme } from '@/src/theme';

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
  const subscriptionRouters = subscription.data?.routers ?? [];
  const subscriptionHasExpiredRouter = subscriptionRouters.some((item) => item.status === 'needs_renewal');
  const subscriptionExpiringSoon = subscriptionRouters.some(
    (item) => item.expiring_soon || item.status === 'expiring_soon',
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

        if (value) {
          Alert.alert(
            'Notifications blocked',
            'Allow NetVouch notifications in your device settings, then turn the switch on again.',
            [
              { text: 'Not now' },
              { text: 'Open settings', onPress: () => void openPushSettings() },
            ],
          );
        }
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

  const subscriptionStatus = subscriptionHasExpiredRouter
    ? subscription.data?.has_active_subscription
      ? 'Partially active'
      : 'Needs renewal'
    : subscriptionExpiringSoon
      ? 'Expiring soon'
      : subscription.data?.has_active_subscription
        ? 'Active'
        : 'Pending';
  const subscriptionTone = statusTone(
    subscriptionHasExpiredRouter
      ? 'expired'
      : subscriptionExpiringSoon
        ? 'expiring'
        : subscription.data?.has_active_subscription
          ? 'active'
          : 'pending',
  );

  return (
    <Screen
      header={<PageHeader back title="My account" subtitle={roleLabel(user) ?? 'Signed in'} />}>
      {notice ? (
        <Card style={styles.noticeCard}>
          <Text style={styles.noticeText}>{notice}</Text>
        </Card>
      ) : null}

      <Card style={styles.profileCard}>
        <View style={styles.profileHeader}>
          <Avatar name={user?.name} size={58} />
          <View style={styles.profileIdentity}>
            <Text style={styles.profileName}>{user?.name ?? 'Account'}</Text>
            <Text style={styles.profileEmail}>{user?.email ?? 'Signed in'}</Text>
            <View style={styles.badgeRow}>
              <Badge label={roleLabel(user)} tone="neutral" />
              <Badge label={user?.status ?? 'active'} tone={statusTone(user?.status)} />
            </View>
          </View>
        </View>
        <View style={styles.profileDivider} />
        <View style={styles.profileMeta}>
          <InfoRow label="Phone" value={user?.phone || '—'} />
          <InfoRow label="Member since" value={formatDate(user?.created_at)} />
        </View>
      </Card>

      <Section title="Quick actions">
        <Card style={styles.quickCard}>
          <View style={styles.quickGrid}>
            <QuickAction
              icon={LockKeyhole}
              label="Change password"
              caption="Update credentials"
              onPress={() => router.push('/change-password')}
            />
            <QuickAction
              icon={Printer}
              label="Printer"
              caption="Bluetooth and paper size"
              onPress={() => router.push('/printer-settings')}
            />
            <QuickAction
              icon={Bell}
              label="Notifications"
              caption="Alerts and history"
              onPress={() => router.push('/notifications')}
            />
            <QuickAction
              icon={Ticket}
              label="Subscription"
              caption="Renewal and history"
              onPress={() => router.push('/subscription')}
            />
            {isAdmin ? (
              <QuickAction
                icon={ShieldCheck}
                label="Requests"
                caption="Subscription approvals"
                onPress={() => router.push('/subscription-requests')}
              />
            ) : null}
          </View>
        </Card>
      </Section>

      <Section title="Preferences">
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
          <View style={styles.rowDivider} />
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
          {subscription.error ? (
            <ErrorState message={subscription.error.message} onRetry={() => void subscription.reload()} />
          ) : null}
          {subscription.data ? (
            <>
              <View style={styles.subscriptionHeader}>
                <Badge label={subscriptionStatus ?? 'Pending'} tone={subscriptionTone} />
                <Text style={styles.subscriptionType}>{subscription.data.active?.type_label ?? 'No active plan'}</Text>
              </View>
              <View style={styles.rowDivider} />
              <InfoRow label="Active until" value={formatDate(subscription.data.active?.expires_at)} />
              <InfoRow
                label="Routers ready to renew"
                value={String(subscriptionRouters.filter((item) => item.can_request).length)}
              />
              <View style={styles.subscriptionAction}>
                <Button
                  label="Manage subscription"
                  variant="secondary"
                  compact
                  onPress={() => router.push('/subscription')}
                />
              </View>
            </>
          ) : null}
        </Card>
      </Section>

      <Section title="Session">
        <Card style={styles.sessionCard}>
          <Button
            label="Sign out"
            variant="secondary"
            loading={signOut.pending}
            disabled={confirmation !== null}
            onPress={() => setConfirmation('logout')}
          />
          {signOut.error ? <ErrorState message={signOut.error.message} /> : null}
         
        </Card>
         
          <Button
            label="Delete account"
            variant="danger"
            loading={deactivateAccountAction.pending}
            disabled={confirmation !== null}
            onPress={() => setConfirmation('deactivate')}
          />
          {deactivateAccountAction.error ? (
            <ErrorState message={deactivateAccountAction.error.message} />
          ) : null}
          <Text style={styles.sessionHint}>
            Deleting your account will deactivate it, and sign you out.
          </Text>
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

function QuickAction({
  icon: Icon,
  label,
  caption,
  onPress,
}: {
  icon: LucideIcon;
  label: string;
  caption: string;
  onPress: () => void;
}) {
  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityLabel={label}
      style={({ pressed }) => [styles.quickAction, pressed ? styles.quickActionPressed : null]}>
      <View style={styles.quickIcon}>
        <Icon size={19} color={theme.colors.primary} />
      </View>
      <Text style={styles.quickLabel}>{label}</Text>
      <Text style={styles.quickCaption} numberOfLines={2}>
        {caption}
      </Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  noticeCard: {
    backgroundColor: theme.colors.primarySoft,
    borderColor: theme.colors.primary,
  },
  noticeText: {
    color: theme.colors.primaryDark,
    fontSize: 13,
    fontWeight: '600',
  },
  profileCard: {
    padding: theme.spacing.lg,
  },
  profileHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.spacing.md,
  },
  profileIdentity: {
    flex: 1,
    minWidth: 0,
  },
  profileName: {
    color: theme.colors.text,
    fontSize: 18,
    fontWeight: '700',
  },
  profileEmail: {
    marginTop: 2,
    color: theme.colors.muted,
    fontSize: 13,
  },
  badgeRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: theme.spacing.xxs,
    marginTop: theme.spacing.xs,
  },
  profileDivider: {
    height: 1,
    backgroundColor: theme.colors.border,
    marginVertical: theme.spacing.md,
  },
  profileMeta: {
    gap: theme.spacing.xs,
  },
  quickCard: {
    padding: theme.spacing.sm,
  },
  quickGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: theme.spacing.sm,
  },
  quickAction: {
    flex: 1,
    minWidth: 128,
    minHeight: 104,
    borderRadius: theme.radius.md,
    backgroundColor: theme.colors.surfaceMuted,
    padding: theme.spacing.md,
  },
  quickActionPressed: {
    opacity: 0.7,
  },
  quickIcon: {
    width: 34,
    height: 34,
    borderRadius: theme.radius.sm,
    backgroundColor: theme.colors.primarySoft,
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: theme.spacing.sm,
  },
  quickLabel: {
    color: theme.colors.text,
    fontSize: 14,
    fontWeight: '700',
  },
  quickCaption: {
    marginTop: 2,
    color: theme.colors.muted,
    fontSize: 12,
  },
  rowDivider: {
    height: 1,
    backgroundColor: theme.colors.border,
    marginVertical: theme.spacing.sm,
  },
  subscriptionHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: theme.spacing.sm,
  },
  subscriptionType: {
    flex: 1,
    textAlign: 'right',
    color: theme.colors.text,
    fontSize: 13,
    fontWeight: '600',
  },
  subscriptionAction: {
    marginTop: theme.spacing.md,
  },
  sessionCard: {
    padding: theme.spacing.lg,
  },
  sessionDivider: {
    height: 1,
    backgroundColor: theme.colors.border,
    marginVertical: theme.spacing.md,
  },
  sessionHint: {
    marginTop: theme.spacing.md,
    color: theme.colors.muted,
    fontSize: 12,
    lineHeight: 18,
  },
});
