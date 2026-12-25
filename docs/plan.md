# SwiftDinner SaaS implementation plan

## Product scope

Turn the existing Laravel and Vue application into a self-service platform. Use the same login, dashboard, navigation, and screens for every restaurant. Creating a restaurant provisions the full current set of restaurant modules in that tenant's context, including menus, branches, orders, POS, kitchen, staff, settings, and reports. Platform staff manage accounts, restaurants, plans, subscriptions, and support through permissions in the same application.

**Each workspace represents one restaurant.** Every account in `users` can own several restaurants, join several through invitations, or own one and work at another. A membership grants a role in one restaurant and can restrict staff to specific branches. A restaurant can have several branches that share its subscription and plan limits. The restaurant switcher in the existing dashboard shows the restaurants the signed-in user can access.

```mermaid
flowchart LR
    U[Existing users table] --> M[Restaurant memberships]
    M --> R[Restaurant workspace]
    R --> S[Subscription and plan version]
    R --> B[Branch]
    B --> T[Dining tables and orders]
    R --> C[Menu, branding, and settings]
```

Prove that each restaurant can run the current application end to end before enabling subscription restrictions. A restaurant uses its own data, permissions, settings, and provider configuration through the shared screens. Enable online diner payment gateways after their reconciliation and isolation checks pass. The existing workflows and known gaps are in the [codebase review](codebase.md).

## 1. Registration and restaurant management

Keep one account per user in `users` and add restaurant memberships for ownership and staff access. Add restaurant creation and selection to the current dashboard and use its existing modules for daily operations. See the [restaurant registration and management plan](restaurant-registration-and-management.md) for the feature inventory, provisioning, tenant scoping, migration, and acceptance checks.

## 2. Subscription plans and limits

See the [subscription and platform admin implementation plan](subscriptions-and-platform-admin.md) for the schema, enforcement points, billing workflows, platform permissions, and rollout checks.

Apply the proposed tiers in the billing phase, after the full set of existing workflows is available in each tenant. Entitlements control access and usage within the shared restaurant screens. Each restaurant selects its own plan and receives the allocation for all of its branches. The following allocations are initial product assumptions for pilot testing. Billing amounts and launch currency are launch decisions. Store a monthly and annual price for each sellable plan, and show the restaurant name, amount, currency, renewal date, and limits before checkout.

| Feature or limit | Starter | Growth | Pro |
| --- | --- | --- | --- |
| Active branches per restaurant | 1 | 5 | 25 |
| Staff seats per restaurant | 5 | 20 | 100 |
| Active dining tables per restaurant | 20 | 150 | 750 |
| Active menu items per restaurant | 100 | 1,000 | 5,000 |
| New orders per calendar month per restaurant | 500 | 5,000 | 30,000 |
| QR menu, table ordering, basic dashboard, manual payment recording | Included | Included | Included |
| POS and printable receipts | — | Included | Included |
| Kitchen display and guest order status screen | — | Included | Included |
| Detailed sales and item reports, Excel and PDF reports | — | Included | Included |
| Consolidated reporting across the restaurant's branches | — | — | Included |
| Online diner payments | — | After gateway approval | After gateway approval |

Offer a **14-day Growth trial** on the first eligible restaurant a verified owner creates, with no payment method required. Staff invitations leave the user's trial eligibility intact. Send reminders before expiry and let the owner choose a paid plan for that restaurant. If the trial ends without conversion, pause new orders and capacity-increasing changes there. Preserve access to billing, restaurant data export, and fulfilment of orders already placed. Publish new plan versions so existing subscribers retain the price and limits they agreed to until an explicit migration or plan change takes effect.

### How limits work

