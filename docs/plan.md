# SwiftDinner SaaS implementation plan

## Product scope

Turn the existing Laravel and Vue application into a self-service platform. A restaurant operator can register, create a restaurant workspace, configure its first branch, and publish a QR menu. Staff use the existing table-order, POS, kitchen, and reporting workflows according to their role and the restaurant's subscription. A separate platform admin manages accounts, restaurants, plans, subscriptions, and support operations.

**Each workspace represents one restaurant.** A single user account can own several restaurants, belong to several through invitations, or own one and work at another. Each membership grants access and a role for one restaurant. A restaurant can have several branches under its own subscription, and its branches share that restaurant's plan limits. The restaurant switcher shows every workspace the user can access.

```mermaid
flowchart LR
    U[User account] --> M[Restaurant memberships]
    M --> R[Restaurant workspace]
    R --> S[Subscription and plan version]
    R --> B[Branch]
    B --> T[Dining tables and orders]
    R --> C[Menu, branding, and settings]
```

The launch scope is dine-in QR ordering and restaurant operations. Keep POS, kitchen displays, and reports as paid capabilities. Offer online diner payments once an individual gateway passes reconciliation and isolation checks. Defer delivery checkout, custom domains, and usage-based billing. The existing route coverage and readiness findings are in the [codebase review](codebase.md).

## 1. Registration and restaurant management

