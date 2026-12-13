# Process Flows and Test Cases

This document describes the core flows currently implemented in NetPilot and a focused regression-test set for them. The diagrams reflect the code paths in this repository; they do not imply that missing integrations are already available.

## 1. Authentication and access

```mermaid
flowchart TD
    A[Visitor requests a page] --> B{Guest or authenticated route?}
    B -->|Guest route| C[Login / password recovery]
    B -->|Authenticated route| D{Authenticated?}
    D -->|No| E[Redirect to login]
    D -->|Yes| F{Account active?}
    F -->|No| G[Log out, invalidate session, redirect to login]
    F -->|Yes| H{Subscription gate applies?}
    H -->|No| I[Render page; component policies still authorize actions]
    H -->|Yes| J{Has active subscription?}
    J -->|No| K[Redirect to subscription page]
    J -->|Yes| I
```

Operational pages use authentication, active-account, and subscription middleware. The subscription page and account-password page remain available to authenticated, active users. Component mount/action policies provide a second authorization check.

## 2. Router registration and health checks

```mermaid
flowchart TD
    A[Authorized user submits router details] --> B[Normalize input]
    B --> C{Host allowed, port approved, endpoint unique?}
    C -->|No| D[Return validation error]
    C -->|Yes| E[Save router in pending or disabled state]
    E --> F[Grant creator router access]
    F --> G[Write audit event]
    G --> H[Queue RouterOS identity sync]
    H --> I[Write registered name to System Identity]
    G --> J{Manual test or scheduled sync?}
    J -->|Manual| K[Create router job and dispatch test]
    J -->|Scheduled| L[Select monitored routers; skip pending tests]
    L --> K
    K --> M[Queue worker performs read-only probe]
    M --> N{Probe result}
    N -->|Success| O[Update router health; save online check]
    N -->|Failure| P[Categorize failure; update router; save failed check]
    O --> Q[Set router job succeeded]
    P --> R[Set router job failed]
    O --> S[Record API/audit data as applicable]
    P --> S
```

A successful probe resets consecutive failures and stores observed router details. A failed probe marks an enabled router offline or error depending on its category; disabled and archived routers retain their status. Router name changes also queue an identity sync. Scheduled checks process monitored routers in batches and avoid creating a second pending connection test.

Bridge configuration is a separate, administrator-triggered flow: discover the current Ethernet interfaces, select the intended LAN ports, explicitly confirm the management-connectivity warning, and queue a job. The worker re-reads current interfaces and bridge membership, creates the named bridge only if needed, rejects ports assigned to another bridge, and adds only the selected ports. It does not configure addressing or DHCP.

LAN network configuration is another tracked flow. Administrators select a discovered, unbridged WAN interface and provide the LAN address/prefix, DHCP pool, upstream DNS servers, and management source CIDRs; the UI has no implicit network defaults. After explicit impact confirmation, the worker preflights resource conflicts, applies managed DHCP/NAT/firewall resources idempotently, and saves a RouterOS read-back report. A separate verify job only reads saved configuration state. Reports distinguish mismatches from warnings, including existing rule precedence, shadowed WAN ACCEPT rules, and missing WAN addressing/default routes.

## 3. Voucher generation, provisioning, and revocation

```mermaid
flowchart TD
    A[Authorized user opens voucher generation] --> B[Select accessible router and active plan]
    B --> C{Plan belongs to selected router?}
    C -->|No| D[Reject request]
    C -->|Yes| E{Quantity 1-100 and prefix valid?}
    E -->|No| D
    E -->|Yes| F[Create voucher records with pending statuses]
    F --> G[Audit generated count]
    G --> H[Voucher detail: user requests provisioning]
    H --> I[Authorize and dispatch provision job]
    I --> J[Queue worker adds hotspot user and plan limits]
    J --> K{Router operation succeeds?}
    K -->|Yes| K2{RouterOS read-back confirms an enabled user?}
    K2 -->|Yes| L[Mark provisioned; activation policy decides first-use state]
    K2 -->|No| M[Record verification failure; mark provisioning failed; retry job]
    K -->|No| M
    L --> N[Audit result]
    M --> N
    N --> O[Authorized user requests revocation]
    O --> P[Authorize and dispatch revoke job]
    P --> Q[Queue worker removes hotspot user]
    Q --> R{Router operation succeeds?}
    R -->|Yes| S[Mark removed and lifecycle revoked]
    R -->|No| T[Record failure and retry job]
```

