# NetPilot User Guide

This guide explains how to operate NetPilot day to day: account access, router setup, captive portal profile configuration, vouchers, subscriptions, reports, mobile app, and troubleshooting. It is written as a step-by-step operational guide.

For deployment and infrastructure, see [DEPLOYMENT.md](DEPLOYMENT.md). For router TLS/REST prerequisites, see [ROUTER_SETUP.md](ROUTER_SETUP.md). For security controls, see [SECURITY.md](SECURITY.md).

## 1. Roles and access

| Role | Typical responsibilities | Access notes |
|---|---|---|
| `super-admin` | Full system administration, router registration/configuration, subscriptions, users, settings | Full permissions; router credential readback still restricted |
| `network-admin` | Manage assigned routers, plans, vouchers, customers, operations | Gated by active router subscription; router access scoped by assignment |
| `sales-agent` | Sell/print vouchers, view assigned router voucher operations | Gated by active router subscription; no admin overview/report revenue endpoint |
| `support` | Support and read-oriented operational tasks | Not subscription-gated |
| `finance` | Financial/reporting related access where permitted | Not subscription-gated |
| `customer` | Role exists for record/account purposes | Guests can buy packages from the public captive-portal URL without signing in |

Operational pages require authentication, active account, and where applicable an active router subscription.

## 2. First-time system setup (administrator)

### 2.1 Install and configure

1. Copy environment file and generate app key:
   ```powershell
   cp .env.example .env
   php artisan key:generate
   ```
2. Configure `.env`:
   - `APP_URL`, `APP_ENV`, `APP_DEBUG`
   - Database credentials (`DB_*`)
   - Queue/cache/session drivers
   - `TRUSTED_HOSTS` for custom domains/LAN hosts
   - `MIKROTIK_MANAGEMENT_NETWORKS` for private router management CIDRs
   - `ROUTER_TLS_VERIFY=true` in production
   - Paystack keys/secrets if payments are used
   - `PORTAL_RECEIPT_LIFETIME_HOURS`, `PORTAL_CALLBACK_LIFETIME_HOURS`, and `PORTAL_ALLOWED_LOGIN_HOSTS` for public captive-portal purchases
3. Install dependencies and build assets:
   ```powershell
   composer install
   npm ci
   npm run build
   ```
4. Run migrations and seed roles/admin:
   ```powershell
   php artisan migrate --force
   php artisan db:seed --force
   ```
5. Start runtime services:
   ```powershell
   php artisan queue:work --tries=3 --timeout=90
   php artisan schedule:work   # local; use cron/scheduler in production
   ```

### 2.2 Verify baseline

- Login as seeded admin.
- Confirm `/dashboard` loads.
- Confirm queue worker processes jobs.
- Confirm scheduler is running for recurring health checks/reminders.

## 3. Account and authentication

### 3.1 Sign in

1. Open `/login`.
2. Enter email and password.
3. If account is inactive, contact an administrator; inactive accounts are signed out.

### 3.2 Password reset

1. Open `/forgot-password`.
2. Submit your email address.
3. The UI returns a neutral confirmation to avoid account enumeration.
4. If the account exists, use the received reset link at `/reset-password/{token}`.
5. Set a new password and sign in.

### 3.3 Notification preferences

1. Open **Account** / profile settings.
2. Toggle notifications on/off.
3. When enabled on mobile, register an Expo push token; disabling clears device tokens and stops account pushes/history delivery as implemented.

## 4. Router onboarding

Follow [ROUTER_SETUP.md](ROUTER_SETUP.md) for the full network/TLS/RouterOS prerequisites. Summary process:

### 4.1 Prepare RouterOS

1. Ensure RouterOS v7 is reachable from the Laravel queue worker.
2. Enable `www-ssl` and install a certificate whose SAN matches the router host. The router detail page's **Router HTTPS certificate** card can generate a self-signed certificate and copy the RouterOS commands (RouterOS 7.16+); use the CA process in [ROUTER_SETUP.md](ROUTER_SETUP.md) for a trusted production certificate.
3. Create a dedicated RouterOS API user with required policies.
4. Restrict management access by firewall/source IP where possible.
5. Confirm REST endpoint from app server:
   ```powershell
   curl.exe --cacert C:\certs\mmutech-router-ca.crt --user mmutech-api https://router.example.internal/rest/system/identity
   ```

