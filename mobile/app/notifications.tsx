import { useRouter } from 'expo-router';
import { CheckCheck } from 'lucide-react-native';
import { useState } from 'react';
import { View } from 'react-native';

import { api } from '@/src/api/endpoints';
import {
  Badge,
  Button,
  Card,
  EmptyState,
  InfoRow,
  ListRow,
  PageHeader,
  Screen,
} from '@/src/components/ui';
import { PaginatedList } from '@/src/components/PaginatedList';
import { usePaginatedResource } from '@/src/hooks/usePaginatedResource';
import { formatDate } from '@/src/format';
import { theme } from '@/src/theme';
import type { AppNotification } from '@/src/types';

const SCREENS: Record<string, string> = {
  vouchers: '/vouchers',
  reports: '/reports',
  subscription: '/subscription',
  'subscription-requests': '/subscription-requests',
  'router-status': '/router-status',
};

function targetFor(item: AppNotification): string | null {
  if (item.screen === 'vouchers' && typeof item.data.voucher_id === 'string') {
    return `/vouchers/${item.data.voucher_id}`;
  }

  if (item.screen === 'router-status' && typeof item.data.router_id === 'string') {
    return `/routers/${item.data.router_id}`;
  }

  return item.screen ? SCREENS[item.screen] ?? null : null;
}

export default function NotificationsScreen() {
  const router = useRouter();
  const [notice, setNotice] = useState<string | null>(null);
  const list = usePaginatedResource(
    (params) => api.notifications.list(params),
    [],
    { perPage: 10, getKey: (item) => String(item.id) },
  );

  async function openNotification(item: AppNotification): Promise<void> {
    if (!item.is_read) {
      await api.notifications.markRead(item.id);
      await list.reload();
    }

    const target = targetFor(item);

    if (target) {
      router.push(target as Parameters<typeof router.push>[0]);
    }
  }

  async function markAllRead(): Promise<void> {
    await api.notifications.markAllRead();
    await list.reload();
    setNotice('All notifications marked as read.');
  }

  return (
    <Screen
      scroll={false}
      contentStyle={{ flex: 1, paddingBottom: 0 }}
      header={
        <PageHeader
          back
          title="Notifications"
          subtitle="Alerts from your network"
          action={
            <Button
              label="Mark all read"
              icon={CheckCheck}
              iconOnly
              compact
              variant="secondary"
              onPress={() => void markAllRead()}
            />
          }
        />
      }>
      <PaginatedList
        items={list.items}
        keyExtractor={(item) => String(item.id)}
        renderItem={({ item }) => {
          const subtitle = [item.body, formatDate(item.created_at)].filter(Boolean).join(' · ');

          return (
            <Card style={{ paddingVertical: 0, marginBottom: theme.spacing.sm }}>
              <ListRow
                title={item.title ?? item.kind}
                subtitle={subtitle}
                trailing={item.is_read ? undefined : <Badge label="New" tone="success" />}
                onPress={() => void openNotification(item)}
                style={{ borderBottomWidth: 0 }}
              />
            </Card>
          );
        }}
        loading={list.loading}
        loadingMore={list.loadingMore}
        error={list.error}
        loadMoreError={list.loadMoreError}
        hasMore={list.hasMore}
        onLoadMore={list.loadMore}
        onReload={list.reload}
        loadingLabel="Loading notifications…"
        ListHeaderComponent={
          notice ? (
            <Card>
              <InfoRow label="Result" value={notice} />
            </Card>
          ) : undefined
        }
        ListEmptyComponent={
          <EmptyState
            title="No notifications yet"
            message="Subscription, voucher, and router alerts will appear here."
          />
        }
        ListFooterComponent={<View style={{ height: 8 }} />}
      />
    </Screen>
  );
}
