import { useLocalSearchParams, useRouter } from 'expo-router';
import { Printer } from 'lucide-react-native';
import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { api } from '@/src/api/endpoints';
import {
  Badge,
  Button,
  Card,
  ConfirmModal,
  ErrorState,
  InfoRow,
  LoadingState,
  PageHeader,
  Screen,
  Section,
  StatTile,
  TextField,
} from '@/src/components/ui';
import { useAction } from '@/src/hooks/useAction';
import { useResource } from '@/src/hooks/useResource';
import { connectionLabel, formatBytes, formatDate, formatDuration, statusTone } from '@/src/format';
import { printVouchers } from '@/src/print/vouchers';
import { theme } from '@/src/theme';

export default function VoucherDetailScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{ id: string }>();
  const id = String(params.id ?? '');
  const resource = useResource(() => api.vouchers.show(id), [id]);
  const voucher = resource.data;
  const connectionStatus =
    voucher?.connection_status ?? voucher?.live_usage?.connection_status ?? voucher?.live_usage?.status ?? 'unknown';
  const connectionText =
    voucher?.connection_label ?? voucher?.live_usage?.connection_label ?? connectionLabel(connectionStatus);
  const [notes, setNotes] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [confirmRevokeOpen, setConfirmRevokeOpen] = useState(false);

  useEffect(() => {
    setNotes(voucher?.notes ?? '');
  }, [voucher?.notes]);

  const saveNotes = useAction(async () => {
    const updated = await api.vouchers.update(id, notes || null);
    await resource.reload();
    return updated;
  });

  const provision = useAction(async () => {
    const updated = await api.vouchers.provision(id);
    await resource.reload();
    return updated;
  });

  const revoke = useAction(async () => {
    const updated = await api.vouchers.revoke(id);
    await resource.reload();
    return updated;
  });

  const print = useAction(async () => (voucher ? printVouchers([voucher]) : null));

  async function runRevoke(): Promise<void> {
    const result = await revoke.run();
    setConfirmRevokeOpen(false);
    setNotice(result ? 'Revocation queued.' : 'The voucher could not be queued for revocation.');
  }

  return (
    <Screen
      header={
        <PageHeader
          back
          title={voucher?.username ?? 'Voucher'}
          subtitle={voucher?.public_id ?? 'HotSpot voucher'}
          action={
            <Button
              label="Printer settings"
              icon={Printer}
              iconOnly
              compact
              onPress={() => router.push('/printer-settings')}
            />
          }
        />
      }>
      {notice ? (
        <Card style={styles.noticeCard}>
          <Text style={styles.noticeLabel}>Result</Text>
          <Text style={styles.noticeText}>{notice}</Text>
        </Card>
      ) : null}

      {resource.loading && !voucher ? <LoadingState label="Loading voucher…" /> : null}
      {resource.error ? <ErrorState message={resource.error.message} onRetry={() => void resource.reload()} /> : null}

      {voucher ? (
        <>
          <Card style={styles.heroCard}>
            <View style={styles.badgeRow}>
              <Badge label={voucher.lifecycle_label ?? voucher.lifecycle_status ?? 'unknown'} tone={statusTone(voucher.lifecycle_status)} />
              <Badge label={connectionText} tone={statusTone(connectionStatus)} />
              <Badge label={voucher.provisioning_label ?? voucher.provisioning_status ?? 'unknown'} tone={statusTone(voucher.provisioning_status)} />
            </View>
            <Text style={styles.heroUsername}>{voucher.username}</Text>
            <Text style={styles.heroMeta}>{voucher.router_name ?? String(voucher.router_id)} · {voucher.plan_name ?? 'No plan'}</Text>
            <View style={styles.metricRow}>
              <View style={styles.metricCell}><StatTile label="Used" value={formatBytes(voucher.used_bytes)} compact /></View>
              <View style={styles.metricCell}><StatTile label="Remaining" value={formatBytes(voucher.remaining_bytes)} compact tone="success" /></View>
            </View>
            <View style={[styles.metricRow, styles.metricRowSecond]}>
              <View style={styles.metricCell}><StatTile label="Time used" value={formatDuration(voucher.time_used_seconds)} compact /></View>
              <View style={styles.metricCell}><StatTile label="Connected" value={voucher.connected_time ?? voucher.live_usage?.connected_time ?? '—'} compact tone="warning" /></View>
            </View>
          </Card>

          <Section title="Voucher details">
            <Card>
              <InfoRow label="Password" value={voucher.password ?? 'Not shown'} />
              <InfoRow label="Profile" value={voucher.hotspot_profile ?? '—'} />
              <InfoRow label="Quota" value={voucher.quota_label ?? formatBytes(voucher.data_allowance_bytes)} />
              <InfoRow label="Time allowance" value={formatDuration(voucher.time_allowance_seconds)} />
              <InfoRow label="Activated" value={formatDate(voucher.activated_at)} />
              <InfoRow label="Expires" value={formatDate(voucher.expires_at)} />
              <InfoRow label="Provisioned" value={formatDate(voucher.provisioned_at)} />
              <InfoRow label="Revoked" value={formatDate(voucher.revoked_at)} />
            </Card>
          </Section>

          <Section title="Live RouterOS usage">
            <Card>
              <InfoRow label="Connection" value={connectionText} />
              <InfoRow label="Connected time" value={voucher.connected_time ?? voucher.live_usage?.connected_time ?? '—'} />
              <InfoRow label="Consumption" value={voucher.consumption ?? voucher.live_usage?.consumption ?? '—'} />
            </Card>
          </Section>

          {voucher.provisioning_error ? (
            <Section title="Provisioning error">
              <Card style={styles.errorCard}>
                <Text style={styles.errorText}>{voucher.provisioning_error}</Text>
              </Card>
            </Section>
          ) : null}

          <Section title="Notes">
            <Card>
              <TextField
                label="Internal notes"
                value={notes}
                onChangeText={setNotes}
                multiline
                numberOfLines={3}
                placeholder="Optional notes"
              />
              <Button label="Save notes" variant="secondary" compact loading={saveNotes.pending} onPress={() => void saveNotes.run()} />
            </Card>
          </Section>

          <Section title="Actions">
            <Card style={styles.actionsCard}>
              <Button
                label="Provision voucher"
                loading={provision.pending}
                disabled={!voucher.can_be_provisioned}
                onPress={async () => {
                  const result = await provision.run();
                  setNotice(result ? 'Provisioning queued.' : 'The voucher could not be queued for provisioning.');
                }}
              />
              <Button
                label="Revoke voucher"
                variant="danger"
                loading={revoke.pending}
                disabled={voucher.provisioning_status === 'disabled' || voucher.provisioning_status === 'removed' || voucher.lifecycle_status === 'revoked'}
                onPress={() => setConfirmRevokeOpen(true)}
              />
              {voucher.actions?.print !== false && voucher.can_be_printed !== false ? (
                <Button
                  label="Print voucher"
                  variant="secondary"
                  loading={print.pending}
                  onPress={async () => {
                    const result = await print.run();
                    setNotice(result?.note ?? 'The voucher could not be printed.');
                  }}
                />
              ) : null}
            </Card>
          </Section>
        </>
      ) : null}

      <ConfirmModal
        visible={confirmRevokeOpen}
        title="Revoke voucher?"
        message="This queues Disable + disconnect with RouterOS read-back verification."
        confirmLabel="Revoke"
        destructive
        loading={revoke.pending}
        onCancel={() => setConfirmRevokeOpen(false)}
        onConfirm={() => void runRevoke()}
      />
    </Screen>
  );
}

const styles = StyleSheet.create({
  noticeCard: { backgroundColor: theme.colors.primarySoft, borderColor: '#BFDBFE' },
  noticeLabel: { fontSize: 11, fontWeight: '700', color: theme.colors.primary, textTransform: 'uppercase', letterSpacing: 0.5 },
  noticeText: { marginTop: 4, fontSize: 14, color: theme.colors.text, fontWeight: '600' },
  heroCard: { padding: theme.spacing.lg },
  badgeRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: theme.spacing.sm },
  heroUsername: { fontSize: 24, fontWeight: '800', color: theme.colors.text, letterSpacing: -0.3 },
  heroMeta: { marginTop: 2, fontSize: 13, color: theme.colors.muted, marginBottom: theme.spacing.md },
  metricRow: { flexDirection: 'row', gap: theme.spacing.xs },
  metricRowSecond: { marginTop: theme.spacing.xs },
  metricCell: { flex: 1, minWidth: 0 },
  errorCard: { backgroundColor: theme.colors.dangerSoft, borderColor: '#FECACA' },
  errorText: { fontSize: 13, color: theme.colors.danger, lineHeight: 19 },
  actionsCard: { gap: 10 },
});