import { useFocusEffect } from 'expo-router';
import { Bell } from 'lucide-react-native';
import { useCallback } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { api } from '@/src/api/endpoints';
import { useResource } from '@/src/hooks/useResource';
import { theme } from '@/src/theme';

/** Icon-only header action with the current unread count. */
export function NotificationBell({ onPress }: { onPress: () => void }) {
  const unreadCount = useResource(() => api.notifications.unreadCount(), []);
  const unread = Math.max(0, unreadCount.data?.count ?? 0);

  // Keep the badge fresh after returning from the notification screen.
  useFocusEffect(useCallback(() => {
    void unreadCount.reload();
  }, [unreadCount.reload]));

  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityLabel={unread > 0 ? `Notifications, ${unread} unread` : 'Notifications'}
      style={({ pressed }) => [styles.button, pressed ? styles.pressed : null]}>
      <Bell size={18} color={theme.colors.primary} />
      {unread > 0 ? (
        <View style={styles.badge} pointerEvents="none">
          <Text style={styles.badgeText}>{unread > 9 ? '9+' : unread}</Text>
        </View>
      ) : null}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: {
    width: 36,
    height: 36,
    borderRadius: theme.radius.sm,
    backgroundColor: theme.colors.primarySoft,
    borderWidth: 1,
    borderColor: theme.colors.border,
    alignItems: 'center',
    justifyContent: 'center',
  },
  pressed: { opacity: 0.75 },
  badge: {
    position: 'absolute',
    top: -5,
    right: -5,
    minWidth: 17,
    height: 17,
    borderRadius: 9,
    backgroundColor: theme.colors.danger,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 3,
  },
  badgeText: {
    color: theme.colors.white,
    fontSize: 10,
    fontWeight: '700',
  },
});