Voucher lifecycle and provisioning status are separate but start together: generated vouchers are `Pending` until provisioning succeeds, then become `Available`. A failed provisioning attempt returns the voucher to `Pending`. Voucher list screens default to showing `Pending` and `Available` vouchers; the lifecycle filter also accepts comma-separated values through the API. Generation snapshots the plan's validity length, validity start, activation policy, and expiry policy so later plan edits cannot change an issued voucher. Verified purchases generate vouchers through the same generation service and queue provisioning through an idempotent fulfilment service; duplicate callbacks never duplicate vouchers.

Revenue is calculated from vouchers whose lifecycle is `Active` only. It sums the price snapshotted on each voucher's plan and is scoped to the routers visible to the requesting user; `Available`, `Pending`, `Expired`, `Exhausted`, and `Revoked` vouchers do not contribute.

The validity sync reads active RouterOS sessions and writes durable session and usage samples before marking first use. An `auto` activation voucher becomes `Active` on first use; a `manual` activation voucher records first use but waits for explicit activation. Expiry starts from the snapshot for `purchase` validity, from first use for `first_use` validity, and from activation for `activation` validity; `rolling` validity sets no fixed expiry. `Expired` wins over `Exhausted`, and `Exhausted` vouchers remain eligible for synchronization until RouterOS user removal succeeds.

## 4. Captive portal purchase and Topify payment

```mermaid
flowchart TD
    A[Visitor opens /portal/router] --> B{Plan active, router-scoped, and HotSpot-mapped?}
    B -->|No| C[Reject/omit plan]
    B -->|Yes| D[Visitor selects package and enters name/email/phone]
    D --> E[Create/find customer; save pending purchase and total]
    E --> F[Initialize Topify transaction]
    F --> G{Gateway initialization succeeds?}
    G -->|No| H[Mark transaction failed; revert purchase to failed; show retry]
    G -->|Yes| I[Save gateway response and redirect to hosted checkout]
    I --> J[Customer completes or abandons hosted checkout]
    J --> K[Topify signed callback or charge.success webhook]
    K --> L{Webhook has configured secret and valid signature?}
    L -->|Invalid supplied signature| M[Reject with 401]
    L -->|Valid or callback signature check| N[Verify reference with Topify]
    N --> O{Verified transaction status}
    O -->|Success, amount/currency match| P[Mark transaction paid; mark purchase paid]
    P --> Q[Generate missing vouchers idempotently; queue provisioning]
    Q --> R[Signed receipt shows vouchers and provisioning state]
    O -->|Expired| S[Mark transaction abandoned; cancel pending purchase; no vouchers]
    O -->|Other failure or mismatch| T[Mark transaction failed or leave pending; revert pending purchase as appropriate]
```

The public portal lists only active plans belonging to the selected router with a HotSpot profile mapping. Checkout creates a customer record if the email is new, saves a `pending_payment` purchase, and initializes Topify outside the purchase transaction so failed gateway initialization leaves an auditable failed purchase/transaction rather than rolling the history away.

Topify appends `reference` and `status` to the callback URL, so the signed callback accepts those gateway-owned parameters while still validating the route signature. The callback only verifies a transaction linked to the signed purchase. A verified purchase is marked fulfilled only after its vouchers are generated and queued for provisioning; failed fulfilment is recorded for a later callback retry. The webhook requires a configured secret and validates the Topify signature. Callback verification errors are logged but not rethrown; if no matching transaction is found, the callback can still display a generic processed message.

