import { useRouter } from 'expo-router';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import { useEffect } from 'react';

import { useAuth } from '@/src/auth/AuthContext';
import { theme } from '@/src/theme';

export default function Index() {
  const router = useRouter();
  const { user, loading, isAuthenticated } = useAuth();

  useEffect(() => {
    if (loading) return;

    if (!isAuthenticated) {
      router.replace('/login');
      return;
    }

    router.replace(user?.must_change_password ? '/change-password' : '/(tabs)');
  }, [isAuthenticated, loading, router, user?.must_change_password]);

  return (
    <View style={styles.container}>
      <ActivityIndicator color={theme.colors.primary} size="large" />
      <Text style={styles.text}>Opening NetVouch…</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 14, backgroundColor: theme.colors.background },
  text: { color: theme.colors.muted, fontSize: 13 },
});