1. **Register and verify.** Add a business signup flow using the existing authentication infrastructure. Verify the operator's email before allowing restaurant creation. Provision the restaurant workspace, owner membership, first branch, and its initial billing state in one retry-safe operation. Start an eligible trial or direct the owner to plan checkout. Keep diner and staff-invitation entry points distinct from business signup. [Current signup and login routes](../routes/api.php#L98)
2. **Configure the restaurant.** Collect the restaurant name, public slug, timezone, currency, branch details, and opening hours. Start with safe settings and an empty menu. Give the owner a checklist for adding categories and items, configuring taxes, creating tables, previewing the menu, and publishing QR codes. Reuse the current item, branch, and dining-table modules. [Existing management routes](../routes/api.php#L147)
3. **Invite staff and switch context.** Owners and restaurant admins invite staff with a restaurant role and, where applicable, assignments to specific branches. Start with owner, restaurant admin, branch manager, POS operator, waiter, and kitchen roles. Keep roles and branch assignments independent across memberships. Preserve one owner with billing authority per restaurant and provide an audited ownership-transfer flow. Show the active restaurant and branch throughout administration and POS. [Existing permission seeds](../database/seeders/RolePermissionTableSeeder.php), [branch selection pattern](../app/Services/DefaultAccessService.php)
4. **Publish and operate.** Resolve public QR menus from a restaurant and stable table reference. Scope menu availability, checkout, and guest receipts to that restaurant and table. Use the restaurant's settings and the branch's operational data for ordering, POS, kitchen queues, receipts, and reports. [Current QR routes](../resources/js/router/modules/tableOrderRoutes.js), [order service](../app/Services/OrderService.php), [kitchen service](../app/Services/KitchenDisplaySystemOrderService.php)
5. **Manage restaurants and branches.** From the restaurant switcher, create another restaurant workspace under the same account. Each new restaurant has its own billing setup. From a restaurant dashboard, add branches within that restaurant's plan, edit settings and staff assignments, and publish, unpublish, archive, or restore a branch. Unpublishing pauses public ordering. Require open orders to be resolved before archival and retain order history and reports for archived branches.

## 2. Subscription plans and limits

Use three proposed tiers. Each restaurant selects its own plan and receives the full allocation for its branches. The following allocations are initial product assumptions for pilot testing. Billing amounts, launch currency, and provider are launch decisions. Store a monthly and annual price for each sellable plan, and show the restaurant name, amount, currency, renewal date, and limits before checkout.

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

Use a dedicated billing service for recurring SwiftDinner fees. Bind each SaaS subscription, checkout, invoice, and entitlement override to a restaurant. A renewal failure or cancellation restricts that restaurant's access while the owner's other restaurants follow their own subscriptions. A restaurant's diner payments continue through its own order-payment integration. Use separate credentials, payment references, webhook routes, and records for the two flows. Keep the first release on one recurring billing provider with hosted checkout and billing management. Select the provider after deciding launch market, currency, and supported payment methods. [Existing diner payment manager](../app/Services/PaymentManagerService.php)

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

Process verified billing events asynchronously. Store each provider event ID once, apply updates transactionally, and reconcile stale or out-of-order events against the provider's current subscription state. The checkout return page shows status from the server. Add a scheduled reconciliation job and queue alerting for stuck or failed events. Store provider IDs, invoice status, amounts, and currency, and keep card details in the provider's hosted flow.

## 4. Platform admin

Create a dedicated `/platform-admin` interface and API with separate permissions and multi-factor authentication for internal staff. Platform roles are granted through internal administration. Restaurant owners and staff receive their access through restaurant memberships.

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
| Tenancy | Use the `restaurants` table as the workspace record and require `restaurant_id` on tenant-owned data in the shared MySQL database. Add `restaurant_memberships`, unique per restaurant and user, and membership-to-branch assignments. Keep login identity global. Store roles, preferences, diner profiles, guest records, and customer credits under the relevant restaurant. Move staff branch assignments from the legacy user record to memberships. |
| Tenant boundaries | Resolve the active restaurant from the authenticated route and membership, or from the restaurant slug on a public route. Scope model binding, queries, request validation, exports, queued jobs, caches, and storage. Use composite keys or constrained relationships to keep branches, tables, orders, and items inside the same restaurant. Update `BranchScope` and default-access logic so a user's selected branch is scoped to their active restaurant and membership. [Branch scope](../app/Models/Scopes/BranchScope.php), [user model](../app/Models/User.php) |
| Configuration | Move company, branding, gateway credentials, taxes, and notification preferences to restaurant settings. Keep branch overrides where operations require them and retain platform defaults for shared infrastructure. Use private storage or a secret store for tenant provider credentials, and keep runtime settings updates out of `.env`. [Settings service](../app/Services/SettingService.php), [company service](../app/Services/CompanyService.php) |
| Capabilities and billing | Add `plans`, `plan_versions`, `plan_prices`, plan feature and limit records, `subscriptions`, billing event records, usage counters, expiring entitlement overrides, and an audit log. Keep one effective subscription per `restaurant_id` with history and scheduled changes. Use a shared entitlement service in API actions and jobs. |
| Order integrity | Consolidate the existing order calculation and transition logic. Derive prices, taxes, and valid item options on the server. Give guests access to their own receipt and payment session with a scoped, expiring token and return only the fields they need. Dispatch notifications after commit. [Order service](../app/Services/OrderService.php), [table order controller](../app/Http/Controllers/Table/OrderController.php) |
| Frontend | Extend the existing Vue SPA with onboarding, a restaurant switcher, branch selection, restaurant billing and usage pages, and a dedicated platform console. Lazy-load the console and staff modules. Key persisted carts and selections by restaurant and branch so switching context clears stale state. [Vue router](../resources/js/router/index.js), [Vuex store](../resources/js/store/index.js) |

## 6. Delivery sequence and acceptance

| Phase | Work | Exit condition |
| --- | --- | --- |
| 1. Secure the existing foundation | Revoke and remove the tracked service-account key, remove fixed production credentials, fix unresolved routes and test fixtures, and harden order access, pricing, and payment handling. | Clean setup on MySQL, passing smoke and route checks, and regression coverage for order access and pricing. |
| 2. Add tenancy and self-service setup | Introduce restaurant ownership and memberships, migrate tenant settings and staff permissions, scope restaurant operations, and build registration and onboarding. | An owner can create and switch between two restaurants. A staff member can hold different roles in each and access their assigned branches. Automated tests verify isolation between restaurants across HTTP, jobs, exports, and media. |
| 3. Add plans and recurring billing | Build the plan catalogue, trial, entitlement and quota enforcement, checkout, billing portal, and event reconciliation. | Verify in a billing sandbox that two restaurants owned by the same user can hold different plans. Renewal failure, upgrades, downgrades, cancellations, and duplicate events affect the correct restaurant. Concurrent requests at a quota boundary consume only the available capacity. |
| 4. Launch platform admin and pilot | Add the internal console, audit trail, operational alerts, and support processes. Onboard pilot restaurants and verify reporting, POS, and the kitchen workflow. | Platform staff can resolve routine account and billing cases within their roles. Pilot operators complete the full shift workflow from ordering through reporting. |
| 5. Migrate the existing instance | Back up and rehearse on a copy. Create a restaurant workspace for the existing operation, map locations to its branches, convert staff to restaurant memberships, and migrate settings, media, credits, and transaction history. Maintain legacy QR redirects where feasible. | Reconcile counts and financial totals, verify legacy QR links, and confirm access and order operations before reopening writes. |

For migration, add columns before enforcing required ownership, backfill and validate records before routing live traffic through the new tenant context, and defer removal of legacy columns until cutover is stable. Pause affected writes during the final reconciliation and define the rollback point before reopening them. Preserve order IDs and receipts where practical. Assign the migrated restaurant a plan and initialize its usage from its current branches, staff, catalogue, and orders for the current usage period.
