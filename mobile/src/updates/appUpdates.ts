import * as Updates from 'expo-updates';

export type AppUpdateResult = 'current' | 'downloaded' | 'unavailable';

export function appUpdatesEnabled(): boolean {
  return Updates.isEnabled;
}

export async function checkForAppUpdate(): Promise<AppUpdateResult> {
  if (!Updates.isEnabled) return 'unavailable';

  const check = await Updates.checkForUpdateAsync();

  if (!check.isAvailable) return 'current';

  const fetched = await Updates.fetchUpdateAsync();

  return fetched.isNew ? 'downloaded' : 'current';
}

export async function reloadForAppUpdate(): Promise<void> {
  if (!Updates.isEnabled) return;

  await Updates.reloadAsync();
}