### 4.2 Register router in NetPilot

1. Go to **Routers > Register router**.
2. Enter name, site/location, host, REST port, API username/password, TLS verification, monitoring.
3. Save. Password is encrypted at rest and not displayed.
4. NetPilot queues identity sync and connection test.
5. Start/check queue worker if job remains queued.

### 4.3 Verify router

1. Open router detail page.
2. Confirm status/identity/RouterOS version/resource metrics update.
3. Use **Test connection** for an immediate probe.
4. Review **Router jobs** for failures; fix connectivity/TLS/credentials and retry.

## 5. Router network configuration

All router-changing operations should be reviewed before applying. Use read-back verification reports after jobs complete.

### 5.1 LAN bridge

1. Open router detail page.
2. Discover Ethernet interfaces.
3. Select intended LAN ports only; review WAN/management warning.
4. Queue bridge configuration.
5. Check job result and verification.

### 5.2 DHCP, NAT, and firewall

1. Discover interfaces and select unbridged WAN interface with upstream IPv4/default route.
2. Enter LAN gateway/prefix, DHCP pool, DNS servers, management source CIDRs.
3. Include the app server's actual source CIDR in management CIDRs.
4. Confirm warnings (existing firewall/NAT ordering, WAN input drop impact).
5. Queue configuration.
6. Review read-back verification. **Verify configuration** reads RouterOS state; it does not test Internet connectivity.

### 5.3 HotSpot server setup

1. Discover HotSpot settings.
2. Select interface, profile, address pool, and server name as required.
3. Confirm and queue HotSpot server configuration.
4. Review latest HotSpot verification report.

### 5.4 Captive portal profile (DNS name/login methods)

This configures the selected RouterOS HotSpot server profile used by the captive portal.

1. Open the router detail page and run **Discover router settings**.
2. In **Captive portal profile**:
   - **Server profile**: select the HotSpot server profile (e.g. `default`).
   - **DNS name**: optional hostname clients see for the portal, e.g. `portal.example.net`. Leave blank to clear.
   - **Login methods**: select at least one method. Supported: `cookie`, `http-chap`, `http-pap`, `https`, `mac-cookie`. Include at least one HTTP/HTTPS/MAC-cookie method.
   - **Cookie lifetime**: RouterOS duration, e.g. `3650d 00:00:00`. Used when `cookie` login is enabled.
3. Optional: click **Generate terminal commands** to copy RouterOS commands for manual application. Generating commands does not change the router.
4. Click **Queue captive portal profile** and confirm the impact dialog.
5. Wait for the `configure_hotspot_server_profile` job to complete.
6. Review **Latest captive portal profile verification**. A failed check means the requested value was not read back as expected; inspect the job error/message and router state before retrying.

Safety notes:
- This changes HotSpot server profile login behavior on the router.
- It does not modify voucher user profiles or plan mappings.
- Read-back verification is required before considering the change complete.

### 5.5 Captive portal HTML files

On the router detail page, use **Captive portal HTML files** to edit the local
`login.html`, `alogin.html`, `logout.html`, and `status.html` templates. **Save
template** updates the shared application copy. **Push to router** uploads the
selected editor content to that router's `hotspot/` directory and reads it back
to verify the upload. Only these four portal filenames can be pushed, and each
file is limited to 61,439 bytes. When pushing `login.html`, the app fills its
purchase link with `http://netpilot.com.ng/portal/` and that router's public ID.

### 5.6 Guest plan and checkout access

On the router detail page, use **Enable guest access** to allow HotSpot guests
to browse `netpilot.com.ng` and Paystack's hosted checkout at
`checkout.paystack.com` before signing in. The router allows only TCP ports 80
and 443 for these hosts; this does not provide general internet access. Existing
rules are preserved. If an active rule may block one of these destinations,
the app stops and reports the conflict for review rather than changing it. Add
other checkout hostnames in **Additional domains**, separated by commas or
entered one per line (up to 20). Enter hostnames only, without `https://`, paths,
wildcards, or IP addresses.