The receipt is a signed, expiring page that shows every voucher in the purchase. It links back to the RouterOS HotSpot login URL only when that host is private/link-local, the router's management host, or listed in `PORTAL_ALLOWED_LOGIN_HOSTS`. Voucher credentials are never auto-posted to an untrusted URL.

## 5. Subscription renewal and administration

```mermaid
flowchart TD
    P[Super-admin sets monthly and yearly prices] --> A[Subscriber opens subscription page]
    A --> B[Choose router and monthly or yearly plan; submit renewal request]
    B --> C[Create pending request with server-selected price snapshot]
    C --> D[Web: payment screen. Mobile: open hosted checkout]
    D --> E[Initialize Topify checkout]
    E --> F{Payment verified by callback or webhook?}
    F -->|No| G[Request stays pending; subscriber can retry checkout]
    F -->|Yes| H[Activate paid request automatically]
    C --> I[Super-admin may still activate or reject non-paid requests]
    I -->|Activate| H
    I -->|Reject| J[Request marked rejected]
    H --> K{Existing active subscription expires in future?}
    K -->|Yes| L[Start new term at current expiry]
    K -->|No| M[Start new term now]
    L --> N[Expire prior active rows; audit; notify]
    M --> N
    N --> O[Active subscription grants access to gated operations]
    O --> Q{Super-admin deactivates?}
    Q -->|Yes| R[Expire active subscription and audit]
    Q -->|No| S[Access remains until expiry]
```

Web renewal requests are payment-backed: submitting a request redirects to a Topify checkout, and a verified payment activates the request automatically. Super-admins can still activate or reject requests manually. The subscription plan is its type: `monthly` (30 days) or `yearly` (365 days). Existing rows default to `monthly`, and the legacy `plan` column mirrors the type. A super-admin sets the price for each type; web requests snapshot that server-selected price and payment uses the same amount. Activation extends from a still-future expiry and ensures only the new record for that router remains active.

## Regression test cases

Use isolated database fixtures and fake queues/HTTP/router gateways where applicable. “Existing coverage” identifies a directly related test already present; it does not mean every assertion below is currently automated.

### Authentication and access

| ID | Scenario and steps | Expected result | Coverage |
|---|---|---|---|
| AUTH-01 | As a guest, request an operational page such as `/dashboard`. | Redirect to `/login`; no protected page data is rendered. | Existing: `AuthenticationTest` |
| AUTH-02 | Authenticate as a suspended user and request an operational page. | Session is logged out/invalidated and request redirects to login. | Existing: `AuthenticationTest` |
| AUTH-03 | As a network admin with no active subscription, request `/dashboard`, then `/subscription`. | Dashboard redirects to subscription page; subscription page remains accessible. | Existing: `SubscriptionGatingTest` |
| AUTH-04 | As a network admin with an active subscription, request `/dashboard`. | Request succeeds. | Existing: `SubscriptionGatingTest` |
| AUTH-05 | As a super-admin and as support without a subscription, request `/dashboard`. | Request succeeds for both roles. | Existing: `SubscriptionGatingTest` |
| AUTH-06 | As an authenticated user, log out and then request `/dashboard`. | Logout redirects to login; subsequent request is treated as a guest. | Existing: `AuthenticationTest` |
| AUTH-07 | Submit invalid credentials and request a password reset for a registered account. | Invalid credentials do not authenticate; reset response avoids account enumeration and queues/sends the reset notification according to configured behavior. | Recommended; not covered by the inspected auth test |

### Router registration and health

