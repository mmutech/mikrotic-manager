# Limitations & Known Issues

## Current Feature Gaps
- **Guest purchase portal**: A public, router-scoped package purchase flow exists for captive-portal visitors. It creates/finds a customer by email, pays through Paystack, and shows a signed voucher receipt. There is still no authenticated customer account area, voucher self-service history, or automatic RouterOS credential auto-login; the receipt links back to the HotSpot login page and the visitor enters the voucher code.
- **Portal deployment**: HotSpot HTML files can be edited in the router detail page and pushed to RouterOS; pushing `login.html` inserts that router's public ID in the purchase link. The **Enable guest access** control configures and verifies pre-authentication access to `netpilot.com.ng`, `checkout.paystack.com`, and up to 20 additional administrator-specified domains on TCP ports 80 and 443.
- **Notifications**: Mobile push notifications are implemented through Expo (subscription decisions, voucher job results, and router status changes). Email/SMS delivery is still not implemented, and the `notifications` table remains unused for those channels.
- **Refunds**: `transactions.refund` permission exists; no refund workflow is implemented. Refunds must be handled directly in Paystack.
- **Paystack Recurrence**: Renewal requests can be paid through Paystack and activate automatically, but there is no recurring card mandate or automatic renewal at expiry.
- **Reports Export**: Reports render on-screen with scoped metrics; CSV/PDF export is not implemented.
- **Voucher Printing**: Web printing uses the browser print dialog; native printing requires a development build and a paired Bluetooth printer.
- **Router Sessions**: `sessions.view`/`sessions.disconnect` permissions exist; live hotspot session management UI is not implemented.
- **Router certificate installation**: NetPilot can generate a self-signed router certificate and the RouterOS paste block, but it does not install the certificate through the REST API. An administrator must paste the block into RouterOS, and RouterOS 7.16+ is required. Generated certificates are self-signed, so browsers warn until a publicly trusted certificate is installed with the CA process in `ROUTER_SETUP.md`.

## Subscription Model Limitations
- `network-admin` and `sales-agent` roles are gated by subscriptions. Super-admin, support, finance, and customer roles are not gated.
- A subscriber without an active subscription can still reach subscription and account security pages; operational routes redirect to `/subscription`.
- Renewal requests and payment are router-specific. A user can have one router active while renewing another; pending requests never block a different router.
- Renewal opens within 7 days of expiry (`MMUTECH_SUBSCRIPTION_RENEWAL_WINDOW_DAYS`); earlier active subscriptions cannot be renewed.
- A daily scheduler job sends one push/in-app reminder per expiring subscription during that window (`MMUTECH_SUBSCRIPTION_REMINDER_TIME`, default `08:00`), respecting the account notification preference.
- Renewals can be paid through Paystack (automatic activation) or approved manually by a super-admin.
- Activating while a router's subscription is still valid extends from that router's expiry. Other routers are unaffected.
- Manual activation and deactivation require a router, and the API rejects router-less activation/deactivation requests.
- Operational API middleware verifies the subscription for the router named by the route, query string, or request body; an active subscription for a different router is rejected.
- Null-router subscriptions are grandfathered only when `metadata.legacy_global` was set by the router-specific migration. New subscriptions always have a router, and a router deletion cascades its subscriptions instead of converting them to global coverage.
- MySQL enforces at most one active subscription per `(user_id, router_id)` with a generated unique key; application code also locks the user row before replacing a subscription.

## Technical Limitations
- **DNS Rebinding**: `RouterHostPolicy` validates at request time but DNS can change between validation and connection. Production must enforce egress filtering at network layer.
- **HTTP Port 80**: Disabled by default for security. Only enable with explicit `ROUTER_ALLOW_HTTP=true` and understanding of risks.
- **Single Connection**: Each probe creates a new connection; no connection pooling.
- **Queue Dependency**: Health monitoring, provisioning, and revocation require queue workers running.
- **RouterOS Variance**: Hotspot user provisioning depends on RouterOS 7 API behavior. Standalone user profiles can be created on a router, but voucher assignment remains tied to the existing plan profile and is not changed by profile creation.
- **Test Coverage**: Feature tests cover policies, auth, router access, plan/router scoping, provisioning jobs, subscriptions, and payment flows. Broader end-to-end/UI coverage is still needed.

## Security Considerations
- **Password Storage**: Router passwords encrypted but if APP_KEY is compromised, they can be decrypted.
- **Super-Admin Powers**: Super-admins have broad access (except credential readback).
- **Audit Log Integrity**: Audit logs stored in database; consider write-only storage for high security.
- **API Rate Limiting**: Basic rate limiting on login/password reset; may need adjustment.
- **Webhook Verification**: Paystack webhooks verify HMAC-SHA512 using `PAYSTACK_WEBHOOK_SECRET` (falling back to the secret key). If no secret is configured, verification is skipped — configure it in production.

## Browser Support
- Modern browsers with ES6 support
- Tested with current Chrome/Firefox/Edge

## Recommendations for Production
1. Implement network-level egress filtering to router management IPs
2. Use Redis for queues/cache/sessions
3. Configure `PAYSTACK_WEBHOOK_SECRET` and restrict webhook source IPs where supported
4. Set up monitoring/alerting and log aggregation
5. Add email/SMS notification delivery, customer account history, and portal auto-login where router authentication method supports it
6. Regular security audits, database backups, and WAF protection
7. Implement 2FA for admin accounts (future enhancement)
