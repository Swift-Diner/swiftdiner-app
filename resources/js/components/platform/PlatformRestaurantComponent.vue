<template>
    <div>
        <p v-if="error" class="db-card p-5 text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-else-if="!restaurant" class="db-card p-5 text-sm" role="status">Loading…</p>
        <div v-else class="grid grid-cols-1 gap-5">
            <section class="db-card p-5">
                <h2 class="db-card-title flex flex-wrap items-center gap-3">
                    {{ restaurant.name }}
                    <span class="db-badge" :class="restaurant.suspended || ['grace', 'expired', 'none'].includes(restaurant.state) ? 'red' : 'green'">{{ stateLabel(restaurant) }}</span>
                    <span v-if="!restaurant.enforced" class="db-badge yellow">Limits reported only</span>
                </h2>
                <p v-if="restaurant.suspension" class="mt-3 rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-heading">
                    Suspended on {{ dateTime(restaurant.suspension.suspended_at) }}: {{ restaurant.suspension.reason }}
                </p>
                <p v-if="restaurant.contact_review_required" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-heading">
                    The owner changed and has not confirmed the billing contact yet.
                </p>
                <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="fact in facts" :key="fact.label"><dt>{{ fact.label }}</dt><dd class="break-words font-medium text-heading">{{ fact.value }}</dd></div>
                    <div>
                        <dt>Owner</dt>
                        <dd><router-link class="text-primary underline" :to="{ name: 'platform.user', params: { id: restaurant.owner_id } }">{{ restaurant.owner_email }}</router-link></dd>
                    </div>
                </dl>
                <div class="mt-5 flex flex-wrap gap-3">
                    <button v-for="entry in actions" :key="entry.title" type="button" class="db-btn-outline" :class="{ danger: entry.danger }" @click="open(entry)">{{ entry.title }}</button>
                    <router-link v-if="$store.getters['platform/can']('platform.settings.manage')" class="db-btn-outline primary"
                        :to="{ name: 'platform.restaurant.paymentGateways', params: { id: restaurant.id } }">Payment gateways</router-link>
                </div>
            </section>

            <section class="db-card p-5">
                <h2 class="db-card-title mb-4">Usage</h2>
                <UsageListComponent :usage="restaurant.limits" />
                <p v-if="ordersCounted !== restaurant.orders_on_record" class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-heading">
                    {{ number(restaurant.orders_on_record) }} orders are on record this month, but {{ number(ordersCounted) }} were counted.
                </p>
                <p v-if="restaurant.usage_history.length" class="mt-4 text-sm">
                    Orders by month: <span v-for="(month, index) in restaurant.usage_history" :key="month.period">{{ index ? ', ' : '' }}{{ month.period }}: {{ number(month.used) }}</span>
                </p>
            </section>

            <section v-for="table in tables" :key="table.title" class="db-card min-w-0">
                <header class="db-card-header !items-start"><h2 class="db-card-title">{{ table.title }}</h2></header>
                <p v-if="!table.rows.length" class="db-card-body text-sm">None.</p>
                <div v-else class="db-table-responsive">
                    <table class="db-table">
                        <thead class="db-table-head">
                            <tr>
                                <th v-for="column in table.columns" :key="column" scope="col" class="db-table-head-th">{{ column }}</th>
                                <th v-if="table.action" scope="col" class="db-table-head-th">Action</th>
                            </tr>
                        </thead>
                        <tbody class="db-table-body">
                            <tr v-for="row in table.rows" :key="row.id" class="db-table-body-tr">
                                <td v-for="(cell, index) in table.cells(row)" :key="index" class="db-table-body-td">{{ cell }}</td>
                                <td v-if="table.action" class="db-table-body-td">
                                    <button v-if="table.action(row)" type="button" class="text-primary underline" @click="action = table.action(row)">{{ table.action(row).button }}</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
        <PlatformActionComponent v-if="action" :action="action" @close="action = null" @done="load" />
    </div>
</template>

<script>
import axios from 'axios';
import billingService from '../../services/billingService';
import UsageListComponent from '../admin/billing/UsageListComponent.vue';
import PlatformActionComponent from './PlatformActionComponent.vue';
import { sources, stateLabel, words } from './labels';

const { date, dateTime, number } = billingService;
const money = (amount, currency) => billingService.money(amount, currency);
/** The picker has no timezone. This keeps the moment the colleague chose on their own clock. */
const moment = value => new Date(value).toISOString();