- **Capacity.** Count active branches, tables, and menu items across the restaurant. A staff seat is one active restaurant member or one unexpired invitation for a new member. The owner occupies a seat. A person assigned to several branches of one restaurant uses one seat there. A person who belongs to two restaurants uses one seat in each. Archiving a resource or revoking or expiring an invitation frees capacity. Preserve historical records for orders, receipts, and reporting.
- **Order volume.** Count each successfully created live QR or POS order once, regardless of later cancellation. Failed submissions and retries consume no extra units. Use UTC calendar months for monthly and annual subscribers. A plan change does not reset usage. Show the next reset and notify the owner at 80% and 100% usage. At the hard cap, pause new submissions, keep the menu visible with an ordering status, and let staff complete existing orders. Owners can upgrade, and authorized platform staff can grant a time-limited capacity increase.
- **Enforcement.** Resolve the effective entitlement from the restaurant's active plan version, subscription state, and any audited override. Enforce both staff permission and plan access on the server. Validate limits on create, restore, publish, import, and invitation acceptance paths as applicable. Make quota checks and writes atomic, with restaurant-scoped counters and idempotency keys for order creation. The Vue app displays usage and upgrade actions from the same server-side entitlement data.
- **Downgrades.** Schedule downgrades for the restaurant's renewal. Preview features it will lose and any capacity it must reduce. Preserve existing data and block additions or reactivations in over-limit categories until usage is within bounds. Premium screens can stop accepting new operations after the downgrade while staff complete work already in progress. The owner retains a basic restaurant data export.

## 3. Billing and subscription lifecycle

