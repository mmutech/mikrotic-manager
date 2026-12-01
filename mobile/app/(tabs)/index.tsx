import { useRouter } from 'expo-router';
import {
  ChartColumn,
  Gauge,
  Package,
  Plus,
  Router,
  Ticket,
  type LucideIcon,
} from 'lucide-react-native';
import { useState, type ReactNode } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import { canViewReports, isSalesAgent } from '@/src/auth/permissions';
import { NotificationBell } from '@/src/components/NotificationBell';
import {
  Avatar,
  Badge,
  Button,
  Card,
  ErrorState,
  InfoRow,
  LoadingState,
  PageHeader,
  Screen,
  Section,
  SelectChips,
  StatTile,
} from '@/src/components/ui';
import { formatDate, formatMoney, statusTone } from '@/src/format';
import { useResource } from '@/src/hooks/useResource';
import { theme } from '@/src/theme';
import type { VoucherStatsPeriod } from '@/src/types';

const STATS_PERIODS: Array<{ label: string; value: VoucherStatsPeriod }> = [
  { label: 'Today', value: 'today' },
  { label: 'This Week', value: 'week' },
  { label: 'This Month', value: 'month' },
  { label: 'Last Month', value: 'last_month' },
];

export default function HomeScreen() {
  const router = useRouter();
  const { user } = useAuth();
  const reportsAllowed = canViewReports(user);
  const salesAgent = isSalesAgent(user);
  const [statsPeriod, setStatsPeriod] = useState<VoucherStatsPeriod>('today');
  const overview = useResource(
    () => (reportsAllowed ? api.reports.overview() : Promise.resolve(null)),
    [reportsAllowed],
  );
  const voucherStats = useResource(
    () => (salesAgent ? api.vouchers.stats(statsPeriod) : Promise.resolve(null)),
    [salesAgent, statsPeriod],
  );
  const subscription = useResource(() => api.subscription.mine(), []);

  const subscriptionLocked =
    (reportsAllowed && overview.error?.code === 'subscription_inactive')
    || (salesAgent && voucherStats.error?.code === 'subscription_inactive');
  const subscriptionRouters = subscription.data?.routers ?? [];
  const subscriptionHasExpiredRouter = subscriptionRouters.some((item) => item.status === 'needs_renewal');
  const subscriptionExpiringSoon = subscriptionRouters.some(
    (item) => item.expiring_soon || item.status === 'expiring_soon',
  );
  const data = overview.data;
  const stats = voucherStats.data;
  const periodLabel = STATS_PERIODS.find((period) => period.value === statsPeriod)?.label ?? 'Today';
  const canRenew =
    subscription.data?.requires_subscription
    && subscriptionRouters.some((item) => item.can_request);

  const networkLabel = !data
    ? 'No routers'
    : data.routers.total === 0
      ? 'No routers'
      : data.routers.needs_attention === 0
        ? 'All healthy'
        : data.routers.needs_attention === 1
          ? '1 needs attention'
          : `${data.routers.needs_attention} need attention`;
  const networkTone =
    !data || data.routers.total === 0
      ? 'neutral'
      : data.routers.needs_attention >= data.routers.total
        ? 'danger'
        : data.routers.needs_attention > 0
          ? 'warning'
          : 'success';

  return (
    <Screen
      header={
        <PageHeader
          avatar={
            <View style={{ marginRight: theme.spacing.xxs }}>
              <Avatar name={user?.name} onPress={() => router.push('/(tabs)/account')} />
            </View>
          }
          title={`Hello, ${user?.name?.split(' ')[0] ?? 'there'}`}
          titleSize={18}
          subtitle={salesAgent ? 'Voucher workflow' : 'Network operations at a glance'}
          action={<NotificationBell onPress={() => router.push('/notifications')} />}
        />
      }>
      {subscriptionLocked ? (
        <Card style={{ backgroundColor: theme.colors.warningSoft }}>
          <Badge label="Subscription required" tone="warning" />
          <View style={{ height: 10 }} />
          <Text style={{ fontSize: 13, color: theme.colors.text }}>
            Operational screens are locked until your subscription is renewed.
          </Text>
          <View style={{ height: 12 }} />
          <Button label="Open subscription" compact onPress={() => router.push('/subscription')} />
        </Card>
      ) : null}

      {salesAgent ? (
        <>
          {voucherStats.loading && !stats && !subscriptionLocked ? (
            <LoadingState label="Loading voucher stats…" />
          ) : null}
          {voucherStats.error && !subscriptionLocked ? (
            <ErrorState message={voucherStats.error.message} onRetry={() => void voucherStats.reload()} />
          ) : null}

          {stats ? (
            <>
              <Section title="Voucher performance">
                <SelectChips
                  options={STATS_PERIODS}
                  value={statsPeriod}
                  onChange={(value) => {
                    if (value) {
                      setStatsPeriod(value);
                    }
                  }}
                />

                <Card style={styles.statusCard}>
                  <View style={styles.statusTop}>
                    <View style={styles.statusMain}>
                      <Text style={styles.statusEyebrow}>{periodLabel}</Text>
                      <View style={styles.statusValueRow}>
                        <Text style={styles.statusValue}>{stats.total}</Text>
                      </View>
                      <Text style={styles.statusCaption}>vouchers issued</Text>
                    </View>
                    <Badge label={`${stats.active} active`} tone="success" />
                  </View>

                  <View style={styles.statusDivider} />

                  <View style={styles.statusMetrics}>
                    <MiniMetric label="Active" value={stats.active} tone="success" />
                    <MiniMetric label="Pending" value={stats.pending} tone="warning" />
                    <MiniMetric label="Available" value={stats.available ?? 0} />
                  </View>
                </Card>
              </Section>

              <Section title="Key metrics">
                <View style={styles.metricGrid}>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Revenue"
                      value={formatMoney(
                        stats.revenue?.total_amount ?? 0,
                        stats.revenue?.by_currency?.[0]?.currency ?? 'NGN',
                      )}
                      caption={`${stats.revenue?.voucher_count ?? 0} active`}
                      tone="warning"
                      compact
                    />
                  </View>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Expiring soon"
                      value={stats.expiring_in_7_days}
                      caption="within 7 days"
                      tone="warning"
                      compact
                    />
                  </View>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Exhausted"
                      value={stats.exhausted ?? 0}
                      caption="allowance used"
                      tone="danger"
                      compact
                    />
                  </View>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Pending & available"
                      value={(stats.pending ?? 0) + (stats.available ?? 0)}
                      caption="ready to sell/use"
                      compact
                    />
                  </View>
                </View>
              </Section>
            </>
          ) : null}
        </>
      ) : (
        <>
          {overview.loading && !data ? <LoadingState label="Loading dashboard…" /> : null}
          {overview.error && !subscriptionLocked ? (
            <ErrorState message={overview.error.message} onRetry={() => void overview.reload()} />
          ) : null}

          {data ? (
            <>
              <Section title="Network status">
                <Card style={styles.statusCard}>
                  <View style={styles.statusTop}>
                    <View style={styles.statusMain}>
                      <Text style={styles.statusEyebrow}>Routers online</Text>
                      <View style={styles.statusValueRow}>
                        <Text style={styles.statusValue}>{data.routers.online}</Text>
                        <Text style={styles.statusValueMuted}>/{data.routers.total}</Text>
                      </View>
                      <Text style={styles.statusCaption}>
                        {data.routers.monitoring} monitored · {data.routers.pending_jobs} pending jobs
                      </Text>
                    </View>
                    <Badge label={networkLabel} tone={networkTone} />
                  </View>

                  <View style={styles.statusDivider} />

                  <View style={styles.statusMetrics}>
                    <MiniMetric
                      label="Needs attention"
                      value={data.routers.needs_attention}
                      tone={data.routers.needs_attention > 0 ? 'danger' : undefined}
                    />
                    <MiniMetric label="Monitoring" value={data.routers.monitoring} />
                    <MiniMetric label="Pending jobs" value={data.routers.pending_jobs} />
                  </View>
                </Card>
              </Section>

              <Section title="Key metrics">
                <View style={styles.metricGrid}>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Active vouchers"
                      value={data.vouchers.active}
                      caption={`${data.vouchers.total} total`}
                      tone="success"
                      compact
                    />
                  </View>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Revenue"
                      value={formatMoney(
                        data.revenue.total_amount,
                        data.revenue.by_currency?.[0]?.currency ?? 'NGN',
                      )}
                      caption={`${data.revenue.voucher_count ?? 0} active`}
                      tone="warning"
                      compact
                    />
                  </View>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Active plans"
                      value={data.plans.active}
                      caption={`${data.plans.total} total`}
                      tone="primary"
                      compact
                    />
                  </View>
                  <View style={styles.metricCell}>
                    <StatTile
                      label="Paid transactions"
                      value={data.transactions.paid}
                      caption={`${data.transactions.total} total`}
                      compact
                    />
                  </View>
                </View>
              </Section>
            </>
          ) : null}
        </>
      )}

      <Section title="Quick actions">
        <Card style={styles.quickCard}>
          <View style={styles.quickGrid}>
            <QuickAction
              icon={Plus}
              label="Generate"
              caption={salesAgent ? 'New vouchers' : 'Create vouchers'}
              onPress={() => router.push('/vouchers/generate')}
            />
            <QuickAction
              icon={Ticket}
              label="Vouchers"
              caption="List and print"
              onPress={() => router.push('/(tabs)/vouchers')}
            />
            {salesAgent ? (
              <>
                <QuickAction
                  icon={Package}
                  label="Plans"
                  caption="HotSpot packages"
                  onPress={() => router.push('/(tabs)/plans')}
                />
                <QuickAction
                  icon={Router}
                  label="Routers"
                  caption="Assigned devices"
                  onPress={() => router.push('/(tabs)/routers')}
                />
              </>
            ) : (
              <>
                <QuickAction
                  icon={Gauge}
                  label="Router status"
                  caption="Health and jobs"
                  onPress={() => router.push('/router-status')}
                />
                <QuickAction
                  icon={ChartColumn}
                  label="Reports"
                  caption="Revenue and usage"
                  onPress={() => router.push('/reports')}
                />
              </>
            )}
          </View>
        </Card>
      </Section>

      <Section title="My subscription">
        <Card>
          {subscription.loading && !subscription.data ? <LoadingState /> : null}
          {subscription.error ? (
            <ErrorState message={subscription.error.message} onRetry={() => void subscription.reload()} />
          ) : null}
          {subscription.data ? (
            <>
              <View style={styles.subscriptionHeader}>
                <Badge
                  label={
                    subscriptionHasExpiredRouter
                      ? subscription.data.has_active_subscription
                        ? 'Partially active'
                        : 'Needs renewal'
                      : subscriptionExpiringSoon
                        ? 'Expiring soon'
                        : subscription.data.has_active_subscription
                          ? 'Active'
                          : 'Pending'
                  }
                  tone={
                    statusTone(
                      subscriptionHasExpiredRouter
                        ? 'expired'
                        : subscriptionExpiringSoon
                          ? 'expiring'
                          : subscription.data.has_active_subscription
                            ? 'active'
                            : 'pending',
                    )
                  }
                />
                <Text style={styles.subscriptionType}>
                  {subscription.data.active?.type_label ?? 'No active plan'}
                </Text>
              </View>
              <InfoRow
                label="Expires"
                value={subscription.data.active?.expires_at ? formatDate(subscription.data.active.expires_at) : '—'}
              />
              <View style={styles.subscriptionAction}>
                <Button
                  label={canRenew ? 'Request renewal' : 'Manage subscription'}
                  variant="secondary"
                  compact
                  onPress={() => router.push('/subscription')}
                />
              </View>
            </>
          ) : null}
        </Card>
      </Section>
    </Screen>
  );
}