| ID | Scenario and steps | Expected result | Coverage |
|---|---|---|---|
| RTR-01 | Create a router with a disallowed host, duplicate host/port, or HTTP port while HTTP is disabled. | Validation fails; no router or access-pivot row is created. | Recommended |
| RTR-02 | Create a router with an allowed endpoint as an authorized user. | Router is pending (or disabled when monitoring is off), creator receives access, and an audit event is recorded. | Partial: `RouterAccessTest` checks creator access |
| RTR-03 | As a user without access, view a router; then grant access and retry. | First request is forbidden; second succeeds; router index excludes unassigned routers. | Existing: `RouterAccessTest` |
| RTR-04 | Run a connection test with a successful fake probe. | Health check and router health fields are updated; failure count resets; associated router job succeeds. | Partial: `RouterJobTest` covers router-job status, not the probe result |
| RTR-05 | Run a connection test with authentication/configuration failure and with a connectivity failure. | Health check records the category; enabled router becomes error for authentication/configuration or offline for connectivity; failure count increments; sensitive error content is redacted. | Recommended |
| RTR-06 | Trigger scheduled sync with monitored, disabled, and already-pending routers. | Only monitored routers without an existing pending test are queued; no duplicate check is created. | Partial: `RouterJobTest` covers pending-test detection |
| RTR-07 | Discover HotSpot server profiles, set DNS name/login methods/cookie lifetime, generate terminal commands, confirm, and queue captive portal profile configuration. | Commands are generated without router mutation; confirmation queues `configure_hotspot_server_profile`; job payload stores normalized config and read-back verification covers `dns-name`, `login-by`, and `http-cookie-lifetime`; mismatches fail the job. | Existing: `RouterHotspotServerProfileConfigurationTest` |

### Vouchers

| ID | Scenario and steps | Expected result | Coverage |
|---|---|---|---|
| VCH-01 | Generate vouchers using an accessible router, active plan belonging to it, valid quantity, and optional alphanumeric prefix. | Requested count is created with router-scoped unique usernames, pending lifecycle/provisioning states, snapshotted policy fields, and a generation audit event. | Existing: `MobileApiTest`, `VoucherPolicyAndUsageTest` |
| VCH-02 | Generate when a username already exists on the router; then reuse the same username on another router. | The collision is skipped on the original router, unique usernames are returned, and the same username is allowed on a different router. | Existing: `VoucherPolicyAndUsageTest` |
| VCH-03 | Attempt generation with an inaccessible router, inactive/cross-router plan, quantity outside 1-100, or invalid prefix. | Request is denied or validation fails; no vouchers are created. | Partial: `VoucherPolicyTest` checks generate permission |
| VCH-04 | Attempt to provision or revoke without the corresponding permission. | Action is forbidden; no queue job is dispatched and voucher state is unchanged. | Partial: `VoucherPolicyTest` checks revoke permission |
| VCH-05 | Provision a pending voucher with a successful fake router connection. | Router receives the correct username, password, profile, and limits; RouterOS read-back confirms an enabled user; provisioning becomes provisioned and lifecycle becomes `Available`. | Existing: `VoucherProvisioningTest` |
| VCH-06 | Provision when the write fails or the RouterOS read-back shows a missing/disabled user. | Failure is recorded, provisioning becomes failed, lifecycle returns to `Pending`, exception is rethrown for queue retry, and final job failure leaves voucher visibly pending. | Existing: `VoucherProvisioningTest` |
| VCH-07 | Revoke a successfully provisioned voucher with a successful router response. | Router user is removed; provisioning becomes removed; lifecycle becomes revoked; revocation time and audit event are saved. | Existing: `VoucherProvisioningTest` |
| VCH-08 | Revoke when the router is unavailable through all retries. | The voucher must not be reported as successfully removed; failure is observable and retry/final-failure state is consistent. | Recommended; final revocation failure currently has no job `failed()` state update |
| VCH-09 | Observe active RouterOS sessions across two syncs, then end one session. | `hotspot_sessions` and `voucher_usage` records are saved; concurrent usage is summed; repeated polling does not double count; ended sessions are closed. | Existing: `VoucherPolicyAndUsageTest` |
| VCH-10 | Apply `auto`/`manual` activation and `purchase`/`first_use`/`activation`/`rolling` validity policies. | First-use activation follows the snapshot; purchase expiry stays fixed; rolling validity has no fixed expiry; activation validity starts on explicit activation. | Existing: `VoucherPolicyAndUsageTest` |
| VCH-11 | Exhaust a voucher when RouterOS removal first fails and retry synchronization. | Voucher stays `Exhausted`/`Provisioned` after failure, then becomes `Removed` after the successful retry. | Existing: `VoucherPolicyAndUsageTest` |
| VCH-12 | Request print from the API for pending, provisioned, and exhausted vouchers. | `can_be_printed` and `actions.print` are true only for a provisioned, usable voucher. | Existing: `VoucherPolicyAndUsageTest`, `MobileApiTest` |
| VCH-13 | Open the voucher list on web or mobile, then change the lifecycle filter. | The list initially shows `Pending` and `Available` vouchers; comma-separated API filters return only the requested statuses. | Existing: `MobileApiTest`, `VoucherProvisioningTest` |
| VCH-14 | Compare revenue from available, pending, and active vouchers for the same plan. | Revenue includes only `Active` vouchers and sums the plan price snapshot; paid transactions and other lifecycle states do not contribute. | Existing: `MobileApiTest` |