Use Paystack Subscriptions through Laravel’s HTTP client for recurring SwiftDinner fees. Bind each SaaS subscription, checkout, invoice, and entitlement override to a restaurant. A renewal failure or cancellation restricts access for the affected restaurant. Keep platform billing and diner payments on separate credentials, payment references, webhook routes, and records. Use Paystack hosted checkout and subscription management links. [Paystack Subscriptions](https://paystack.com/docs/payments/subscriptions/), [existing diner payment manager](../app/Services/PaymentManagerService.php)

| State or event | Product behavior |
| --- | --- |
| Trialing | Enable Growth entitlements until the recorded trial end. |
| Checkout pending | Show payment status and retain existing trial or paid access while the provider confirms the purchase. |
| Paid or renewed | Activate the confirmed plan for its billing period. Show invoices, billing details, and next renewal in the restaurant's billing view. |
| Upgrade requested | Show the effective date and any prorated amount. Apply expanded limits after the provider confirms the change and any required payment. |
| Downgrade or cancellation scheduled | Keep current entitlements through the paid period. Apply the scheduled change at renewal, or move to expired access at cancellation. Allow cancellation reversal where the provider supports it. |
| Renewal payment failed | Keep existing entitlements for a proposed seven-day grace period. Notify billing contacts and surface the payment update action. After grace, restrict new operations to match expired access. |
| Expired | Allow billing recovery, owner data export, and completion of orders already placed. Restore normal access after confirmed payment. |
| Platform suspension | Record a separate administrative status, reason, and operator. Pause new activity and surface a support contact to the owner. Continue authorized settlement of existing payment attempts. |

Process verified Paystack events asynchronously. Deduplicate deliveries and apply each billing operation once. Reconcile stale or out-of-order events against Paystack’s current subscription state. The checkout return page shows status from the server. Add a scheduled reconciliation job and queue alerting for stuck or failed events. Store Paystack references, invoice status, amounts, and currency, and keep card details in the hosted flow.

## 4. Platform admin

Use the shared sign-in and dashboard layout for platform administration. Show platform tools in the existing navigation for authorized internal staff and enforce platform permissions on their API actions. Require multi-factor authentication for internal staff. Restaurant owners and staff receive their restaurant permissions through memberships.

| Area | Launch capabilities |
| --- | --- |
| Overview | Show verified signups, active restaurants and branches, trials ending, paying restaurants, failed renewals, cancellations, and recurring revenue by currency. |
| Users | Search accounts and inspect their owned restaurants and staff memberships. Resend verification, initiate password recovery, revoke sessions, suspend and restore user access, and inspect history. |
| Restaurants | Search by owner, restaurant, slug, plan, or status. Inspect onboarding progress, branches, and usage. Suspend or restore one restaurant independently, or unpublish a branch when needed. |
| Plans and entitlements | Create and publish plan versions, configure feature switches and limits, set prices, retire plans from new sales, and grant expiring feature or quota overrides with a reason. |
| Subscriptions and billing | Search by restaurant or owner. View status, invoices, trial and grace dates, scheduled changes, and reconciliation history for the selected restaurant. Request trial extensions, plan changes, cancellation, or refunds subject to the billing provider and staff permission. Inspect or reprocess failed billing events safely. |
| Administration and support | Manage internal staff permissions, publish service notices, and view an audit trail. Give support staff read-only access to operational metadata by default. Restrict billing changes and account actions to the relevant roles. |

Start with platform administrator, billing operator, and support roles. Record actor, target, reason, timestamp, and the relevant change for plan edits, overrides, billing actions, suspensions, and ownership changes. Keep subscriber billing totals and tenant restaurant sales in separate views. Support staff can diagnose an account from status, usage, and event history without needing routine access to diner records or provider credentials.

## 5. Laravel and Vue changes

| Area | Implementation |
| --- | --- |
| Database boundaries | Use the `restaurants` table as the tenancy root in the shared MySQL database. Require restaurant ownership on migrated tenant records and use composite keys or constrained relationships to keep branches, tables, orders, and items inside the same restaurant. Preserve existing `users.id` references on orders and transactions. |
| Configuration | Move company, branding, gateway credentials, taxes, and notification preferences to restaurant settings. Keep branch overrides where operations require them and retain platform defaults for shared infrastructure. Use private storage or a secret store for tenant provider credentials, and keep runtime settings updates out of `.env`. [Settings service](../app/Services/SettingService.php), [company service](../app/Services/CompanyService.php) |
| Capabilities and billing | Add `plans`, `plan_versions`, `plan_prices`, plan feature and limit records, `subscriptions`, billing event records, usage counters, expiring entitlement overrides, and an audit log. Keep one effective subscription per `restaurant_id` with history and scheduled changes. Use a shared entitlement service in API actions and jobs. |
| Order integrity | Consolidate the existing order calculation and transition logic. Derive prices, taxes, and valid item options on the server. Give guests access to their own receipt and payment session with a scoped, expiring token and return only the fields they need. Dispatch notifications after commit. [Order service](../app/Services/OrderService.php), [table order controller](../app/Http/Controllers/Table/OrderController.php) |
| Frontend | Reuse the existing Vue auth pages, dashboard, navigation, and operational screens. Add onboarding and restaurant selection within those surfaces. Use the same layouts for subsequent billing and platform administration capabilities. [Vue router](../resources/js/router/index.js), [Vuex store](../resources/js/store/index.js) |

## 6. Delivery sequence and acceptance

| Phase | Work | Exit condition |
| --- | --- | --- |
| 1. Secure the existing foundation | Revoke and remove the tracked service-account key, remove fixed production credentials, fix unresolved routes and test fixtures, and harden order access, pricing, and payment handling. | Clean setup on MySQL, passing smoke and route checks, and regression coverage for order access and pricing. |
| 2. Add tenancy to the existing application | Introduce memberships linked to `users`, provision the complete restaurant setup, and apply restaurant context across the current screens and underlying API. Add restaurant and branch selection to the existing dashboard. | With the same login, an owner can create two restaurants and run the existing menu, branch, QR, POS, kitchen, staff, settings, and reporting workflows in each. Staff permissions and data stay scoped to the selected restaurant. |
| 3. Add plans and recurring billing | Build the plan catalogue, trial, entitlement and quota enforcement, checkout, billing portal, and event reconciliation. | Verify in a billing sandbox that two restaurants owned by the same user can hold different plans. Renewal failure, upgrades, downgrades, cancellations, and duplicate events affect the correct restaurant. Concurrent requests at a quota boundary consume only the available capacity. |
| 4. Launch platform admin and pilot | Add authorized platform tools to the existing dashboard, with an audit trail, operational alerts, and support processes. Onboard pilot restaurants and verify their daily workflows. | Platform staff resolve routine account and billing cases within their roles. Pilot operators complete the full shift workflow from ordering through reporting in the shared application. |
| 5. Cut over the existing instance | Rehearse the migration on a copy before enabling tenant enforcement. At cutover, finish the backfill, validate restaurant ownership and membership grants, and switch the existing dashboard and API to require restaurant context. Maintain legacy QR links where feasible. | Current users sign in through the same login screen and see their existing data in the dashboard. Counts, financial totals, QR links, and permissions reconcile before reopening writes. |

See the [restaurant data migration and cutover plan](restaurant-registration-and-management.md#data-migration-and-cutover) for the backfill and rollout steps.
