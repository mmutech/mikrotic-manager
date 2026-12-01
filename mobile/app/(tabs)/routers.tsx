import { useRouter } from 'expo-router';
import { Activity, ChevronRight, MapPin, Wifi, WifiOff } from 'lucide-react-native';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { api } from '@/src/api/endpoints';
import { canViewReports } from '@/src/auth/permissions';
import { useAuth } from '@/src/auth/AuthContext';
import { Badge, Button, Card, EmptyState, PageHeader, Screen, Section, SelectChips, StatTile } from '@/src/components/ui';
import { PaginatedList } from '@/src/components/PaginatedList';
import { usePaginatedResource } from '@/src/hooks/usePaginatedResource';
import { formatDate, statusTone } from '@/src/format';
import { theme } from '@/src/theme';
import type { RouterRecord, RouterSummary } from '@/src/types';

const STATUS_OPTIONS = [
  { label: 'All', value: '' },
  { label: 'Online', value: 'online' },
  { label: 'Offline', value: 'offline' },
  { label: 'Error', value: 'error' },
];

export default function RoutersScreen() {
  const router = useRouter();
  const { user } = useAuth();
  const [status, setStatus] = useState('');

  const list = usePaginatedResource(
    (params) => api.routers.list({ status: status || undefined, ...params }),
    [status],
    { perPage: 10, getKey: (item) => item.public_id ?? item.id },
  );

  const summary = list.meta.summary as RouterSummary | undefined;
  const locked = list.error?.code === 'subscription_inactive';

  return (
    <Screen
      scroll={false}
      contentStyle={{ flex: 1, paddingBottom: 0 }}
      header={
        <PageHeader
          back
          title="Routers"
          subtitle="Assigned RouterOS devices and their health"
          action={
            canViewReports(user) ? (
              <Button label="Status" icon={Activity} iconOnly variant="secondary" compact onPress={() => router.push('/router-status')} />
            ) : null
          }
        />
      }>
      <PaginatedList
        items={list.items}
        keyExtractor={(item) => String(item.public_id ?? item.id)}
        renderItem={({ item }) => <RouterCard item={item} onPress={() => router.push(`/routers/${item.public_id ?? item.id}`)} />}
        loading={list.loading}
        loadingMore={list.loadingMore}
        error={list.error}
        loadMoreError={list.loadMoreError}
        hasMore={list.hasMore}
        onLoadMore={list.loadMore}
        onReload={list.reload}
        loadingLabel="Loading routers…"
        ListEmptyComponent={
          locked ? (
            <EmptyState title="Subscription required" message="An active subscription is needed to view routers." />
          ) : (
            <EmptyState title="No routers found" message="Try a different status filter." />
          )
        }
        ListHeaderComponent={
          <>
            {locked ? <SubscriptionNotice /> : null}
            {summary ? (
              <Section title="Overview">
                <Card style={styles.summaryCard}>
                  <View style={styles.statsRow}>
                    <View style={styles.statCell}><StatTile label="Visible" value={summary.total} compact /></View>
                    <View style={styles.statCell}><StatTile label="Online" value={summary.online} tone="success" compact /></View>
                  </View>
                  <View style={[styles.statsRow, styles.statsRowSecond]}>
                    <View style={styles.statCell}><StatTile label="Attention" value={summary.needs_attention} tone="danger" compact /></View>
                    <View style={styles.statCell}><StatTile label="Monitoring" value={summary.monitoring} tone="warning" compact /></View>
                  </View>
                </Card>
              </Section>
            ) : null}
            <Section title="Filter">
              <Card style={styles.filterCard}>
                <SelectChips options={STATUS_OPTIONS} value={status} onChange={(value) => setStatus(value ?? '')} />
              </Card>
            </Section>
            <View style={styles.listHeading}>
              <Text style={styles.listHeadingText}>Devices</Text>
              <Text style={styles.listHeadingMeta}>{list.meta.total ?? list.items.length} total</Text>
            </View>
          </>
        }
      />
    </Screen>
  );
}

function SubscriptionNotice() {
  return (
    <Card style={styles.noticeCard}>
      <Badge label="Subscription required" tone="warning" />
      <Text style={styles.noticeText}>An active subscription is needed to view and manage routers.</Text>
    </Card>
  );
}