export default {
    name: 'PlatformRestaurantComponent',
    components: { PlatformActionComponent, UsageListComponent },
    data() {
        return { restaurant: null, error: '', action: null };
    },
    computed: {
        url() {
            return `restaurants/${this.restaurant.id}`;
        },
        ordersCounted() {
            return this.restaurant.limits.find(limit => limit.key === 'monthly_orders').used;
        },
        facts() {
            const { restaurant } = this;
            const { subscription, change, onboarding } = restaurant;
            const steps = { branch: 'branch', menu: 'menu', tables: 'tables', first_order: 'first order' };
            return [
                { label: 'Plan', value: subscription ? `${subscription.plan}, version ${subscription.version}` : 'None' },
                { label: 'Price', value: subscription?.price ? billingService.price(subscription.price) : subscription ? sources[subscription.source] : 'None' },
                { label: 'Access until', value: dateTime(restaurant.access_ends_at) || 'Not set' },
                { label: 'Scheduled change', value: change ? `${words(change.type)}${change.plan ? ` to ${change.plan}` : ''} on ${date(change.effective_at)} (${words(change.status).toLowerCase()})` : 'None' },
                { label: 'Billing contact', value: restaurant.contact?.contact_email || 'None' },
                { label: 'Online diner payments', value: restaurant.online_payments_approved ? 'Approved' : 'Not approved' },
                { label: 'Set up so far', value: Object.keys(steps).filter(step => onboarding[step]).map(step => steps[step]).join(', ') || 'Nothing yet' },
                { label: 'Created', value: date(restaurant.created_at) },
            ];
        },
        actions() {
            const { restaurant, url } = this;
            const { subscription, change } = restaurant;
            const can = permission => this.$store.getters['platform/can'](`platform.${permission}`);
            const managed = restaurant.state !== 'unmanaged';
            const paid = subscription?.source === 'paystack' && !subscription.ended_at;
            const until = { name: 'ends_at', label: 'Access until', type: 'datetime-local' };
            return [
                { show: can('subscriptions.extend-trial') && subscription?.source === 'trial', title: 'Extend trial', url: `${url}/trial`, fields: [{ ...until, label: 'New end of trial', hint: 'Up to 90 days from now.' }], body: values => ({ ends_at: moment(values.ends_at) }) },
                { show: can('subscriptions.assign') && managed && !paid, title: 'Assign plan', url: `${url}/assign`, text: 'Gives access without a payment until the date you choose.', plans: true, fields: [{ ...until, hint: 'Up to 366 days from now.' }], body: values => ({ plan: values.plan, ends_at: moment(values.ends_at) }) },
                { show: can('subscriptions.change') && paid && !change, title: 'Change plan', url: `${url}/change`, text: 'Takes effect at the next renewal. Nothing is charged today.', prices: true, fields: [] },
                { show: can('subscriptions.change') && paid && !change, title: 'Cancel plan', danger: true, url: `${url}/cancel`, text: 'Access continues until the end of the paid period.' },
                { show: can('subscriptions.change') && change, title: 'Undo change', url: `${url}/undo-change` },
                { show: can('events.reconcile') && managed, title: 'Refresh from Paystack', url: `${url}/refresh`, text: 'Reads the payment state again and applies anything that was missed.' },
                { show: can('overrides.grant') && managed, title: 'Grant override', url: `${url}/overrides`, override: true, body: this.overrideBody },
                { show: can('usage.correct'), title: 'Correct usage', url: `${url}/usage`, text: 'Sets the number of new orders counted this month.', fields: [{ name: 'used', label: 'New orders this month', type: 'number', min: 0, value: this.ordersCounted }] },
                { show: can('restaurants.approve-payments') && managed, title: restaurant.online_payments_approved ? 'Remove payment approval' : 'Approve online payments', url: `${url}/online-payments`, body: () => ({ approved: !restaurant.online_payments_approved }), text: restaurant.online_payments_approved ? 'Diners can no longer pay online at this restaurant.' : 'Confirm that this restaurant uses its own gateway account, and that payments, callbacks, and refunds were tested.' },
                { show: can('restaurants.rollout') && managed, title: restaurant.enforced ? 'Stop enforcing limits' : 'Enforce limits', url: `${url}/enforcement`, body: () => ({ enforcement: restaurant.enforced ? 'report' : 'enforce' }), text: restaurant.enforced ? 'Requests over the limits are recorded but allowed.' : 'New orders and additions over the plan limits are refused from now on.' },
                { show: can('restaurants.suspend') && !restaurant.suspended, title: 'Suspend restaurant', danger: true, url: `${url}/suspend`, text: 'New orders and changes stop now. Orders already placed can still be completed. Billing is not cancelled.', fields: [{ name: 'support_contact', label: 'Contact shown to the restaurant', optional: true, hint: 'Leave empty to use the standard support contact.' }] },
                { show: can('restaurants.suspend') && restaurant.suspended, title: 'Restore restaurant', url: `${url}/restore` },
            ].filter(entry => entry.show);
        },
        tables() {
            const { restaurant } = this;
            const can = permission => this.$store.getters['platform/can'](`platform.${permission}`);
            return [
                {
                    title: 'Invoices', rows: restaurant.invoices, columns: ['Date', 'Description', 'Amount', 'Refunded', 'Status', 'Reference'],
                    cells: row => [date(row.paid_at), row.description, money(row.amount, row.currency), money(row.refunded_amount, row.currency), words(row.status), row.provider_reference],
                    action: can('refunds.request') ? row => (row.amount > row.refunded_amount && row.paid_at ? {
                        title: 'Request refund', button: 'Refund', danger: true, url: `invoices/${row.id}/refund`,
                        text: `Up to ${money(row.amount - row.refunded_amount, row.currency)} can be refunded. The plan does not change.`,
                        fields: [{ name: 'amount', label: `Amount in ${row.currency}`, type: 'number', min: 0.01, max: (row.amount - row.refunded_amount) / 100, step: 0.01 }],
                        body: values => ({ amount: Math.round(values.amount * 100) }),
                    } : null) : null,
                },
                {
                    title: 'Overrides', rows: restaurant.overrides, columns: ['Limit or feature', 'Value', 'Until', 'Reason', 'Status'],
                    cells: row => [words(row.key), row.kind === 'feature' ? (row.value ? 'Included' : 'Not included') : number(row.value), dateTime(row.expires_at), row.reason, row.revoked_at ? 'Revoked' : new Date(row.expires_at) < new Date() ? 'Expired' : 'Active'],
                    action: can('overrides.grant') ? row => (!row.revoked_at && new Date(row.expires_at) > new Date() ? { title: 'Revoke override', button: 'Revoke', danger: true, url: `overrides/${row.id}/revoke` } : null) : null,
                },
                {
                    title: 'Subscriptions', rows: restaurant.history, columns: ['Plan', 'Source', 'Started', 'Paid or free until', 'Ended'],
                    cells: row => [`${row.plan}, version ${row.version}`, sources[row.source], date(row.period_start), date(row.trial_ends_at || row.period_end), date(row.ended_at)],
                },
                {
                    title: 'Plan changes', rows: restaurant.changes, columns: ['Type', 'Plan', 'Takes effect', 'Status', 'Reason', 'Outcome'],
                    cells: row => [words(row.type), row.plan, date(row.effective_at), words(row.status), row.reason, row.outcome],
                },
                {
                    title: 'Checkouts', rows: restaurant.checkouts, columns: ['Date', 'Purpose', 'Amount', 'Status', 'Outcome', 'Reference'],
                    cells: row => [dateTime(row.created_at), words(row.purpose), money(row.amount, row.currency), words(row.status), row.outcome, row.reference],
                },
                {
                    title: 'Billing events', rows: restaurant.events, columns: ['Received', 'Type', 'Status', 'Attempts', 'Outcome'],
                    cells: row => [dateTime(row.created_at), row.type, words(row.status), row.attempts, row.outcome],
                },
            ];
        },
    },
    watch: {
        '$route.params.id'(id) {
            if (id && this.$route.name === 'platform.restaurant') this.load();
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        stateLabel,
        dateTime,
        number,
        async load() {
            this.error = '';
            try {
                this.restaurant = (await axios.get(`platform/restaurants/${this.$route.params.id}`)).data;
            } catch (error) {
                this.error = billingService.errors(error)[0];
            }
        },
        /** Some actions offer choices from the plan catalogue, which is only read when one is opened. */
        async open(entry) {
            if (!entry.plans && !entry.prices && !entry.override) {
                this.action = entry;
                return;
            }
            try {
                const { data } = await axios.get('platform/plans');
                this.action = { ...entry, fields: [...this.choices(entry, data), ...(entry.fields || [])] };
            } catch (error) {
                this.error = billingService.errors(error)[0];
            }
        },
        choices(entry, { plans, features, limits }) {
            const available = plans.filter(plan => !plan.retired_at && plan.current_version_id);
            if (entry.plans) {
                return [{ name: 'plan', label: 'Plan', options: available.map(plan => ({ value: plan.code, label: plan.name })) }];
            }
            if (entry.prices) {
                const prices = available.flatMap(plan => plan.versions.find(version => version.id === plan.current_version_id).prices
                    .map(price => ({ value: price.id, label: `${plan.name}, ${billingService.price(price)}` })));
                return [{ name: 'price_id', label: 'New plan', options: prices.filter(option => option.value !== this.restaurant.subscription.price?.id) }];
            }
            return [
                { name: 'target', label: 'Limit or feature', options: [
                    ...limits.map(limit => ({ value: `limit:${limit.key}`, label: limit.label })),
                    ...features.map(feature => ({ value: `feature:${feature.key}`, label: feature.label })),
                ] },
                { name: 'value', label: 'Value', type: 'number', min: 0, hint: 'The new total for a limit. For a feature, 1 includes it and 0 removes it.' },
                { name: 'expires_at', label: 'Until', type: 'datetime-local', hint: 'Up to 366 days from now.' },
            ];
        },
        overrideBody({ target, value, expires_at: expires }) {
            const [kind, key] = target.split(':');
            return { kind, key, value: Number(value), expires_at: moment(expires) };
        },
    },
};
</script>
