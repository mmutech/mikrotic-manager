import * as WebBrowser from 'expo-web-browser';
import { useEffect, useState } from 'react';
import { View } from 'react-native';

import { api } from '@/src/api/endpoints';
import { PaginatedList } from '@/src/components/PaginatedList';
import {
  Badge,
  Button,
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
} from '@/src/components/ui';
import { formatDate, formatMoney, humanize, statusTone } from '@/src/format';
import { useAction } from '@/src/hooks/useAction';
import { useLocalPagination } from '@/src/hooks/useLocalPagination';
import { useResource } from '@/src/hooks/useResource';
import type { Identifier, SubscriptionRouterState } from '@/src/types';

export default function SubscriptionScreen() {
  const [notice, setNotice] = useState<string | null>(null);
  const [type, setType] = useState('monthly');
  const [routerId, setRouterId] = useState('');
  const resource = useResource(() => api.subscription.mine(), []);
  const plans = useResource(() => api.subscription.plans(), []);
  const request = useAction(async () => {
    const result = await api.subscription.requestRenewal({ type, router_id: routerId });
    await resource.reload();
    return result;
  });
  const payment = useAction(async (subscriptionId: Identifier) => {
    const checkout = await api.subscription.initializePayment(subscriptionId);

    return WebBrowser.openBrowserAsync(checkout.authorization_url);
  });

  const data = resource.data;
  const routerStates = data?.routers ?? [];
  const requestableRouters = routerStates.filter((router) => router.can_request);

  useEffect(() => {
    if (!requestableRouters.length) return;

    const identifierOf = (router: SubscriptionRouterState): string => String(router.public_id ?? router.id);

    if (!requestableRouters.some((router) => identifierOf(router) === routerId)) {
      setRouterId(identifierOf(requestableRouters[0]));
    }
  }, [requestableRouters, routerId]);

  const planOptions = (plans.data ?? []).map((option) => ({
    label: `${option.label} · ${formatMoney(option.price, option.currency)} / ${option.days} days`,
    value: option.value,
  }));
  const selectedPlan = plans.data?.find((option) => option.value === type);
  const routerOptions = requestableRouters.map((router) => ({
    label: `${router.name} · ${routerStatusLabel(router.status)}`,
    value: String(router.public_id ?? router.id),
  }));
  const selectedRouter = requestableRouters.find(
    (router) => String(router.public_id ?? router.id) === routerId,
  );
  const routerRows = routerStates.map((router) => ({
    key: String(router.id),
    router,
  }));
  const routerPage = useLocalPagination(routerRows, 10);
  const historyRows = (data?.history ?? []).map((item) => ({
    key: String(item.id),
    item,
  }));
  const historyPage = useLocalPagination(historyRows, 10);

  async function submitRequest(): Promise<void> {
    const result = await request.run();

    if (!result) return;

    setNotice(
      `${result.plan?.label ?? result.subscription.type_label} request for ${result.router?.name ?? selectedRouter?.name ?? 'the selected router'} submitted at ${formatMoney(result.subscription.price, result.subscription.currency)}. Opening the payment platform…`,
    );
    await openPayment(result.subscription.id);
  }

  async function openPayment(subscriptionId: Identifier): Promise<void> {
    setNotice('Opening the secure payment platform. Complete the checkout, then return to the app.');

    const result = await payment.run(subscriptionId);

    if (!result) {
      setNotice('The payment platform could not be opened. Use the pending request below to try again.');
      return;
    }

    await resource.reload();
    setNotice('Payment window closed. Your subscription activates automatically once the payment is confirmed.');
  }

  const expiringSoonRouters = routerStates.filter((router) => router.expiring_soon || router.status === 'expiring_soon');
  const expiredRouters = routerStates.filter((router) => router.status === 'needs_renewal');
  const statusLabel = !data?.requires_subscription
    ? 'Not required'
    : expiredRouters.length > 0
      ? data.has_active_subscription
        ? 'Partially active'
        : 'Needs renewal'
      : expiringSoonRouters.length > 0
        ? 'Expiring soon'
        : data.pending
          ? 'Pending'
          : 'Active';
  const statusToneValue = !data?.requires_subscription
    ? 'active'
    : expiredRouters.length > 0
      ? 'expired'
      : expiringSoonRouters.length > 0
        ? 'expiring'
        : data.pending
          ? 'pending'
          : 'active';

  return (
    <Screen header={<PageHeader title="Subscription" subtitle="Request access and review request history" back />}>
      {notice ? (
        <Card>
          <InfoRow label="Result" value={notice} />
        </Card>
      ) : null}
      {payment.pending ? <LoadingState label="Opening payment platform…" /> : null}
      {payment.error ? <ErrorState message={payment.error.message} /> : null}

      {resource.loading && !data ? <LoadingState label="Loading subscription…" /> : null}
      {resource.error ? (
        <ErrorState message={resource.error.message} onRetry={() => void resource.reload()} />
      ) : null}

      {data ? (
        <>
          <Section title="Current status">
            <Card>
              <Badge label={statusLabel} tone={statusTone(statusToneValue)} />
              <View style={{ height: 12 }} />
              <InfoRow label="Requires subscription" value={data.requires_subscription ? 'Yes' : 'No'} />
              <InfoRow label="Assigned routers" value={String(routerStates.length)} />
              <InfoRow label="Active routers" value={String(routerStates.filter((router) => router.has_active).length)} />
              <InfoRow label="Routers ready to renew" value={String(requestableRouters.length)} />
              <InfoRow
                label="Pending requests"
                value={String(data.pending_count ?? routerStates.filter((router) => router.has_pending).length)}
              />
              <PaginatedList
                items={routerPage.items}
                keyExtractor={(row) => row.key}
                renderItem={({ item }) => {
                  const router = item.router;

                  return (
                    <ListRow
                      title={router.name}
                      subtitle={
                        router.has_pending
                          ? `${router.pending?.type_label ?? 'Renewal'} pending`
                          : router.expiring_soon
                            ? `Expires ${formatDate(router.active?.expires_at ?? router.expires_at)} · ${router.days_remaining ?? 0} days left`
                            : router.has_active
                              ? `Active until ${formatDate(router.active?.expires_at)}`
                              : 'Needs renewal'
                      }
                      trailing={
                        <Badge
                          label={routerStatusLabel(router.status)}
                          tone={statusTone(
                            router.status === 'active'
                              ? 'active'
                              : router.status === 'pending'
                                ? 'pending'
                                : router.status === 'expiring_soon'
                                  ? 'expiring'
                                  : 'expired',
                          )}
                        />
                      }
                    />
                  );
                }}
                loading={false}
                loadingMore={false}
                error={null}
                hasMore={routerPage.hasMore}
                onLoadMore={routerPage.loadMore}
                onReload={() => void resource.reload()}
                scrollEnabled={false}
                enableRefresh={false}
                showEndOfList={false}
                contentContainerStyle={{ paddingBottom: 0 }}
              />
              {!data.requires_subscription ? (
                <InfoRow label="Note" value="Your role does not require a subscription." />
              ) : null}
            </Card>
          </Section>

          <Section title="Request subscription">
            <Card>
              {!data.requires_subscription ? (
                <InfoRow label="Status" value="No subscription request is needed for your role." />
              ) : requestableRouters.length === 0 ? (
                <InfoRow label="Status" value="Every assigned router is active outside the renewal window or already has a pending request." />
              ) : (
                <>
                  <InfoRow label="Status" value="Choose an expired router or one inside its renewal window. Other routers are unaffected." />
                  <View style={{ height: 12 }} />
                  <SelectChips
                    options={routerOptions}
                    value={routerId}
                    onChange={(value) => setRouterId(value ?? '')}
                  />
                  <InfoRow label="Selected router" value={selectedRouter?.name ?? '—'} />
                  <View style={{ height: 8 }} />
                  <SelectChips
                    options={planOptions}
                    value={type}
                    onChange={(value) => setType(value ?? 'monthly')}
                  />
                  <View style={{ height: 8 }} />
                  <InfoRow
                    label="Selected price"
                    value={
                      selectedPlan
                        ? `${formatMoney(selectedPlan.price, selectedPlan.currency)} / ${selectedPlan.days} days`
                        : '—'
                    }
                  />
                  <View style={{ height: 12 }} />
                  <Button
                    label={selectedRouter?.expiring_soon ? 'Renew early' : 'Request renewal'}
                    disabled={!selectedRouter || plans.loading || planOptions.length === 0}
                    loading={request.pending || payment.pending}
                    onPress={() => void submitRequest()}
                  />
                  {request.error ? <ErrorState message={request.error.message} /> : null}
                </>
              )}
            </Card>
          </Section>

          <Section title="Request history">
            <Card>
              {historyRows.length ? (
                <PaginatedList
                  items={historyPage.items}
                  keyExtractor={(row) => row.key}
                  renderItem={({ item }) => (
                    <ListRow
                      title={item.item.type_label}
                      subtitle={`${formatMoney(item.item.price, item.item.currency)} · ${formatDate(item.item.starts_at ?? item.item.created_at)} → ${formatDate(item.item.expires_at)}`}
                      trailing={
                        <View style={{ alignItems: 'flex-end' }}>
                          <Badge label={humanize(item.item.status)} tone={statusTone(item.item.status)} />
                          {item.item.status === 'pending' ? (
                            <Button
                              label="Pay now"
                              compact
                              loading={payment.pending}
                              onPress={() => void openPayment(item.item.id)}
                            />
                          ) : null}
                        </View>
                      }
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
                <EmptyState title="No subscription requests yet" message="Requests you submit will appear here." />
              )}
            </Card>
          </Section>
        </>
      ) : null}
    </Screen>
  );
}

function routerStatusLabel(status: SubscriptionRouterState['status']): string {
  if (status === 'active') return 'Active';
  if (status === 'pending') return 'Pending';
  if (status === 'expiring_soon') return 'Expiring soon';

  return 'Needs renewal';
}
