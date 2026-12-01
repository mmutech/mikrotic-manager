import { useRouter } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';
import { useEffect, useState, type ReactNode } from 'react';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import { canViewReports } from '@/src/auth/permissions';
import {
  Badge,
  Card,
  EmptyState,
  ErrorState,
  InfoRow,
  ListRow,
  LoadingState,
  PageHeader,
  Screen,
  Section,
  SelectChips,
  StatTile,
} from '@/src/components/ui';
import { PaginatedList } from '@/src/components/PaginatedList';
import { useLocalPagination } from '@/src/hooks/useLocalPagination';
import { useResource } from '@/src/hooks/useResource';
import { formatBytes, formatDate, formatDuration, formatMoney, statusTone } from '@/src/format';
import { theme } from '@/src/theme';
import type { RevenueReport, RouterSummary, SubscriptionReport, VoucherStats } from '@/src/types';

type ReportTab = 'vouchers' | 'revenue' | 'routers' | 'subscriptions';

type ReportData = {
  vouchers: VoucherStats;
  revenue: RevenueReport;
  routers: RouterSummary;
  subscriptions: SubscriptionReport;
};

type ReportRow = {
  key: string;
  section: string;
  title: string;
  subtitle: string;
  trailing?: ReactNode;
  onPress?: () => void;
};

const TABS: Array<{ label: string; value: ReportTab }> = [
  { label: 'Vouchers', value: 'vouchers' },
  { label: 'Revenue', value: 'revenue' },
  { label: 'Routers', value: 'routers' },
  { label: 'Subscriptions', value: 'subscriptions' },
];

export default function ReportsScreen() {
  const router = useRouter();
  const { user } = useAuth();
  const allowed = canViewReports(user);
  const [tab, setTab] = useState<ReportTab>('vouchers');
  const [routerFilter, setRouterFilter] = useState('');

  const routers = useResource(
    () => (allowed ? api.routers.list({ per_page: 10 }) : Promise.resolve(null)),
    [allowed],
  );
  const routerOptions = [
    { label: 'All assigned routers', value: '' },
    ...(routers.data?.items.map((item) => ({
      label: item.name,
      value: String(item.public_id ?? item.id),
    })) ?? []),
  ];

  useEffect(() => {
    if (!allowed) router.replace('/(tabs)');
  }, [allowed, router]);

  const resource = useResource(async () => {
    const router = routerFilter || undefined;

    if (tab === 'vouchers') return { tab, data: await api.reports.vouchers(router) } as const;
    if (tab === 'revenue') return { tab, data: await api.reports.revenue(router) } as const;
    if (tab === 'routers') return { tab, data: await api.reports.routers() } as const;
    return { tab, data: await api.reports.subscriptions() } as const;
  }, [tab, routerFilter]);

  const result = resource.data?.tab === tab ? resource.data : null;
  const rows = reportRows(tab, result?.data);
  const page = useLocalPagination(rows, 10);

  if (!allowed) return null;

  return (
    <Screen
      scroll={false}
      contentStyle={{ flex: 1, paddingBottom: 0 }}
      header={<PageHeader title="Reports" subtitle="Permission-scoped operational reporting" back />}>
      <PaginatedList
        items={page.items}
        keyExtractor={(row) => row.key}
        renderItem={({ item, index }) => (
          <View>
            {index === 0 || rows[index - 1]?.section !== item.section ? (
              <Text style={styles.sectionHeading}>{item.section}</Text>
            ) : null}
            <Card style={styles.rowCard}>
              <ListRow
                title={item.title}
                subtitle={item.subtitle}
                trailing={item.trailing}
                onPress={item.onPress}
                style={styles.row}
              />
            </Card>
          </View>
        )}
        loading={false}
        loadingMore={false}
        error={null}
        hasMore={page.hasMore}
        onLoadMore={page.loadMore}
        onReload={() => void resource.reload()}
        ListHeaderComponent={
          <>
            <SelectChips options={TABS} value={tab} onChange={(value) => value && setTab(value)} />

            {tab === 'vouchers' || tab === 'revenue' ? (
              <SelectChips
                options={routerOptions}
                value={routerFilter}
                onChange={(value) => setRouterFilter(value ?? '')}
              />
            ) : null}

            {resource.loading && !result ? <LoadingState label="Loading report…" /> : null}
            {resource.error ? <ErrorState message={resource.error.message} onRetry={() => void resource.reload()} /> : null}

            {result ? <ReportSummary tab={tab} data={result.data} /> : null}
          </>
        }
        ListEmptyComponent={
          <EmptyState title="No report rows" message="Try another tab or router filter." />
        }
      />
    </Screen>
  );
}