## 6. Plans and vouchers

### 6.1 Create plans

1. Open **Plans**.
2. Create a plan with router, name, hotspot profile, price/currency, data/time/validity settings, and active state.
3. Plans are router-scoped; users only see plans they are authorized for.

### 6.2 Generate vouchers

1. Open **Vouchers**.
2. Select router, plan, quantity, and activation/validity policy as applicable.
3. Generate vouchers. Generated vouchers start as **Pending** until provisioned.

### 6.3 Voucher lifecycle

| Status | Meaning |
|---|---|
| Pending | Generated, not yet provisioned on RouterOS |
| Available | Provisioned on RouterOS, not yet consumed/first used |
| Active | First customer use detected / in active use window |
| Exhausted | Allowance consumed |
| Expired | Validity ended; expired wins over other states |
| Voided | Manually voided |

Voucher lists default to **Pending & Available**. API lifecycle filter accepts comma-separated values, e.g. `?lifecycle=pending,available`.

### 6.4 Provisioning and sync

1. Queue voucher provisioning from the UI or API flow.
2. Ensure queue worker is running.
3. Voucher sync/provision jobs update RouterOS and local lifecycle.
4. Temporary disconnect does not make a voucher Exhausted/Expired; actual usage/validity rules apply.

### 6.5 Printing

1. Open a provisioned, usable voucher.
2. Web: use browser print dialog.
3. Mobile: native Bluetooth printing requires a development build and paired printer; Expo Go cannot use native Bluetooth printing.

## 7. Subscriptions and payments

### 7.1 Subscription gating

- `network-admin` and `sales-agent` operational routes are gated by active router subscription.
- Subscribers without active subscription can still access subscription/account security pages.
- Router-scoped subscriptions apply per router.

### 7.2 Request/renew subscription

1. Open **Subscription**.
2. Select router and plan/term (monthly/yearly as configured).
3. Submit request. Renewal window rules may apply.
4. Pay via Paystack when configured, or wait for super-admin approval depending on flow.

### 7.3 Paystack verification

- Callback/webhook verification checks gateway status and validates amount/currency against the local transaction.
- Amount/currency mismatch leaves transaction pending and logs a verification error.
- Successful verified payments activate/fulfill according to transaction type.

### 7.4 Public captive-portal package purchases

Visitors can buy a plan from the public portal without an account. The portal lists only active, router-scoped plans that have a RouterOS HotSpot profile mapping.

1. Configure the router, plan, and mapping:
   - The router must not be `disabled` or `archived`.
   - The plan must be active and belong to that router.
   - The plan must have a HotSpot profile mapping for that router.
2. Enable Paystack and set `PAYSTACK_PUBLIC_KEY`, `PAYSTACK_SECRET_KEY`, and `PAYSTACK_WEBHOOK_SECRET`.
3. Set `APP_URL` to the public HTTPS URL of NetPilot. On the router detail page, use **Enable guest access** to allow the portal and hosted checkout before HotSpot login.
4. Configure the captive portal login page:
   - In the router detail page, use **Captive portal HTML files**, select `login.html`, and click **Push to router**.
   - The app fills in that router's public ID; the purchase link uses `http://netpilot.com.ng/portal/`.
   - If the hotspot login host is not a private/link-local address or the router's management host, add it to `PORTAL_ALLOWED_LOGIN_HOSTS`.
5. Buyer flow:
   - The visitor selects a package and enters name, email, optional phone, and quantity.
   - NetPilot creates a `pending_payment` purchase and a pending Paystack transaction, then redirects to Paystack.
   - After payment, Paystack returns to a signed public callback. The callback verifies the gateway amount/currency, marks the purchase paid, generates the voucher(s), and queues provisioning.
   - The signed receipt page shows every voucher code/password, provisioning state, and a **Connect to Wi-Fi** link when the login URL is trusted.
6. Failure flow:
   - An abandoned or failed payment marks the transaction abandoned/failed and the purchase cancelled/failed.
   - No vouchers are generated for a failed payment.
   - The buyer can return to the portal and try again. The failed purchase remains visible for staff review.
