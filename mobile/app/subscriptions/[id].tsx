import { useLocalSearchParams } from 'expo-router';
import { Alert, View } from 'react-native';
import { useEffect, useState } from 'react';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import { canApproveSubscriptions } from '@/src/auth/permissions';
import {
  Badge,
  Button,
  Card,
  ErrorState,
  InfoRow,
  ListRow,
  LoadingState,
  PageHeader,
  Screen,
  Section,
  SelectChips,
  TextField,
} from '@/src/components/ui';
import { PaginatedList } from '@/src/components/PaginatedList';
import { useAction } from '@/src/hooks/useAction';
import { useLocalPagination } from '@/src/hooks/useLocalPagination';
import { useResource } from '@/src/hooks/useResource';
import { formatDate, formatMoney, statusTone } from '@/src/format';

export default function SubscriptionDetailScreen() {
  const params = useLocalSearchParams<{ id: string }>();
  const id = String(params.id ?? '');
  const { user } = useAuth();
  const resource = useResource(() => api.subscription.show(id), [id]);
  const plans = useResource(() => api.subscription.plans(), []);

  const [type, setType] = useState('monthly');
  const [routerId, setRouterId] = useState('');
  const [monthlyPrice, setMonthlyPrice] = useState('0');
  const [yearlyPrice, setYearlyPrice] = useState('0');
  const [priceNotice, setPriceNotice] = useState<string | null>(null);

  const admin = resource.data;

  useEffect(() => {
    if (! plans.data) {
      return;
    }

    setMonthlyPrice(String(plans.data.find((option) => option.value === 'monthly')?.price ?? 0));
    setYearlyPrice(String(plans.data.find((option) => option.value === 'yearly')?.price ?? 0));
  }, [plans.data]);

  useEffect(() => {
    const routers = admin?.meta?.routers ?? [];
    const preferred = admin?.active_subscription?.router?.public_id
      ?? admin?.active_subscription?.router?.id
      ?? routers[0]?.public_id
      ?? routers[0]?.id;

    if (!routerId && preferred !== undefined && preferred !== null && String(preferred) !== '') {
      setRouterId(String(preferred));
    }
  }, [admin, routerId]);

  const planOptions = (plans.data ?? []).map((option) => ({
    label: `${option.label} · ${formatMoney(option.price, option.currency)} / ${option.days} days`,
    value: option.value,
  }));
  const selectedPlan = plans.data?.find((option) => option.value === type);
  const routerOptions = (admin?.meta?.routers ?? []).map((router) => ({
    label: router.name,
    value: String(router.public_id ?? router.id),
  }));
  const selectedRouter = (admin?.meta?.routers ?? []).find(
    (router) => String(router.public_id ?? router.id) === routerId,
  );

  const activate = useAction(async () => {
    if (!routerId) {
      Alert.alert('Choose a router', 'Select the router this subscription should cover.');

      return null;
    }

    const result = await api.subscription.activate(id, { type, router_id: routerId });
    await resource.reload();
    return result;
  });

  const savePrices = useAction(async () => {
    const result = await api.subscription.updatePrices({
      monthly: Number(monthlyPrice),
      yearly: Number(yearlyPrice),
    });

    setPriceNotice('Subscription type prices updated.');
    await plans.reload();
    return result;
  });

  const deactivate = useAction(async () => {
    if (!routerId) {
      Alert.alert('Choose a router', 'Select the router whose subscription should end.');

      return null;
    }

    const result = await api.subscription.deactivate(id, { router_id: routerId });
    await resource.reload();
    return result;
  });

  const historyRows = (admin?.meta?.history ?? []).map((item) => ({
    key: String(item.id),
    item,
  }));
  const historyPage = useLocalPagination(historyRows, 10);

  function confirmDeactivate(): void {
    Alert.alert(
      'Deactivate subscription?',
      `This immediately ends the subscription for ${selectedRouter?.name ?? 'the selected router'}. Other routers stay active.`,
      [
        { text: 'Cancel', style: 'cancel' },
        {
          text: 'Deactivate',
          style: 'destructive',
          onPress: async () => {
            const result = await deactivate.run();
            Alert.alert(result ? 'Deactivated' : 'Unable to deactivate', result ? `${result.deactivated} subscription(s) ended.` : deactivate.error?.message);
          },
        },
      ],
    );
  }

  return (
    <Screen
      header={
        <PageHeader
          back
          title={admin?.name ?? 'Subscription'}
          subtitle={admin?.email ?? 'Network administrator'}
        />
      }>
      {resource.loading && !admin ? <LoadingState label="Loading subscription…" /> : null}
      {resource.error ? <ErrorState message={resource.error.message} onRetry={() => void resource.reload()} /> : null}

      {admin ? (
        <>
          <Card>
            <Badge label={admin.status ?? 'active'} tone={statusTone(admin.status)} />
            <View style={{ height: 12 }} />
            <InfoRow label="Requires subscription" value={admin.requires_subscription ? 'Yes' : 'No'} />
            <InfoRow label="Has active" value={admin.has_active_subscription ? 'Yes' : 'No'} />
            <InfoRow label="Plan" value={admin.active_subscription?.type_label ?? '—'} />
            <InfoRow
              label="Price"
              value={
                admin.active_subscription
                  ? formatMoney(admin.active_subscription.price, admin.active_subscription.currency)
                  : '—'
              }
            />
            <InfoRow
              label="Active until"
              value={formatDate(admin.active_subscription?.expires_at)}
            />
            <InfoRow label="Roles" value={admin.roles.join(', ') || '—'} />
          </Card>

          <Section title="Activate">
            <Card>
              <SelectChips
                options={routerOptions}
                value={routerId}
                onChange={(value) => setRouterId(value ?? '')}
              />
              <View style={{ height: 8 }} />
              <InfoRow label="Router" value={selectedRouter?.name ?? '—'} />
              <View style={{ height: 10 }} />
              <SelectChips
                options={planOptions}
                value={type}
                onChange={(value) => setType(value ?? 'monthly')}
              />
              <View style={{ height: 10 }} />
              <InfoRow
                label="Price"
                value={
                  selectedPlan
                    ? formatMoney(selectedPlan.price, selectedPlan.currency)
                    : '—'
                }
              />
              <Button
                label="Activate subscription"
                loading={activate.pending}
                disabled={planOptions.length === 0 || !routerId}
                onPress={async () => {
                  const result = await activate.run();
                  Alert.alert(result ? 'Activated' : 'Unable to activate', result ? 'Subscription activated.' : activate.error?.message);
                }}
              />
            </Card>
          </Section>

          {canApproveSubscriptions(user) ? (
            <Section title="Type prices">
              <Card>
                <TextField
                  label="Monthly price"
                  value={monthlyPrice}
                  onChangeText={setMonthlyPrice}
                  keyboardType="decimal-pad"
                  error={savePrices.error?.errors.monthly?.[0] ?? null}
                />
                <TextField
                  label="Yearly price"
                  value={yearlyPrice}
                  onChangeText={setYearlyPrice}
                  keyboardType="decimal-pad"
                  error={savePrices.error?.errors.yearly?.[0] ?? null}
                />
                {priceNotice ? <InfoRow label="Result" value={priceNotice} /> : null}
                {plans.error ? <ErrorState message={plans.error.message} onRetry={() => void plans.reload()} /> : null}
                <Button
                  label="Save prices"
                  loading={savePrices.pending}
                  onPress={() => void savePrices.run()}
                />
              </Card>
            </Section>
          ) : null}

          <Section title="History">
            <Card>
              {historyRows.length ? (
                <PaginatedList
                  items={historyPage.items}
                  keyExtractor={(row) => row.key}
                  renderItem={({ item }) => (
                    <ListRow
                      title={item.item.type_label}
                      subtitle={`${formatMoney(item.item.price, item.item.currency)} · ${formatDate(item.item.starts_at)} → ${formatDate(item.item.expires_at)}`}
                      trailing={<Badge label={item.item.status} tone={statusTone(item.item.status)} />}
                    />
                  )}
                  loading={false}
                  loadingMore={false}
                  error={null}
                  hasMore={historyPage.hasMore}
                  onLoadMore={historyPage.loadMore}
                  onReload={() => void resource.reload()}
                  scrollEnabled={false}
                  enableRefresh={false}
                  showEndOfList={false}
                  contentContainerStyle={{ paddingBottom: 0 }}
                />
              ) : (
                <ListRow title="No subscription history." subtitle="" />
              )}
            </Card>
          </Section>

          <Section title="Danger zone">
            <Card>
              <Button
                label="Deactivate"
                variant="danger"
                loading={deactivate.pending}
                disabled={!routerId}
                onPress={confirmDeactivate}
              />
            </Card>
          </Section>
        </>
      ) : null}
    </Screen>
  );
}
