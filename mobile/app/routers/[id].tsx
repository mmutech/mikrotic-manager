import { useLocalSearchParams } from 'expo-router';
import { Zap } from 'lucide-react-native';
import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import { canTestRouters } from '@/src/auth/permissions';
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
  StatTile,
} from '@/src/components/ui';
import { PaginatedList } from '@/src/components/PaginatedList';
import { useAction } from '@/src/hooks/useAction';
import { useLocalPagination } from '@/src/hooks/useLocalPagination';
import { useResource } from '@/src/hooks/useResource';
import { formatDate, statusTone } from '@/src/format';
import { theme } from '@/src/theme';
import type { HotspotProfile } from '@/src/types';

export default function RouterDetailScreen() {
  const params = useLocalSearchParams<{ id: string }>();
  const id = String(params.id ?? '');
  const { user } = useAuth();
  const resource = useResource(() => api.routers.show(id), [id]);
  const test = useAction(api.routers.test);
  const profiles = useResource(
    () => api.routers.hotspotProfiles(id).then((result) => result.profiles),
    [id],
  );
  const router = resource.data;
  const meta = router?.meta;
  const healthRows = (meta?.recent_health_checks ?? []).map((check) => ({
    key: String(check.id),
    check,
  }));
  const jobRows = (meta?.pending_jobs ?? []).map((job) => ({
    key: String(job.id),
    job,
  }));
  const profileRows = (profiles.data ?? []).map((profile) => ({
    key: profile.name,
    profile,
  }));
  const healthPage = useLocalPagination(healthRows, 10);
  const jobPage = useLocalPagination(jobRows, 10);
  const profilePage = useLocalPagination(profileRows, 10);
  const [notice, setNotice] = useState<string | null>(null);
  const [confirmTestOpen, setConfirmTestOpen] = useState(false);

  useEffect(() => {
    setNotice(null);
    setConfirmTestOpen(false);
  }, [id]);

  useEffect(() => {
    if (test.error) {
      setConfirmTestOpen(false);
      setNotice(test.error.message);
    }
  }, [test.error]);

  async function runTest(): Promise<void> {
    const job = await test.run(id);

    if (job) {
      setConfirmTestOpen(false);
      setNotice(`RouterJob #${job.id} is ${job.status_label ?? job.status}.`);
      await resource.reload();
    }
  }

  return (
    <Screen
      header={
        <PageHeader
          back
          title={router?.name ?? 'Router'}
          subtitle={router?.identity ?? 'RouterOS device'}
          action={
            meta?.can_test && canTestRouters(user) ? (
              <Button label="Test" icon={Zap} iconOnly compact loading={test.pending} onPress={() => setConfirmTestOpen(true)} />
            ) : null
          }
        />
      }>
      {notice ? (
        <Card style={styles.noticeCard}>
          <Text style={styles.noticeLabel}>Result</Text>
          <Text style={styles.noticeText}>{notice}</Text>
        </Card>
      ) : null}

      {resource.loading && !router ? <LoadingState label="Loading router…" /> : null}
      {resource.error ? <ErrorState message={resource.error.message} onRetry={() => void resource.reload()} /> : null}

      {router ? (
        <>
          <Card style={styles.heroCard}>
            <View style={styles.heroTop}>
              <View style={styles.heroText}>
                <Text style={styles.heroTitle}>{router.name}</Text>
                <Text style={styles.heroSubtitle}>{router.identity ?? router.host ?? 'No identity'}</Text>
              </View>
              <Badge label={router.status ?? (router.is_online ? 'online' : 'offline')} tone={statusTone(router.status ?? (router.is_online ? 'online' : 'offline'))} />
            </View>
            <View style={styles.metricRow}>
              <View style={styles.metricCell}><StatTile label="Latency" value={router.latency_ms === null || router.latency_ms === undefined ? '—' : `${router.latency_ms}ms`} compact /></View>
              <View style={styles.metricCell}><StatTile label="Failures" value={String(router.consecutive_failures ?? 0)} compact tone={(router.consecutive_failures ?? 0) > 0 ? 'danger' : 'success'} /></View>
              <View style={styles.metricCell}><StatTile label="Monitoring" value={router.monitoring_enabled ? 'On' : 'Off'} compact tone={router.monitoring_enabled ? 'success' : 'warning'} /></View>
            </View>
          </Card>

          <Section title="Connection details">
            <Card>
              <InfoRow label="Public ID" value={router.public_id ?? '—'} />
              <InfoRow label="Host" value={`${router.host ?? '—'}:${router.rest_port ?? '—'}`} />
              <InfoRow label="Location" value={router.location ?? router.site ?? '—'} />
              <InfoRow label="Last seen" value={formatDate(router.last_seen_at)} />
              <InfoRow label="Last checked" value={formatDate(router.last_checked_at)} />
            </Card>
          </Section>

          <Section title="Recent health checks">
            <Card style={styles.listCard}>
              {healthRows.length ? (
                <PaginatedList
                  items={healthPage.items}
                  keyExtractor={(row) => row.key}
                  renderItem={({ item }) => (
                    <ListRow
                      title={item.check.status_label ?? item.check.status ?? 'Check'}
                      subtitle={`${formatDate(item.check.checked_at)} · ${item.check.identity ?? 'no identity'}`}
                      trailing={<Badge label={item.check.status ?? 'unknown'} tone={statusTone(item.check.status)} />}
                    />
                  )}
                  loading={false}
                  loadingMore={false}
                  error={null}
                  hasMore={healthPage.hasMore}
                  onLoadMore={healthPage.loadMore}
                  onReload={() => void resource.reload()}
                  scrollEnabled={false}
                  enableRefresh={false}
                  showEndOfList={false}
                  contentContainerStyle={{ paddingBottom: 0 }}
                />
              ) : (
                <Text style={styles.emptyText}>No health checks recorded yet.</Text>
              )}
            </Card>
          </Section>

          <Section title="Pending jobs">
            <Card style={styles.listCard}>
              {jobRows.length ? (
                <PaginatedList
                  items={jobPage.items}
                  keyExtractor={(row) => row.key}
                  renderItem={({ item }) => (
                    <ListRow
                      title={item.job.type.replaceAll('_', ' ')}
                      subtitle={`Attempt ${item.job.attempts ?? 0}/${item.job.max_attempts ?? 0} · ${formatDate(item.job.created_at)}`}
                      trailing={<Badge label={item.job.status} tone={statusTone(item.job.status)} />}
                    />
                  )}
                  loading={false}
                  loadingMore={false}
                  error={null}
                  hasMore={jobPage.hasMore}
                  onLoadMore={jobPage.loadMore}
                  onReload={() => void resource.reload()}
                  scrollEnabled={false}
                  enableRefresh={false}
                  showEndOfList={false}
                  contentContainerStyle={{ paddingBottom: 0 }}
                />
              ) : (
                <Text style={styles.emptyText}>No pending RouterOS jobs.</Text>
              )}
            </Card>
          </Section>

          <Section
            title="HotSpot profiles"
            action={
              <Button
                label="Read profiles"
                compact
                variant="secondary"
                loading={profiles.loading}
                onPress={() => void profiles.reload()}
              />
            }>
            <Card style={styles.listCard}>
              {profiles.error ? <ErrorState message={profiles.error.message} onRetry={() => void profiles.reload()} /> : null}
              {profileRows.length ? (
                <PaginatedList
                  items={profilePage.items}
                  keyExtractor={(row) => row.key}
                  renderItem={({ item }) => {
                    const profile: HotspotProfile = item.profile;

                    return (
                      <ListRow
                        title={profile.name}
                        subtitle={profile.rate_limit ?? 'No rate limit'}
                        trailing={<Badge label={`${profile.upload_speed_kbps ?? '—'}/${profile.download_speed_kbps ?? '—'} kb`} />}
                      />
                    );
                  }}
                  loading={false}
                  loadingMore={false}
                  error={null}
                  hasMore={profilePage.hasMore}
                  onLoadMore={profilePage.loadMore}
                  onReload={() => void profiles.reload()}
                  scrollEnabled={false}
                  enableRefresh={false}
                  showEndOfList={false}
                  contentContainerStyle={{ paddingBottom: 0 }}
                />
              ) : profiles.data ? (
                <Text style={styles.emptyText}>No HotSpot profiles found on this router.</Text>
              ) : null}
            </Card>
          </Section>
        </>
      ) : null}

      <ConfirmModal
        visible={confirmTestOpen}
        title="Queue connection test?"
        message="This creates a tracked RouterJob and performs read-only RouterOS checks."
        confirmLabel="Queue test"
        loading={test.pending}
        onCancel={() => setConfirmTestOpen(false)}
        onConfirm={() => void runTest()}
      />
    </Screen>
  );
}

const styles = StyleSheet.create({
  noticeCard: { backgroundColor: theme.colors.primarySoft, borderColor: '#BFDBFE' },
  noticeLabel: { fontSize: 11, fontWeight: '700', color: theme.colors.primary, textTransform: 'uppercase', letterSpacing: 0.5 },
  noticeText: { marginTop: 4, fontSize: 14, color: theme.colors.text, fontWeight: '600' },
  heroCard: { padding: theme.spacing.lg },
  heroTop: { flexDirection: 'row', justifyContent: 'space-between', gap: theme.spacing.sm, alignItems: 'flex-start', marginBottom: theme.spacing.md },
  heroText: { flex: 1, minWidth: 0 },
  heroTitle: { fontSize: 22, fontWeight: '800', color: theme.colors.text, letterSpacing: -0.3 },
  heroSubtitle: { marginTop: 2, fontSize: 13, color: theme.colors.muted },
  metricRow: { flexDirection: 'row', gap: theme.spacing.xs },
  metricCell: { flex: 1, minWidth: 0 },
  listCard: { paddingBottom: 0 },
  emptyText: { paddingVertical: theme.spacing.md, fontSize: 13, color: theme.colors.muted },
});