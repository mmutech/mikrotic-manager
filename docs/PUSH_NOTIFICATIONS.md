# Push notifications

NetPilot sends push alerts from the Laravel API through Expo's push service.
Each alert is also stored in Laravel's database notifications table so the app
has a durable in-app history with unread state. The mobile app registers a
device token after sign-in and removes it on sign-out or account deactivation.

## Events

| Event | Recipients | Screen opened on tap |
| --- | --- | --- |
| Subscription renewal requested | Super-admins | Subscription requests |
| Subscription activated, ended, or rejected | Requesting user | Subscription |
| Subscription expiring soon (daily) | Requesting user | Subscription |
| Voucher provisioned, revoked, or failed | Acting user | Vouchers |
| Router offline or recovered | Assigned users and super-admins | Router status |

Router alerts are sent only when the status actually changes, so repeated health
checks do not flood devices. Renewal reminders run once per day at
`MMUTECH_SUBSCRIPTION_REMINDER_TIME` (default `08:00`) while a subscription is
inside its final `MMUTECH_SUBSCRIPTION_RENEWAL_WINDOW_DAYS` (default `7`) days.
A metadata marker prevents duplicate sends if the scheduler retries on the same
day.

## Backend setup

1. Run migrations (`php artisan migrate`). This creates the `push_tokens` table and the `users.notifications_enabled` preference column.
2. Add the following to the API `.env`:

   ```dotenv
   EXPO_PUSH_API_URL=https://exp.host/--/api/v2/push
   EXPO_ACCESS_TOKEN=
   ```

   `EXPO_ACCESS_TOKEN` is optional locally but should be set in production. Expo
   rejects requests without it once the project is secured.
3. A queue worker must be running; delivery is dispatched through
   `SendPushNotificationJob`. Delivery failures are logged and never fail the
   originating request or voucher job.
4. Keep the Laravel scheduler running (`* * * * * ... artisan schedule:run`) so
   the daily `SendSubscriptionRenewalRemindersJob` can enqueue reminders.

## Mobile setup

1. Configure push credentials in EAS (`npx eas credentials`) for iOS (APNs key)
   and Android (FCM V1 service account).
2. Ensure `extra.eas.projectId` is present in `mobile/app.config.js` output,
   either committed in `app.json` or supplied through `EXPO_PUBLIC_EAS_PROJECT_ID`.
3. Build a development build once with `npm run build:dev`. Adding
   `expo-notifications` changes the native fingerprint, so Expo Go and older
   builds cannot receive pushes. Later JS/asset changes can still go out through
   `npm run update:dev`.
4. Sign in and open **Account → Notifications** to enable or disable alerts.
   The toggle is persisted on the device and on the user record, so web and
   mobile stay in sync. iOS and Android prompt for permission on first
   registration. Turning alerts off removes this device token and stops queued
   in-app notifications for that account.
5. The bell on the home header opens **Notifications**. Tapping an item marks it
   read and opens its related screen.

## Web app

The web layout has the same notification bell with an unread badge. The
**Notifications** page supports All/Unread filters, per-item mark-read, and
mark-all-read. **Account → Security settings** contains the alerts toggle and a
link to that history. Browsers do not register Expo push tokens, but they use
the same account preference for in-app notifications.

## API

- `POST /api/v1/push-tokens` — `{ token, platform?, device_name? }`
- `DELETE /api/v1/push-tokens` — `{ token }`
- `GET /api/v1/notifications` — paginated history (`per_page`, max 50)
- `GET /api/v1/notifications/unread-count` — `{ count }`
- `PUT /api/v1/notifications/preferences` — `{ enabled }`
- `POST /api/v1/notifications/{id}/read` — mark one as read
- `POST /api/v1/notifications/read-all` — mark all as read

These endpoints require an active Sanctum user but intentionally sit outside the
subscription gate so subscription decisions can still reach an expired
administrator.
