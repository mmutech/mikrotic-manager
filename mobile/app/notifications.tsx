import { useRouter } from 'expo-router';
import { CheckCheck } from 'lucide-react-native';
import { useState } from 'react';

import { api } from '@/src/api/endpoints';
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
} from '@/src/components/ui';
import { useResource } from '@/src/hooks/useResource';
import { formatDate } from '@/src/format';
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
  const list = useResource(() => api.notifications.list({ per_page: 50 }), []);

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
      {notice ? (
        <Card>
          <InfoRow label="Result" value={notice} />
        </Card>
      ) : null}

      {list.loading && !list.data ? <LoadingState label="Loading notifications…" /> : null}
      {list.error ? <ErrorState message={list.error.message} onRetry={() => void list.reload()} /> : null}

      {list.data?.items.length ? (
        <Section title="Recent">
          <Card>
            {list.data.items.map((item) => {
              const subtitle = [item.body, formatDate(item.created_at)].filter(Boolean).join(' · ');

              return (
                <ListRow
                  key={item.id}
                  title={item.title ?? item.kind}
                  subtitle={subtitle}
                  trailing={item.is_read ? undefined : <Badge label="New" tone="success" />}
                  onPress={() => void openNotification(item)}
                />
              );
            })}
          </Card>
        </Section>
      ) : list.data ? (
        <EmptyState
          title="No notifications yet"
          message="Subscription, voucher, and router alerts will appear here."
        />
      ) : null}
    </Screen>
  );
}