function RouterCard({ item, onPress }: { item: RouterRecord; onPress: () => void }) {
  const status = item.status ?? (item.is_online ? 'online' : 'offline');
  const tone = statusTone(status);
  const StatusIcon = tone === 'danger' ? WifiOff : Wifi;
  const iconColor = tone === 'success' ? theme.colors.success : tone === 'danger' ? theme.colors.danger : theme.colors.warning;
  const iconBg = tone === 'success' ? theme.colors.successSoft : tone === 'danger' ? theme.colors.dangerSoft : theme.colors.warningSoft;

  return (
    <Pressable onPress={onPress} style={({ pressed }) => [styles.routerCard, pressed && styles.routerCardPressed]}>
      <View style={styles.routerTop}>
        <View style={[styles.routerIcon, { backgroundColor: iconBg }]}>
          <StatusIcon size={18} color={iconColor} />
        </View>
        <View style={styles.routerMain}>
          <View style={styles.routerTitleRow}>
            <Text numberOfLines={1} style={styles.routerName}>{item.name}</Text>
            <Badge label={item.status_label ?? status} tone={tone} />
          </View>
          <Text numberOfLines={1} style={styles.routerIdentity}>{item.identity ?? item.host ?? 'No identity'}</Text>
        </View>
        <ChevronRight size={18} color={theme.colors.muted} />
      </View>

      <View style={styles.routerMetaRow}>
        <View style={styles.metaPill}>
          <MapPin size={12} color={theme.colors.muted} />
          <Text numberOfLines={1} style={styles.metaText}>{item.location ?? item.site ?? 'No location'}</Text>
        </View>
        <View style={styles.metaPill}>
          <Text numberOfLines={1} style={styles.metaText}>Seen {formatDate(item.last_seen_at ?? item.last_checked_at)}</Text>
        </View>
      </View>

      <View style={styles.routerFooter}>
        <Text style={styles.footerText}>{item.monitoring_enabled ? 'Monitoring on' : 'Monitoring off'}</Text>
        <Text style={styles.footerText}>{item.host ? `${item.host}${item.rest_port ? `:${item.rest_port}` : ''}` : 'No host'}</Text>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  noticeCard: { marginBottom: theme.spacing.md, gap: theme.spacing.xs },
  noticeText: { fontSize: 13, color: theme.colors.muted, lineHeight: 18 },
  summaryCard: { padding: theme.spacing.sm },
  filterCard: { paddingBottom: theme.spacing.xs },
  statsRow: { flexDirection: 'row', gap: theme.spacing.xs },
  statsRowSecond: { marginTop: theme.spacing.xs },
  statCell: { flex: 1, minWidth: 0 },
  listHeading: { marginTop: theme.spacing.lg, marginBottom: theme.spacing.sm, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  listHeadingText: { fontSize: 15, fontWeight: '700', color: theme.colors.text },
  listHeadingMeta: { fontSize: 12, color: theme.colors.muted, fontWeight: '600' },
  routerCard: {
    backgroundColor: theme.colors.surface,
    borderRadius: theme.radius.lg,
    borderWidth: 1,
    borderColor: '#E8EDF5',
    padding: theme.spacing.md,
    marginBottom: theme.spacing.sm,
  },
  routerCardPressed: { opacity: 0.85 },
  routerTop: { flexDirection: 'row', alignItems: 'center', gap: theme.spacing.sm },
  routerIcon: { width: 38, height: 38, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  routerMain: { flex: 1, minWidth: 0 },
  routerTitleRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  routerName: { flex: 1, minWidth: 0, fontSize: 15, fontWeight: '700', color: theme.colors.text },
  routerIdentity: { marginTop: 2, fontSize: 12, color: theme.colors.muted },
  routerMetaRow: { flexDirection: 'row', gap: 8, marginTop: theme.spacing.sm, flexWrap: 'wrap' },
  metaPill: { flexDirection: 'row', alignItems: 'center', gap: 4, backgroundColor: theme.colors.surfaceMuted, borderRadius: 999, paddingHorizontal: 10, paddingVertical: 5, maxWidth: '100%' },
  metaText: { fontSize: 11, color: theme.colors.muted, fontWeight: '500', flexShrink: 1 },
  routerFooter: { marginTop: theme.spacing.sm, paddingTop: theme.spacing.sm, borderTopWidth: 1, borderTopColor: '#EDF2F7', flexDirection: 'row', justifyContent: 'space-between', gap: theme.spacing.sm },
  footerText: { fontSize: 11, color: theme.colors.muted, flex: 1 },
});