### Payments

| ID | Scenario and steps | Expected result | Coverage |
|---|---|---|---|
| PAY-01 | Open the public portal for a router with active mapped and inactive/unmapped plans. | Only active, router-scoped plans with a HotSpot profile mapping are listed. | Existing: `PortalPurchaseFlowTest` |
| PAY-02 | Submit a public checkout with a successful Topify initialization response. | Pending purchase, customer, and pending transaction are saved with the expected amount; buyer redirects to the Topify hosted checkout URL. | Existing: `PortalPurchaseFlowTest` |
| PAY-03 | Initialize public checkout with a failed/non-success Topify response. | Transaction is marked failed; the pending purchase becomes failed with a payment failure reason; no vouchers are generated and the portal returns a retryable validation error. | Existing: `PortalPurchaseFlowTest` |
| PAY-04 | Verify a known reference with gateway status `success`. | Transaction becomes successful with verification/payment timestamps; a purchase becomes fulfilled with vouchers queued for provisioning; a paid subscription is activated. | Existing: `PurchaseFulfillmentTest`, `SubscriptionPaymentFlowTest` |
| PAY-05 | Verify references with `expired`, failed, and unknown local transaction outcomes. | Expired/failed gateway results update the transaction and revert only a still-pending purchase (cancelled/failed); unknown local reference does not create or alter a transaction. | Existing: `PortalPurchaseFlowTest` covers expired; broader cases recommended |
| PAY-06 | Send a webhook with a configured secret and invalid signature, then with a valid signature and `charge.success`. | Invalid signature receives 401 and performs no verification; valid event triggers server-side verification. | Recommended |
| PAY-07 | Send the same successful webhook more than once. | Repeated delivery does not create duplicate vouchers or financial effects; fulfilment remains idempotent. | Existing: `PurchaseFulfillmentTest` |
| PAY-08 | Return a verification error during the browser callback for a reference linked to a purchase. | Error is logged; callback must not report or display the payment as verified. | Recommended; currently logs the error but can display “Payment verified.” |
| PAY-09 | Follow a signed portal callback with Topify-appended `reference` and `status` query parameters. | Signature validation accepts only those gateway-owned parameters; the purchase is verified and fulfilled. | Existing: `PortalPurchaseFlowTest` |
| PAY-10 | Open a signed receipt for a fulfilled purchase with two provisioned vouchers and a trusted HotSpot login URL. | Receipt and status JSON expose every voucher, state `ready`, and the validated connect URL; unsigned access is forbidden. | Existing: `PortalPurchaseFlowTest` |
| PAY-11 | Submit an untrusted external `hotspot_login_url` during checkout. | The URL is not stored or rendered as a connect link; the purchase still proceeds. | Existing: `PortalPurchaseFlowTest` |
| PAY-12 | Attempt to open the public portal for a disabled or archived router. | Request returns 404 and no plans are sold. | Existing: `PortalPurchaseFlowTest` |

### Subscriptions

