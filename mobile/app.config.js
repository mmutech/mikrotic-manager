const appJson = require('./app.json').expo;

const updateUrl = process.env.EXPO_PUBLIC_UPDATE_URL || appJson.updates?.url || 'https://u.expo.dev/8695da7e-1f00-406b-ad00-912d0e0087b4';
const projectId = process.env.EXPO_PUBLIC_EAS_PROJECT_ID || appJson.extra?.eas?.projectId || null;
const canUpdate = Boolean(updateUrl && projectId);

module.exports = () => ({
  ...appJson,
  runtimeVersion: appJson.runtimeVersion ?? { policy: 'fingerprint' },
  updates: {
    ...appJson.updates,
    enabled: canUpdate,
    checkAutomatically: appJson.updates?.checkAutomatically ?? 'ON_LOAD',
    fallbackToCacheTimeout: appJson.updates?.fallbackToCacheTimeout ?? 3000,
    ...(updateUrl ? { url: updateUrl } : {}),
  },
  extra: {
    ...appJson.extra,
    eas: {
      ...appJson.extra?.eas,
      ...(projectId ? { projectId } : {}),
    },
  },
});
