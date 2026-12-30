# Subscription plans, limits, and platform administration

Implement restaurant billing in the existing Laravel and Vue application. Keep the shared login, dashboard at `/`, restaurant switcher, and operational screens. Each restaurant subscribes independently and shares its plan across all branches. A user who owns two restaurants can choose different plans for them. Each action requires the appropriate restaurant or platform permission in addition to any subscription entitlement. [SaaS roadmap](plan.md), [restaurant tenancy plan](restaurant-registration-and-management.md)

Use **Paystack Subscriptions through Laravel’s HTTP client** for recurring SwiftDinner fees. Keep plan versions, feature access, usage limits, and platform permissions in Laravel. [Paystack Subscriptions](https://paystack.com/docs/payments/subscriptions/)

## 1. Launch catalogue

Use these pilot allocations from the SaaS roadmap. Publish a monthly and annual price for each sellable tier once the amounts and billing currency are approved. Give each published price its own Paystack plan code. A price without one is shown to owners but cannot be paid. The subscription price currency is independent of the restaurant’s currency for diner orders. The owner sees the restaurant name, price, currency, billing interval, renewal terms, and limits before checkout.

| Feature or restaurant-wide limit | Starter | Growth | Pro |
| --- | --- | --- | --- |
| Active branches | 1 | 5 | 25 |
| Staff seats | 5 | 20 | 100 |
| Active dining tables | 20 | 150 | 750 |
| Active menu items | 100 | 1,000 | 5,000 |
| New orders per UTC calendar month | 500 | 5,000 | 30,000 |
| QR menus, table orders, basic dashboard, manual payment recording | Included | Included | Included |
| POS and printable receipts for staff | — | Included | Included |
| Kitchen display and guest order status screen | — | Included | Included |
| Detailed sales and item reports, including Excel and PDF reports | — | Included | Included |
| Consolidated reporting across branches | — | — | Included |
| Online diner payments | — | After gateway approval | After gateway approval |

Use stable feature keys such as `pos`, `kitchen_display`, `order_status_screen`, `detailed_reports`, `report_exports`, `consolidated_reports`, and `online_diner_payments`. Track quotas with `branches`, `staff_seats`, `dining_tables`, `menu_items`, and `monthly_orders`. Publishing a version requires valid limits, explicit feature values, and verified provider price references. Publish a new version to change a price, feature, or limit. Existing subscribers keep their version until a confirmed plan change or an explicit migration takes effect. Retiring a plan stops new sales and preserves existing subscription history.

## 2. Billing and entitlement data

| Record | Fields and constraints |
| --- | --- |
| `plans`, `plan_versions`, `plan_prices` | Stable plan code, version number, publication status, publication date, interval, currency, integer amount in minor units, and Paystack plan code. Published versions and prices are immutable. Enforce one price per version, interval, and currency. |
| `plan_features`, `plan_limits` | One value per key and plan version. Validate supported keys and nonnegative integer limits before publication. |
| `restaurant_billing_accounts` | One row per restaurant with billing contacts, provider customer reference, and the current subscription ID. Constrain the pointer to a subscription for the same restaurant. Serialize changes to the effective subscription and retain previous subscriptions for history. |
| `subscriptions`, `subscription_changes`, `trial_claims` | Restaurant ID, plan version and price, provider subscription reference, status, trial and paid-period timestamps, and grace deadline. Store queued changes with their effective time and provider confirmation. A unique claim on the verified owner’s user ID prevents repeat first-restaurant trials. |
| `billing_checkouts`, `billing_invoices`, `billing_events` | Server-issued checkout intent with the expected restaurant, price, currency, and Paystack transaction reference. Record invoice totals and status. Deduplicate deliveries using a Paystack event ID when supplied and enforce idempotency by transaction, invoice, or subscription operation. Keep processing status, attempts, and reconciliation outcome. |
| `usage_periods`, `order_submissions` | Unique usage row by restaurant, metric, and UTC period start. Store order submission keys by restaurant and caller scope with the request fingerprint and resulting order ID. Record corrections with actor and reason. |
| `entitlement_overrides`, `restaurant_suspensions`, `platform_audit_logs` | Store restaurant-wide overrides with feature or limit, value, start, expiration, and reason. Store suspension separately from billing status. Audit each change with actor, target, timestamp, reason, relevant before and after values, and correlation ID. |

Create the billing account when [restaurant provisioning](../app/Tenancy/RestaurantProvisioner.php) runs. In the same transaction, claim and start a **14-day Growth trial** for the first restaurant created by an eligible verified owner. Membership invitations leave the owner’s trial available. If two restaurant creations race for one trial, provision both workspaces and give the trial to the one that claims it. A restaurant without a trial or paid plan can finish initial provisioning, view its workspace, and choose a plan. New orders and further capacity increases require trial or paid access. An owner who has not used their trial can also start it from the Billing page, for a restaurant that has never had a trial or subscription. Ownership transfer preserves the restaurant’s subscription, usage, and existing trial dates. Review billing contact and portal access on transfer.

## 3. Subscription and payment flows

| State or event | Access and next action |
| --- | --- |
| Trialing | Enable Growth entitlements until the recorded end time. Remind the owner before expiry and provide a plan picker. |
| Checkout pending | Keep any current trial or paid access. Show confirmation pending on the return page and refresh server status. |
| Active or renewed | Apply the confirmed plan version and paid period. Show invoice history, billing details, and next renewal. |
| Upgrade | Show the amount due and effective date before confirmation. Expand entitlements when the provider confirms the change and any required payment. Carry forward usage for the current UTC month. |
| Downgrade or cancellation scheduled | Show the effective renewal date and impacted features or quotas. Continue current access through the paid period. Allow cancellation reversal when supported. Apply the lower limits or expiration at the confirmed effective time. |
| Renewal failed | Start the proposed seven-day grace period from the missed renewal. Keep existing entitlements through grace, alert the billing contact, and expose payment recovery. |
| Expired | Pause new orders and capacity increases. Keep public menus and eligible receipts available. Allow billing recovery, a basic owner data export, and permitted fulfilment, collection, settlement, and refunds for existing orders. |
| Administratively suspended | Apply a separate restaurant restriction with a recorded reason and support contact. Keep billing status accurate while prioritizing new-activity restrictions and authorized settlement of in-flight payments. |

Create a dedicated Paystack billing client around Laravel’s `Http` facade. Use server-side platform billing credentials and separate references, webhook routes, and records for diner payments. Initialize hosted checkout with the selected Paystack plan code and a server-generated reference. Verify the payment status, reference, amount, and currency against the stored checkout intent before applying the subscription. Offer Paystack’s hosted subscription management link for payment updates and cancellation. Treat the return page as a status screen. [Paystack Transactions API](https://paystack.com/docs/api/transaction/), [Paystack Subscriptions](https://paystack.com/docs/payments/subscriptions/), [existing diner payment manager](../app/Services/PaymentManagerService.php)

Verify Paystack webhook signatures using the raw request body and Paystack’s documented signing method. Persist verified events before acknowledging them and process them through a queue. Confirm plan-change and cancellation timing in Paystack test mode, including how the old and new subscriptions are coordinated to prevent overlapping charges. Publish a new Paystack plan code for each new local price version. [Paystack webhooks](https://paystack.com/docs/payments/webhooks/), [Paystack plan updates](https://paystack.com/docs/payments/subscriptions/#updating-subscriptions)

Process each event idempotently while holding the same restaurant lock used by entitlement writes. Reconcile stale, duplicate, and out-of-order events against current provider state. Record unmatched events for review. Schedule reconciliation of pending checkouts, renewals, grace periods, and failed events. Evaluate trial, paid-period, and grace deadlines on the request path so delayed jobs cannot extend entitlements. Key reminders by restaurant, event, and period to avoid duplicate mail. Platform-initiated plan changes, refunds, and cancellations use the same tracked provider workflow.

## 4. Limits and integration points

| Limit or feature | Count or enforcement rule | Hook in the current app |
| --- | --- | --- |
| Branches | Count active, unarchived branches. Check creation, activation, and restore where supported. | [Branch service](../app/Services/BranchService.php) |
| Staff seats | Count the owner, other current staff memberships, and unexpired invitations that reserve a new seat. Customer memberships and walk-in accounts use zero seats. Count one person per restaurant regardless of branch assignments. Removing a staff membership and revoking or expiring invites free their seats. | [Restaurant invitations](../app/Http/Controllers/RestaurantController.php), [dashboard staff writes](../app/Tenancy/RestaurantPeople.php) |
| Dining tables | Count active tables in active branches. A branch reactivation checks the branch and table limits together. | [Dining-table service](../app/Services/DiningTableService.php), [branch service](../app/Services/BranchService.php) |
| Menu items | Count active catalogue items. Check create, activate, and import operations. Preview the net increase for a bulk import and reject an over-limit batch before it writes. | [Item service](../app/Services/ItemService.php), [item import](../app/Imports/ItemImport.php) |
| Orders | Increment once for the first successful creation of a live QR or POS order. Include orders that are later cancelled. Use one UTC calendar month counter for every billing interval. | [Restaurant order writer](../app/Tenancy/RestaurantOrderWriter.php), [order entry points](../app/Services/OrderService.php) |
| Premium features | Gate the existing POS, kitchen, order status, reports, and export actions. Consolidated reports require Pro. Online diner payments require both plan access and an enabled, approved restaurant gateway. | [Existing API routes](../routes/api.php), [diner payment flow](../routes/web.php) |

Implement one Laravel entitlement service that resolves lifecycle access, the current plan version, and time-limited overrides for the selected restaurant. Evaluate role and branch authorization before evaluating feature access. Apply feature guards to direct API requests, public order entry points, and jobs. For write paths, recheck the applicable entitlement and reserve capacity inside the same transaction as the business write. Use a consistent lock order starting with the restaurant row. Counts come from current records for capacity and the monthly counter for orders. Accepting an invitation converts its reservation into a membership within one transaction. Direct staff creation, invitation renewals, and customer-to-staff conversions must follow that same seat rule. A staff assignment continues to reserve its seat during temporary account suspension. [Restaurant context middleware](../app/Http/Middleware/ResolveRestaurant.php)

For QR and POS order submissions, require a client request key that is reused on retry. Verify the caller’s restaurant and table or staff context before looking up a prior submission. Return the original authorized result when the fingerprint matches, including when that order used the last available unit. Treat a reused key with a different payload as a conflict. Increment monthly usage and commit the order together. Test quota locking with concurrent requests against the deployment database.

At 80% and 100% of order allocation, notify the owner once per threshold and period. Show used, limit, and next reset in the dashboard. At the cap, keep the QR menu visible and explain that new orders are paused. On downgrade or override expiry, retain existing records. Block only additions or reactivations that would increase an over-limit resource. Staff can fulfil orders already placed from an available order screen, including when a premium display is disabled. Expiring overrides require a reason and a recorded end time. An override changes only its named feature or quota within an otherwise eligible subscription.

## 5. Restaurant billing screens and API

- Add **Billing** to the existing restaurant navigation. Use the active restaurant to display the current plan, status, counters, reset dates, invoices, and any pending changes. Owners manage checkout, billing details, and plan changes. Staff see operational limits relevant to their work and can ask an owner to upgrade.
- Add a restaurant-scoped entitlement summary and owner billing endpoints under `/api/restaurants/{restaurant}/billing`. Authorize the target independently on every request. The route restaurant, validated membership, provider reference, and checkout intent must agree. Use a separate webhook endpoint for the SaaS provider without a tenant header requirement.
- Load access and usage when the restaurant changes and after billing actions. Discard stale responses from the previous restaurant. Render limit messages and plan actions on the current operational screens. Return machine-readable API errors with a feature or quota key, allowed and used values where relevant, and the next reset or available recovery action. Public errors expose ordering availability without exposing plan or billing details.
- Provide a plan comparison, upgrade quote, downgrade preview, and checkout status screen within the existing dashboard layout. On the downgrade preview, list the current usage against each new limit and name the features that will change.

## 6. Platform administration

Give authorized internal accounts a separate dashboard at `/platform`, with its own layout, sidebar, and colours. It shares the sign-in page with the restaurant dashboard and nothing else. Staff who also belong to a restaurant switch between the two from the account menu, and staff without one go straight to `/platform` after signing in. Use a `/platform` Vue route group and an `/api/platform` Laravel route group. Both operate independently of the restaurant switcher. Use the existing `users` and Sanctum login with separate platform role assignments and `platform.*` permissions. Create platform administrators through a restricted operational command, which can use a verified account or create a new one. Offer multifactor authentication to platform staff as an option each person can turn on or off. Staff who turn it on must pass it at every sign-in, with a fresh challenge for sensitive changes. Turning it off takes a current code. Restaurant memberships, including the restaurant Administrator role, grant zero platform privileges.

| Area | Launch workflow |
| --- | --- |
| Overview | Show active restaurants, trials ending, paying restaurants, upcoming renewals, failed payments, and cancellations. Report recurring revenue by billing currency and keep that revenue separate from restaurant sales. |
| Users | Search verified and unverified accounts, view memberships and owned restaurants, resend verification or initiate account recovery, revoke sessions, and suspend or restore account access. Audit account actions and require a reason for suspension. |
| Restaurants | Search by restaurant, slug, owner, status, or plan. Inspect subscription, branch counts, quota history, and onboarding status. Suspend or restore a target restaurant independently of its owner’s other restaurants. |
| Plans | Draft and review versions, change features and limits, configure monthly and annual prices, publish, and retire. Preview who would be affected by a version migration and require explicit approval before scheduling it. |
| Subscriptions, payments, and checkouts | List them across every restaurant, including trials ending, renewals due, and payments that need review. For one restaurant, inspect period dates, invoices, prior changes, and provider events. Extend a trial, schedule a change or cancellation, request refunds where supported, or grant a documented expiring override. Reconcile and retry an event safely from its existing processor record. |
| Staff and audit | Assign or revoke platform permissions. Search immutable audit records by actor, restaurant, user, action, and date. View support metadata with redacted provider payloads and restricted access to sensitive records. |

Start with three roles. **Platform administrator** manages staff access, plan publication, suspensions, and override approval. **Billing operator** manages subscription changes, trial extensions, invoices, and payment reconciliation under explicit permissions. **Support** can inspect user, restaurant, billing, and usage metadata. Grant account recovery or session revocation separately where needed. Enforce permission checks and action-specific authorization in Laravel. Route visibility in Vue follows those same permissions. Platform reads show the minimum information needed to resolve the case. Every sensitive platform write records who acted, the target, the reason, and the result.

## 7. Build and rollout order

| Phase | Implement | Exit check |
| --- | --- | --- |
| 1. Catalogue and billing state | Add migrations, reference seeding for tiers, immutable published versions, the restaurant billing account, and trial claims. Add the initial platform permission boundary and audited catalogue tooling. | Repeated seeding preserves prices and versions. Multiple restaurants under one owner have independent state. A concurrent retry cannot grant a second trial. |
| 2. Entitlements and metering | Add the entitlement service, feature map, quota checks, shared locking, and order idempotency. Instrument in report-only mode. | Capacity counts and order totals reconcile with existing tenant data. Each write path reports the same decision it would enforce. |
| 3. Self-service billing | Integrate Paystack in test mode through Laravel’s HTTP client. Build checkout, subscription management links, invoices, webhooks, queued changes, reconciliation, and the restaurant Billing page. | Run successful and failed purchases, renewals, upgrades, scheduled downgrades, cancellations, and recovery for separate restaurants. |
| 4. Platform workflows | Add the authorized screens and operations described above, plus audit search and alerting for event failures. | Each role can complete its assigned support tasks, and unauthorized roles receive API denials. Plan, subscription, and account actions can be traced end to end. |
| 5. Pilot and existing restaurants | Backfill billing accounts and current UTC month usage on a copy. Assign approved launch or transitional plan versions to existing restaurants and record their effective dates. Validate QR, POS, fulfilment, and reports before enabling enforcement by restaurant. | Existing operators retain access through the agreed transition. Counts, provider references, and usage reconcile before wider enforcement. |

Monitor checkout completion, webhook processing lag, unresolved events, renewal failures, and usage discrepancies. Roll back enforcement per restaurant using the rollout controls while continuing to ingest provider events and record usage. Keep subscription and audit records available for reconciliation.

## 8. Acceptance checks

- An owner can hold Starter at one restaurant and Pro at another. Opening them in two tabs keeps billing actions, entitlements, and usage isolated. A user with only a staff membership cannot manage billing.
- Creating a branch, activating a table, importing menu items, adding staff directly, and accepting invitations all enforce their limits. A customer takes no staff seat. A seat reservation is counted once when its invitation is accepted.
- Two simultaneous QR or POS submissions for the final available unit produce one new order. Retry returns that order with no additional usage. Failed, cancelled, and repeated submissions follow the documented counting policy. UTC month rollover resets the quota even for an annual subscription.
- After a downgrade or override expiry, existing records and receipts are accessible to the appropriate users. New over-limit additions are blocked. Authorized fulfilment of existing orders continues after expiry.
- A completed checkout callback or webhook retry applies the same subscription once. Out-of-order billing events converge on the provider’s confirmed state. A failed renewal and restoration affect only the targeted restaurant.
- A restaurant Administrator cannot access `/api/platform`. Platform support cannot publish plans, grant limits, or issue refunds. Authorized platform actions write an audit record and affect only the selected target.
- Changing the catalogue preserves prior published prices, plan versions, and invoices. Existing restaurant access follows its agreed plan until the recorded effective date of a change.

## Launch decisions

- Finalize the launch market, billing currency, and monthly and annual prices. Confirm the available payment methods, hosted management, and support workflows in Paystack test mode.
- Approve the pilot limits, trial, grace period, and transitional terms for existing restaurants. Confirm the notification schedule and which internal roles can approve refunds, overrides, and bulk plan migrations.
- Approve eligible online diner gateways after callback and settlement tests. Establish platform staff onboarding, multifactor recovery, and retention periods for billing and audit records before launch.

## Setup and rollout guide

The code for phases 1–4 is in place. These steps turn it on, in this order.

1. **Deploy.** Run `php artisan migrate`, which also installs the three plans with placeholder prices, and `npm run build`. If the plans were installed earlier without prices, run `php artisan db:seed --class=PlanCatalogueSeeder` once. It never changes a plan that already has a price. Keep a queue worker and the Laravel scheduler running. The scheduler runs `billing:reconcile` every 15 minutes to finish pending payments, retry events, and send reminders. Access is always worked out from dates, so a missed run never grants or removes it.
2. **Add the billing keys.** Set the `BILLING_*` values listed in `.env.example`, starting with Paystack test keys. In Paystack, send webhooks to `/api/billing/webhooks/paystack`.
3. **Create the first platform administrator.** Run `php artisan make:admin` and enter an email address, a name, and a password. The new account's address is treated as verified. If the address already has an account, the command offers to give that account access instead, as long as it is active and verified. That person then signs in and opens `/platform`. They add other staff under **Staff**. Two-step sign-in is optional, and each person can turn it on under **Sign-in security**. We recommend it for anyone who can refund payments, suspend accounts, or manage staff.
4. **Set the prices.** The placeholders are ₦15,000, ₦45,000, and ₦120,000 a month, and ten times that a year. Owners see them on the Billing page but cannot pay yet. Before the first install, change them at the top of [PlanCatalogueSeeder](../database/seeders/PlanCatalogueSeeder.php). To sell the seeded prices, run `php artisan billing:link-prices`, which creates the matching Paystack plans after asking you to confirm. Run it with the test key for testing. Paystack keeps test and live plans apart, and a linked price cannot be linked again, so use a separate database for live sales. To change prices after installing, create a monthly and a yearly plan in Paystack for each tier. Then, under **Plans** in the platform dashboard, draft a new version, enter the amounts and Paystack plan codes, and publish. Publishing fails if an amount, currency, or interval differs from Paystack.
5. **Test in Paystack test mode.** Cover a purchase, a failed payment, a renewal, an upgrade, a downgrade at renewal, a cancellation, and recovery after a failed renewal. Check that a disabled subscription does not stop a new one on the same Paystack plan, because paying again after a failed renewal starts a new one.
6. **Bring in existing restaurants.** Preview with `php artisan billing:backfill --plan=growth --until=2027-03-31`, using the agreed plan and end date. Add `--apply` to save. They start in report-only mode, so nothing is blocked.
7. **Enforce one restaurant at a time.** Review the would-be refusals in the application log, then run `php artisan billing:enforce {restaurant}` or open the restaurant in the platform dashboard. Add `--off` to return to report-only mode. Set `BILLING_NEW_RESTAURANT_ENFORCEMENT=enforce` once new restaurants should be limited from the start.

Restaurants without a billing account have no limits. Their owner can start a trial or subscribe from the Billing page without waiting for step 6, which adds the account in report-only mode. A platform suspension pauses new orders in either mode.

Run the billing tests with `php artisan test tests/Feature/Billing`. The locking tests in `ConcurrencyTest` need MySQL, and only run against a database whose name contains `test`.