| ID | Scenario and steps | Expected result | Coverage |
|---|---|---|---|
| SUB-01 | As a subscriber without an active subscription, submit a renewal request with `monthly` and then with `yearly`. | Pending requests are created with the selected type and the configured price snapshot; operational routes remain gated. | Existing: `MobileApiTest` covers yearly; `SubscriptionGatingTest` covers gating |
| SUB-02 | As a non-super-admin, attempt activation, deactivation, or price updates. | All operations are forbidden and do not change subscription rows or prices. | Existing: `SubscriptionServiceTest`, `MobileApiTest` |
| SUB-03 | As a super-admin, activate a user with no active subscription. | New subscription is active, uses the selected type/term and configured price, mirrors the type into the legacy plan column, and is audited. | Existing: `SubscriptionServiceTest` |
| SUB-04 | Activate while an existing active subscription expires in the future and a renewal request is pending. | New term starts at the old expiry; old active row expires; pending request becomes approved; only one row is active. | Existing: `SubscriptionServiceTest` |
| SUB-05 | Submit an invalid subscription type or negative price. | Validation fails; no subscription or price setting is changed. | Existing: `MobileApiTest` covers admin price update; validation rules are in `SubscriptionController` |
| SUB-06 | As a super-admin, deactivate a user with an active subscription. | Active rows expire, access is gated again, and deactivation is audited; no-active-subscription case returns zero without a false state change. | Existing: `SubscriptionServiceTest` covers the active case |
| SUB-07 | Approve a pending `yearly` request with no override payload. | The activated subscription is `yearly`, uses a 365-day term, snapshots the current yearly price, and reports `duration_days` as 365. | Existing: `MobileApiTest` |
| SUB-08 | As a super-admin, update monthly/yearly prices via web or API, then request and activate each type. | Prices persist in `settings`, are returned by `/subscription/plans`, and are applied to new requests and activations. | Existing: `SubscriptionPricingServiceTest`, `MobileApiTest` |
| SUB-09 | As a subscriber, request a renewal for router A, have it approved, then open the router list. | The request stores `router_id`; approval activates that router only; router A becomes reachable while router B stays forbidden until its own subscription is approved. | Existing: `MobileApiTest` router-scoped approval test |
| SUB-10 | Activate router A while router B has an active subscription and a separate pending request. | Router B remains active; only pending requests covering router A are approved. | Existing: `SubscriptionServiceTest` |
| SUB-11 | As a subscriber, request a renewal on the web, complete Topify checkout, and return through the callback or webhook. | The request redirects to the private payment screen; verification creates a linked transaction and activates the request automatically. | Existing: `SubscriptionPaymentFlowTest` |
| SUB-12 | As a subscriber on mobile, submit a renewal request and then initialize payment for the pending request. | The API returns the Topify hosted checkout URL, the app opens it immediately, and only the request owner can initialize payment; non-pending requests are rejected. | Existing: `SubscriptionPaymentFlowTest` mobile payment tests |

### Notifications

| ID | Scenario and steps | Expected result | Coverage |
|---|---|---|---|
| NOT-01 | Register an Expo push token, trigger a subscription/voucher/router event, then disable alerts in Account. | Queued job creates in-app history and sends Expo push while enabled; disabling clears the device token and stops future history and pushes for that account. | Existing: `MobileApiTest` push/history tests |
| NOT-02 | Open the web notification bell and account settings. | The bell shows unread count and opens `/notifications`; history supports filters and mark-read; the account toggle persists `notifications_enabled`. | Recommended browser verification |

## Current coverage snapshot

The repository already has focused tests for authentication access, router visibility, plan/router scoping, voucher permissions, router-job state, subscription gating/service behavior, subscription payment initialization/verification/webhooks, and the public portal purchase flow (listing, checkout, failure rollback, signed callback, receipt, and voucher display). Actual router operations and browser/mobile end-to-end portal checkout still need hardware/device regression testing. Run the existing suite with `php artisan test`; run a focused test file with `php artisan test --compact <path-to-test>`.
