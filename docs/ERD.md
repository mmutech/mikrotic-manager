# ERD Overview

## Core Entities

### Users & RBAC
- `users`: name, email, phone, password (hashed), status, last_login_at, password_changed_at, must_change_password, soft deletes
- `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` (Spatie Permission)
- `customers`: user profile for customer portal

### Routers
- `routers`: public_id (ULID), name, location, site, host, rest_port, api_username, api_password (encrypted), tls_verify, status, monitoring_enabled, health metrics, metadata, created_by, soft deletes
- `router_user`: pivot for explicit access (granted_by, timestamps)
- `router_health_checks`: historical health probe results
- `router_jobs`: queued operations with status, attempts, correlation_id
- `api_logs`: read-only API call telemetry (redacted)

### Plans & Purchases
- `plans`: data bundle plans (belongs to router via nullable `router_id`, auto-generated `code`)
- `router_plan_profiles`: mapping between routers and hotspot profiles
- `purchases`: customer purchases
- `vouchers`: generated vouchers with lifecycle and provisioning status (separate)
- `voucher_usage`: usage tracking
- `transactions`: payment transactions; `subscription_id` links a Paystack checkout to a subscription renewal request
- `payment_webhook_events`: Paystack webhooks

### Billing
- `subscriptions`: user_id, router_id (the router this subscription covers; null is a grandfathered legacy global subscription only when `metadata.legacy_global` is true), active_router_key (unique key for at most one active subscription per user and router), type (monthly/yearly plan), status (pending/active/expired/approved/rejected), starts_at, expires_at, price/amount snapshot, currency, metadata — required for `network-admin` and `sales-agent` access to their routers. Web renewal requests redirect to a Paystack checkout; a verified payment activates the request automatically. The legacy `plan` column mirrors `type`; prices are admin-managed per type in `settings` (`subscription.price.monthly`, `subscription.price.yearly`)

### System
- `audit_logs`: immutable audit trail
- `settings`: application settings
- `notifications`: notifications
- `hotspot_sessions`: active hotspot sessions (separate from Laravel sessions)
- `cache`, `jobs`, `sessions`: framework tables

## Key Relationships
- User has many Customers, belongs to many Routers, has many Subscriptions
- Plan belongs to a Router (nullable); a Router has many Plans
- Router belongs to many Users, has many Vouchers/Purchases/Sessions/Jobs/HealthChecks/ApiLogs
- Voucher belongs to Router and Plan, has usage records
- Purchase belongs to User/Customer/Plan/Router/Transaction
- AuditLog is polymorphic (actor, auditable)

## Status Enums
- UserStatus: Active, Inactive
- RouterStatus: Pending, Online, Offline, Disabled, Error, Archived
- ProvisioningStatus: Pending, Queued, Provisioning, Provisioned, Failed, RevocationFailed, Disabling, Disabled, Removing, Removed
- VoucherLifecycleStatus: Pending (generated, not provisioned), Available (provisioned, not yet used), Active, Exhausted, Expired, Revoked (plus legacy Suspended)
- VoucherConnectionStatus: Connected, Disconnected, Unknown (live RouterOS read; not persisted as lifecycle)
- RouterJobStatus: Queued, Running, Succeeded, Failed, Retrying, Cancelled
- HealthCheckStatus: Online, Offline, AuthenticationFailed, TlsError, Timeout, Error
- RouterErrorCategory: Dns, Timeout, ConnectionRefused, Tls, Authentication, Authorization, Http, InvalidResponse, Configuration, Unknown