function reportRows(tab: ReportTab, data: ReportData[ReportTab] | undefined): ReportRow[] {
  if (!data) return [];

  if (tab === 'vouchers') {
    const report = data as VoucherStats;

    return [
      ...report.by_plan.map((row) => ({
        key: `plan-${String(row.plan_id)}`,
        section: 'By plan',
        title: row.plan_name ?? 'Plan',
        subtitle: `${row.total} voucher(s)`,
      })),
      ...report.recent.map((voucher) => ({
        key: `voucher-${String(voucher.id)}`,
        section: 'Recent vouchers',
        title: voucher.username,
        subtitle: `${voucher.router_name ?? 'Router'} · ${voucher.lifecycle_label ?? voucher.lifecycle_status ?? 'unknown'}`,
        trailing: <Badge label={voucher.lifecycle_label ?? voucher.lifecycle_status ?? '—'} tone={statusTone(voucher.lifecycle_status)} />,
        onPress: () => undefined,
      })),
    ];
  }

  if (tab === 'revenue') {
    const report = data as RevenueReport;

    return [
      ...report.by_currency.map((row) => ({
        key: `currency-${row.currency}`,
        section: 'By currency',
        title: row.currency,
        subtitle: `${row.vouchers} voucher(s)`,
        trailing: <Badge label={formatMoney(row.amount, row.currency)} tone="success" />,
      })),
      ...report.monthly.map((row) => ({
        key: `month-${row.period}`,
        section: 'Monthly',
        title: row.period,
        subtitle: `${row.vouchers} voucher(s)`,
        trailing: <Badge label={formatMoney(row.amount, row.currencies[0] ?? 'NGN')} />,
      })),
    ];
  }

  if (tab === 'routers') {
    const report = data as RouterSummary;

    return Object.entries(report.by_status ?? {}).map(([status, total]) => ({
      key: `status-${status}`,
      section: 'By status',
      title: status,
      subtitle: `${total} router(s)`,
      trailing: <Badge label={status} tone={statusTone(status)} />,
    }));
  }

  const report = data as SubscriptionReport;

  return report.recent.map((item) => ({
    key: `subscription-${String(item.id)}`,
    section: 'Recent',
    title: item.type_label,
    subtitle: `${formatMoney(item.price, item.currency)} · ${formatDate(item.starts_at)} → ${formatDate(item.expires_at)}`,
    trailing: <Badge label={item.status} tone={statusTone(item.status)} />,
  }));
}

function ReportSummary({ tab, data }: { tab: ReportTab; data: ReportData[ReportTab] }) {
  if (tab === 'vouchers') {
    const report = data as VoucherStats;

    return (
      <>
        <Section title="Voucher summary">
          <Card>
            <View style={styles.statGrid}>
              <StatTile label="Total" value={report.total} compact />
              <StatTile label="Active" value={report.active} tone="success" compact />
              <StatTile label="Provisioned" value={report.provisioned} compact />
              <StatTile label="Failed" value={report.provisioning_failed} tone="danger" compact />
              <StatTile label="Expiring 7d" value={report.expiring_in_7_days} tone="warning" compact />
            </View>
          </Card>
        </Section>
        <Section title="Usage">
          <Card>
            <InfoRow label="Data used" value={formatBytes(report.data_used_bytes)} />
            <InfoRow label="Connected time" value={formatDuration(report.connected_seconds)} />
          </Card>
        </Section>
      </>
    );
  }

  if (tab === 'revenue') {
    const report = data as RevenueReport;

    return (
      <Section title="Revenue">
        <Card>
          <InfoRow label="Active voucher revenue" value={formatMoney(report.total_amount, report.by_currency[0]?.currency ?? 'NGN')} />
          <InfoRow label="Vouchers" value={String(report.voucher_count)} />
        </Card>
      </Section>
    );
  }

  if (tab === 'routers') {
    const report = data as RouterSummary;

    return (
      <Section title="Router summary">
        <Card>
          <View style={styles.statGrid}>
            <StatTile label="Total" value={report.total} compact />
            <StatTile label="Online" value={report.online} tone="success" compact />
            <StatTile label="Attention" value={report.needs_attention} tone="danger" compact />
            <StatTile label="Pending jobs" value={report.pending_jobs} tone="warning" compact />
          </View>
        </Card>
      </Section>
    );
  }

  const report = data as SubscriptionReport;

  return (
    <Section title="Subscription summary">
      <Card>
        <View style={styles.statGrid}>
          <StatTile label="Total" value={report.total} compact />
          <StatTile label="Monthly" value={report.by_type.monthly ?? 0} compact />
          <StatTile label="Yearly" value={report.by_type.yearly ?? 0} compact />
          <StatTile label="Active" value={report.active} tone="success" compact />
          <StatTile label="Expiring 7d" value={report.expiring_in_7_days} tone="warning" compact />
          <StatTile label="No subscription" value={report.subscribers_without_active_subscription} tone="danger" compact />
        </View>
      </Card>
    </Section>
  );
}

const styles = StyleSheet.create({
  statGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  sectionHeading: { marginTop: theme.spacing.sm, marginBottom: 8, fontSize: 12, fontWeight: '700', color: theme.colors.muted, textTransform: 'uppercase', letterSpacing: 0.6 },
  rowCard: { paddingVertical: 0, marginBottom: theme.spacing.sm },
  row: { borderBottomWidth: 0 },
});
