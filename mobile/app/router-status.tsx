import { useRouter } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';
import { useEffect, type ReactNode } from 'react';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import { canViewReports } from '@/src/auth/permissions';
import {
  Badge,
  Card,
  ErrorState,
  ListRow,
  LoadingState,
  PageHeader,
  Screen,
  Section,
  StatTile,
} from '@/src/components/ui';
import { PaginatedList } from '@/src/components/PaginatedList';
import { useLocalPagination } from '@/src/hooks/useLocalPagination';
import { useResource } from '@/src/hooks/useResource';
import { formatDate, statusTone } from '@/src/format';
import { theme } from '@/src/theme';

type StatusRow = {
  key: string;
  section: string;
  title: string;
  subtitle: string;
  trailing: ReactNode;
  onPress?: () => void;
};

export default function RouterStatusScreen() {
  const router = useRouter();
  const { user } = useAuth();
  const allowed = canViewReports(user);
  const resource = useResource(() => (allowed ? api.reports.routerStatus() : Promise.resolve(null)), [allowed]);
  const report = resource.data;

  useEffect(() => {
    if (!allowed) router.replace('/(tabs)/routers');
  }, [allowed, router]);

  const rows: StatusRow[] = report
    ? [
      ...(report.routers ?? []).map((item) => ({
        key: `router-${String(item.id)}`,
        section: 'Routers',
        title: item.name,
        subtitle: `${item.identity ?? item.host ?? 'No identity'} · ${formatDate(item.last_seen_at ?? item.last_checked_at)}`,
        trailing: <Badge label={item.status ?? 'unknown'} tone={statusTone(item.status)} />,
        onPress: () => router.push(`/routers/${item.public_id ?? item.id}`),
      })),
      ...(report.recent_checks ?? []).map((check) => ({
        key: `check-${String(check.id)}`,
        section: 'Recent checks',
        title: check.status_label ?? check.status ?? 'Check',
        subtitle: `${formatDate(check.checked_at)} · ${check.identity ?? 'no identity'}`,
        trailing: <Badge label={check.status ?? 'unknown'} tone={statusTone(check.status)} />,
      })),
    ]
    : [];
  const page = useLocalPagination(rows, 10);

  if (!allowed) return null;

  return (
    <Screen
      scroll={false}
      contentStyle={{ flex: 1, paddingBottom: 0 }}
      header={<PageHeader title="Router status" subtitle="Visibility-scoped monitoring summary" back />}>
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
            {resource.loading && !report ? <LoadingState label="Loading router status…" /> : null}
            {resource.error ? <ErrorState message={resource.error.message} onRetry={() => void resource.reload()} /> : null}
            {report ? (
              <Section title="Summary">
                <Card>
                  <View style={styles.statGrid}>
                    <StatTile label="Total" value={report.total} compact />
                    <StatTile label="Online" value={report.online} tone="success" compact />
                    <StatTile label="Attention" value={report.needs_attention} tone="danger" compact />
                    <StatTile label="Pending jobs" value={report.pending_jobs} tone="warning" compact />
                  </View>
                </Card>
              </Section>
            ) : null}
          </>
        }
        ListEmptyComponent={<View />}
      />
    </Screen>
  );
}

const styles = StyleSheet.create({
  statGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  sectionHeading: { marginTop: theme.spacing.sm, marginBottom: 8, fontSize: 12, fontWeight: '700', color: theme.colors.muted, textTransform: 'uppercase', letterSpacing: 0.6 },
  rowCard: { paddingVertical: 0, marginBottom: theme.spacing.sm },
  row: { borderBottomWidth: 0 },
});
