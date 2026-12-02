# NetPilot

Intelligent network management

NetPilot is a Laravel application for managing MikroTik RouterOS 7 routers, hotspot plans, vouchers, subscriptions, and operational reporting. It includes a web app (Livewire/Blade), a versioned API (`/api/v1`), and an Expo mobile app for field operations.

## Core capabilities

- **Router management**: register RouterOS routers, test connectivity, monitor health, and run queued configuration jobs with read-back verification.
- **Router configuration**: LAN bridge, DHCP/NAT/firewall, HotSpot server, and captive portal HotSpot server profile settings (DNS name, login methods, cookie lifetime).
- **Voucher operations**: generate, provision, sync, print, and track voucher lifecycle (`Pending`, `Available`, `Active`, `Exhausted`, `Expired`, `Voided`).
- **Plans and subscriptions**: router-scoped plans, subscription requests/payments/approvals, and role-based operational gating.
- **Public captive-portal purchases**: guests can buy active, mapped plans through a router-scoped public portal, pay via Paystack, and receive a signed receipt with auto-generated vouchers and a validated HotSpot return link.
- **Reporting**: admin overview and voucher/revenue reporting; revenue counts active vouchers.
- **Security**: RBAC, policies, encrypted router credentials, audit logging, host allowlisting, Paystack verification checks, and API hardening.
- **Mobile app**: Expo app for admin/network-admin/sales-agent workflows, including home dashboard, vouchers, routers, and account flows.

## Tech stack

- **Backend**: Laravel 12, PHP 8.2+ (tested on 8.5), MySQL, queues/cache/sessions (database locally; Redis recommended in production)
- **Frontend**: Livewire 4, Blade, Tailwind CSS v4
- **Router integration**: RouterOS REST API via Laravel services/jobs
- **Auth/RBAC**: Laravel auth + Sanctum API tokens + Spatie Permission
- **Payments**: Paystack
- **Mobile**: Expo / React Native

## Documentation

Start here:

- [User Guide](docs/USER_GUIDE.md) — step-by-step operational processes.
- [RouterOS Router Setup](docs/ROUTER_SETUP.md) — router prerequisites, registration, TLS, and troubleshooting.
- [Deployment Guide](docs/DEPLOYMENT.md) — production setup checklist.
- [Runbook](docs/RUNBOOK.md) — daily operations and incident handling.
- [Architecture](docs/ARCHITECTURE.md) — system structure and components.
- [Process Flows & Test Cases](docs/PROCESS_FLOWS_AND_TEST_CASES.md) — flow diagrams and regression checklist.
- [Security](docs/SECURITY.md) — security controls and reporting.
- [Push Notifications](docs/PUSH_NOTIFICATIONS.md) — Expo/mobile notification setup.
- [Limitations](docs/LIMITATIONS.md) — known gaps and constraints.
- [ERD](docs/ERD.md) — data model reference.

## Quick start (local)

### Prerequisites

- PHP 8.2+
- Composer
- Node.js + npm
- MySQL 8+/9+

### Setup

```powershell
cp .env.example .env
php artisan key:generate
composer install
npm ci
php artisan migrate --seed
npm run build
```

### Run

```powershell
php artisan serve
php artisan queue:work --tries=3 --timeout=90
php artisan schedule:work
```

For Vite dev assets during UI work:

```powershell
npm run dev
```

## Mobile app

```powershell
cd mobile
npm install
npm run start
```

Configure `mobile/.env` with `EXPO_PUBLIC_API_URL`. For Android emulator, use `http://10.0.2.2:8000/api/v1`.

## Testing

Run the full Laravel test suite:

```powershell
php artisan test --compact
```

If your local `.env.testing`/`phpunit.xml` points at a different DB, use the local test DB override used in this workspace:

```powershell
$env:DB_HOST='127.0.0.1'; $env:DB_PORT='3306'; $env:DB_DATABASE='mmutech_test'; $env:DB_USERNAME='root'; $env:DB_PASSWORD='root'; php artisan test --compact
```

## Operational notes

- Router-changing actions are queued and should be verified by read-back reports.
- Captive portal profile configuration supports DNS name, login methods, and cookie lifetime on RouterOS HotSpot server profiles.
- Public portal checkout creates a customer/purchase and returns a signed receipt; configure `PORTAL_*` values and replace the portal placeholders in `public/hotspot/login.html` before uploading it to a router.
- Voucher revenue metrics count active vouchers only.
- Do not commit secrets or `.env` files.

## License

Proprietary/internal unless otherwise specified by repository ownership. Third-party framework components retain their upstream licenses.
