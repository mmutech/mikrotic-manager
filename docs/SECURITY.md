# Security Guide

## Authentication & Authorization
- All routes under `auth` middleware require authentication; `active` middleware ensures account is active
- RBAC via Spatie Permission with role-based permissions
- Policies enforce authorization on every sensitive action
- Super-admins bypass most permissions (except `viewCredentials` which is always denied)
- Router access requires explicit assignment in `router_user` pivot (defense in depth)

- Mobile API password updates require the current password, enforce the same 12-character mixed-case/number rule as the web app, clear any forced-change flag, revoke every other Sanctum token, and keep the current token signed in
- Password-reset requests always return the same neutral confirmation, whether or not the address exists, to prevent account enumeration
- The mobile API is rate limited to 120 requests per minute per client; login and password-reset handlers apply stricter per-account/per-IP limits
- Finance users can only verify or refund transactions on routers assigned to them; support users can only edit or delete customers reachable through their assigned routers

## Router Security
- **Credentials**: API passwords encrypted with Laravel `encrypted` cast, hidden from arrays/JSON, never displayed
- **Rotation**: Only credential rotation allowed; no readback mechanism exists
- **SSRF Protection**: `RouterHostPolicy` validates hosts resolve to approved CIDR ranges (configurable via `MIKROTIK_MANAGEMENT_NETWORKS`)
- **Port Restrictions**: Only ports 443, 8729 allowed by default; HTTP (80) disabled unless `ROUTER_ALLOW_HTTP=true`
- **TLS**: Verification enforced in production; can be disabled per-router only in non-production for lab certs
- **Router certificate generation**: Only administrators with `routers.manage` and router access can generate the self-signed HTTPS paste block. The private key is created in memory, returned only in that authenticated response, and never written to the database, audit log, or application logs. Audit entries record the certificate name, SANs, and SHA-256 fingerprint only. The block is a secret and must be pasted only into the target router.
- **Router Operations**: Health probes use read-only endpoints (`/rest/system/identity`, `/rest/system/resource`, `/rest/ip/hotspot/profile`). Registration/name changes write the configured name to `/rest/system/identity`. Authorized administrators can create a bridge, add explicitly selected Ethernet ports, and configure LAN addressing, DHCP, NAT, and firewall rules. These writes require RouterOS `write` permission, which grants broader configuration access than these operations alone. Bridge and network configuration require separate impact confirmations. The network firewall permits new management connections from supplied CIDRs, accepts established traffic, drops other WAN input, and drops new non-dstnat WAN forwarding. An incorrect management CIDR or WAN selection can interrupt connectivity; verify values and review read-back warnings before applying.

## Payments
- Paystack webhooks are verified with an HMAC-SHA512 signature over the raw body; requests are rejected when the webhook secret is unset
- A successful verification only marks a transaction paid when the gateway amount and currency match the transaction exactly; mismatches stay pending, are logged, and are flagged in transaction metadata for review
- Payment callbacks never reveal whether an arbitrary reference exists; signed-in users outside a purchase's router scope are sent through the same neutral response
- Public portal receipts and status endpoints use expiring signed URLs; they are bearer links and must not be shared publicly
- Public checkout is rate limited and only sells active plans mapped to an available (not disabled/archived) router
- The signed Paystack callback ignores only gateway-owned `reference`/`trxref` parameters and verifies only a transaction linked to the signed purchase
- Portal connect links accept only private/link-local hosts, the router's management host, or explicitly configured `PORTAL_ALLOWED_LOGIN_HOSTS`; voucher credentials are never auto-posted to an untrusted URL
- Revenue reporting counts only vouchers with an `active` lifecycle status, not merely provisioned vouchers

## Audit & Logging
- All sensitive actions logged via `AuditLogger` with redaction
- Sensitive keys (password, token, secret, key, etc.) automatically redacted
- Auth headers and credentials in strings scrubbed
- Router passwords never included in audit payloads
- API logs record endpoint/method/status/latency only, no request/response bodies
- Correlation IDs track requests across jobs
- Network configuration inputs and read-back reports are stored with tracked router jobs; they contain site IP/CIDR data and must be treated as operationally sensitive.

## Network Security
- Security headers middleware adds X-Content-Type-Options, X-Frame-Options, CSP-related headers, HSTS (on HTTPS)
- Correlation ID middleware for request tracing
- Trusted proxies configurable
- Host headers are validated against `APP_URL` plus any comma-separated `TRUSTED_HOSTS`; set `TRUSTED_HOSTS` when serving from LAN IPs or custom domains in production
- **Important**: DNS rebinding is a residual risk - production must restrict outbound traffic at network/firewall level

## Best Practices
- Use strong passwords (12+ chars, mixed case, numbers) for admin accounts
- Restrict `MIKROTIK_MANAGEMENT_NETWORKS` to private management/VPN ranges
- Run queue workers for health checks and jobs
- Monitor audit logs regularly
- Keep dependencies updated
- Use HTTPS in production
- Never commit `.env` files or credentials