7. Provisioning:
   - A paid purchase is `fulfilled` once vouchers are generated, but vouchers are only usable after the `ProvisionVoucherJob` succeeds.
   - The receipt page refreshes automatically while provisioning. If provisioning fails, the receipt shows `provisioning_failed` and the purchase reference for support.
8. Support checks:
   - Use the purchase reference shown on the receipt to find the purchase in **Purchases**.
   - Check the Paystack transaction, purchase metadata (`payment_failure_reason`, `fulfillment_error`), voucher provisioning error, and queue worker health.

Signed receipt and status links are bearer links. Do not post them publicly; they expire after `PORTAL_RECEIPT_LIFETIME_HOURS` (24 hours by default). The callback signature is valid for `PORTAL_CALLBACK_LIFETIME_HOURS` (2 hours by default).

## 8. Reports and dashboard

- Admin dashboard shows router/voucher/revenue overview for authorized scope.
- Revenue counts only vouchers with `lifecycle_status = active`.
- Sales-agent home uses voucher stats endpoint and does not call admin overview.
- Mobile Home is an operational dashboard: hero/status, KPIs, quick actions, and subscription card.

## 9. Mobile app operations

### 9.1 Run mobile app

```powershell
cd mobile
npm install
npm run start
```

Set API base URL in `mobile/.env` (`EXPO_PUBLIC_API_URL`). Android emulator uses `http://10.0.2.2:8000/api/v1`.

### 9.2 Mobile checks

- Login as `admin@mmutech.com`, `network@mmutech.com`, or `sales@mmutech.com` (seeded demo password `password`, if seeded).
- Pull to refresh on list/home screens.
- Verify vouchers default to Pending & Available.
- Verify revenue labels indicate active vouchers.
- Native push/Bluetooth printing require EAS dev build and real device.

## 10. Troubleshooting

| Symptom | Checks | Action |
|---|---|---|
| Router job stuck queued | Queue worker running? failed jobs? | Run/restart `queue:work`; inspect router job error and `storage/logs/laravel.log` |
| Router offline/auth/TLS failure | Host allowlist, DNS/private IP, cert SAN/CA, credentials, port | Follow [ROUTER_SETUP.md](ROUTER_SETUP.md) troubleshooting |
| Captive portal profile failed | Job verification message, profile exists, RouterOS permissions | Re-discover settings, confirm profile name/methods/cookie lifetime, retry; use generated terminal commands for manual check |
| Voucher not provisioned | Job status, router reachability, plan/profile mapping | Check router jobs and voucher provisioning errors; retry after fixing router |
| Payment verified but not fulfilled | Amount/currency mismatch, webhook/callback logs, transaction status | Check `paystack.verify.payment_mismatch` logs and transaction metadata; verify Paystack keys/secrets |
| Public portal link not shown | Placeholder values not replaced, router disabled/archived, no active mapped plans | Edit `public/hotspot/login.html`, confirm router status/plan mapping, re-upload the page |
| Portal callback returns 403 | Signed callback expired or signature parameters were altered | Check `PORTAL_CALLBACK_LIFETIME_HOURS`, `APP_URL`, trusted hosts/proxy config, and callback logs |
| Receipt shows `provisioning_failed` | Router unreachable, HotSpot profile missing, voucher job failure | Check queue worker, router job/voucher provisioning error, then retry provisioning |
| Connect button missing after payment | HotSpot login URL was rejected by `PORTAL_ALLOWED_LOGIN_HOSTS` or not passed from the login page | Add the host to `PORTAL_ALLOWED_LOGIN_HOSTS`; otherwise the voucher still works when entered manually |
| User cannot access operational page | Role, active account, router assignment, subscription | Check role/permissions, subscription status for router, account status |

## 11. Safe change checklist

Before applying router/network changes:

- [ ] Confirm target router and site.
- [ ] Confirm queue worker is healthy.
- [ ] Review impact warning in UI.
- [ ] Use discovery/read-back before and after change.
- [ ] Save generated terminal commands if manual rollback may be needed.
- [ ] Record job ID and verification outcome.

After change:

- [ ] Job succeeded.
- [ ] Read-back verification passed.
- [ ] Router connectivity still healthy.
- [ ] End-user captive portal/voucher flow smoke tested where applicable.