function MiniMetric({
  label,
  value,
  tone,
}: {
  label: string;
  value: ReactNode;
  tone?: 'success' | 'warning' | 'danger';
}) {
  const color = tone ? theme.colors[tone] : theme.colors.text;

  return (
    <View style={styles.miniMetric}>
      <Text style={[styles.miniValue, { color }]}>{value}</Text>
      <Text style={styles.miniLabel}>{label}</Text>
    </View>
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
        <Icon size={18} color={theme.colors.primary} />
      </View>
      <Text style={styles.quickLabel}>{label}</Text>
      <Text style={styles.quickCaption} numberOfLines={1}>
        {caption}
      </Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  statusCard: {
    padding: theme.spacing.lg,
  },
  statusTop: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    justifyContent: 'space-between',
    gap: theme.spacing.md,
  },
  statusMain: {
    flex: 1,
    minWidth: 0,
  },
  statusEyebrow: {
    fontSize: 11,
    fontWeight: '700',
    letterSpacing: 0.5,
    textTransform: 'uppercase',
    color: theme.colors.muted,
  },
  statusValueRow: {
    flexDirection: 'row',
    alignItems: 'flex-end',
    marginTop: 4,
  },
  statusValue: {
    fontSize: 34,
    fontWeight: '800',
    lineHeight: 38,
    color: theme.colors.text,
  },
  statusValueMuted: {
    fontSize: 18,
    fontWeight: '700',
    lineHeight: 22,
    marginLeft: 2,
    marginBottom: 4,
    color: theme.colors.muted,
  },
  statusCaption: {
    marginTop: 2,
    fontSize: 12,
    color: theme.colors.muted,
  },
  statusDivider: {
    height: 1,
    backgroundColor: theme.colors.border,
    marginVertical: theme.spacing.md,
  },
  statusMetrics: {
    flexDirection: 'row',
    gap: theme.spacing.sm,
  },
  miniMetric: {
    flex: 1,
    minWidth: 0,
  },
  miniValue: {
    fontSize: 18,
    fontWeight: '800',
  },
  miniLabel: {
    marginTop: 2,
    fontSize: 11,
    color: theme.colors.muted,
  },
  metricGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: theme.spacing.sm,
    alignItems: 'stretch',
  },
  metricCell: {
    width: '48%',
    minWidth: 0,
    flexGrow: 1,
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
    borderRadius: theme.radius.md,
    borderWidth: 1,
    borderColor: theme.colors.border,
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
    fontSize: 11,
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
});
