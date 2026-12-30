<template>
    <p v-if="error" class="db-card p-5 text-sm text-red-700" role="alert">{{ error }}</p>
    <p v-else-if="!data" class="text-sm" role="status">Loading…</p>
    <div v-else class="grid grid-cols-1 gap-5 xl:grid-cols-3">
        <dl class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:col-span-3 xl:grid-cols-4">
            <div class="db-card db-card-body">
                <dt class="text-sm">Recurring revenue per month</dt>
                <dd v-if="!data.recurring_revenue.length" class="mt-1 text-2xl font-semibold tabular-nums text-heading">None yet</dd>
                <dd v-for="entry in data.recurring_revenue" :key="entry.currency" class="mt-1 text-2xl font-semibold tabular-nums text-heading">{{ money(entry.monthly_amount, entry.currency) }}</dd>
                <dd class="mt-1 text-xs">SwiftDinner fees only. Yearly plans are spread over 12 months.</dd>
            </div>
            <div v-for="figure in figures" :key="figure.label" class="db-card db-card-body">
                <dt class="text-sm">{{ figure.label }}</dt>
                <dd class="mt-1 text-2xl font-semibold tabular-nums text-heading">{{ number(figure.value) }}</dd>
                <dd class="mt-1 text-xs"><router-link :to="figure.to" class="text-primary underline">{{ figure.link }}</router-link></dd>
            </div>
        </dl>

        <section class="db-card min-w-0 xl:col-span-2">
            <header class="db-card-header !items-start"><h2 class="db-card-title">Needs attention</h2></header>
            <p v-if="!attention.length" class="db-card-body text-sm">Nothing right now.</p>
            <ul v-else class="divide-y divide-slate-200">
                <li v-for="item in attention" :key="item.label" class="flex items-center justify-between gap-4 px-5 py-3 text-sm">
                    <span class="flex items-center gap-3 text-heading"><b class="db-badge red tabular-nums">{{ number(item.value) }}</b>{{ item.label }}</span>
                    <router-link v-if="item.to" :to="item.to" class="flex-shrink-0 text-primary underline">Review</router-link>
                </li>
            </ul>
        </section>

        <section class="db-card min-w-0">
            <header class="db-card-header !items-start"><h2 class="db-card-title">Next 7 days</h2></header>
            <ul class="divide-y divide-slate-200">
                <li v-for="item in upcoming" :key="item.label">
                    <router-link :to="item.to" class="flex items-center justify-between gap-4 px-5 py-3 text-sm text-heading hover:bg-primary/5">
                        {{ item.label }}<b class="font-semibold">{{ number(item.value) }}</b>
                    </router-link>
                </li>
            </ul>
        </section>

        <section class="db-card min-w-0 xl:col-span-2">
            <header class="db-card-header !items-start"><h2 class="db-card-title">Newest restaurants</h2></header>
            <p v-if="!data.newest.length" class="db-card-body text-sm">No restaurants have signed up yet.</p>
            <div v-else class="db-table-responsive">
                <table class="db-table">
                    <thead class="db-table-head"><tr><th v-for="column in ['Restaurant', 'Owner', 'Plan', 'Status', 'Joined']" :key="column" scope="col" class="db-table-head-th">{{ column }}</th></tr></thead>
                    <tbody class="db-table-body">
                        <tr v-for="row in data.newest" :key="row.id" class="db-table-body-tr">
                            <td class="db-table-body-td"><router-link class="font-medium text-primary underline" :to="{ name: 'platform.restaurant', params: { id: row.id } }">{{ row.name }}</router-link></td>
                            <td class="db-table-body-td">{{ row.owner_email }}</td>
                            <td class="db-table-body-td">{{ row.plan || 'None' }}</td>
                            <td class="db-table-body-td">{{ stateLabel(row) }}</td>
                            <td class="db-table-body-td">{{ date(row.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="db-card min-w-0">
            <header class="db-card-header !items-start"><h2 class="db-card-title">Restaurants by plan</h2></header>
            <div class="db-table-responsive">
                <table class="db-table">
                    <thead class="db-table-head"><tr><th v-for="column in ['Plan', 'Paid', 'Trial', 'Assigned']" :key="column" scope="col" class="db-table-head-th">{{ column }}</th></tr></thead>
                    <tbody class="db-table-body">
                        <tr v-for="plan in data.plans" :key="plan.code" class="db-table-body-tr">
                            <th scope="row" class="db-table-body-td text-left font-medium text-heading">{{ plan.name }}</th>
                            <td class="db-table-body-td">{{ number(plan.paystack) }}</td>
                            <td class="db-table-body-td">{{ number(plan.trial) }}</td>
                            <td class="db-table-body-td">{{ number(plan.platform) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="db-card p-5 xl:col-span-3">
            <h2 class="db-card-title">Rollout</h2>
            <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div v-for="fact in rollout" :key="fact.label"><dt>{{ fact.label }}</dt><dd class="mt-0.5 font-semibold text-heading">{{ fact.value }}</dd></div>
            </dl>
        </section>
    </div>
</template>

<script>
import axios from 'axios';
import billingService from '../../services/billingService';
import { stateLabel } from './labels';

const list = (name, query) => ({ name: `platform.${name}`, query });
/** Events are normally handled within seconds, so a longer wait means the queue worker is not running. */
const SLOW_MINUTES = 15;

export default {
    name: 'PlatformOverviewComponent',
    data() {
        return { data: null, error: '' };
    },
    computed: {
        figures() {
            const { restaurants: counts } = this.data;
            return [
                { label: 'Paying restaurants', value: counts.paying, to: list('subscriptions', { source: 'paystack', status: 'active' }), link: 'View subscriptions' },
                { label: 'On a free trial', value: counts.trialing, to: list('subscriptions', { status: 'trialing' }), link: 'View trials' },
                { label: 'All restaurants', value: counts.total, to: list('restaurants'), link: 'View restaurants' },
            ];
        },
        attention() {
            const { restaurants: counts, health } = this.data;
            const wait = health.oldest_waiting_event_minutes;
            return [
                { label: 'Restaurants with a failed payment', value: counts.failed_payments, to: list('restaurants', { status: 'grace' }) },
                { label: 'Payments that do not match their checkout', value: health.payments_in_review, to: list('checkouts', { status: 'review' }) },
                { label: 'Renewals not set up at Paystack', value: health.renewals_not_set_up, to: list('subscriptions', { focus: 'setup' }) },
                { label: 'Billing events that failed or matched nothing', value: health.unresolved_events, to: list('events', { status: 'unresolved' }) },
                { label: 'Minutes the oldest billing event has waited. Check the queue worker.', value: wait >= SLOW_MINUTES ? wait : 0, to: list('events', { status: 'received' }) },
                { label: 'Restaurants with more orders than were counted', value: health.usage_discrepancies },
                { label: 'Suspended restaurants', value: counts.suspended, to: list('restaurants', { status: 'suspended' }) },
            ].filter(item => item.value);
        },
        upcoming() {
            const { restaurants: counts } = this.data;
            return [
                { label: 'Trials ending', value: counts.trials_ending, to: list('subscriptions', { focus: 'trial_ending' }) },
                { label: 'Renewals', value: counts.renewals_due, to: list('subscriptions', { focus: 'renewing' }) },
                { label: 'Cancellations scheduled, any date', value: counts.cancellations, to: list('subscriptions', { focus: 'cancelling' }) },
            ];
        },
        rollout() {
            const { restaurants: counts, health } = this.data;
            return [
                { label: 'Restaurants with access', value: this.number(counts.with_access) },
                { label: 'Limits reported, not enforced', value: this.number(counts.report_only) },
                { label: 'Without a billing account', value: this.number(counts.without_account) },
                { label: 'Checkouts completed in 30 days', value: `${this.number(health.checkouts_completed)} of ${this.number(health.checkouts_started)}` },
            ];
        },
    },
    async mounted() {
        try {
            this.data = (await axios.get('platform/overview')).data;
        } catch (error) {
            this.error = billingService.errors(error)[0];
        }
    },
    methods: {
        stateLabel,
        number: billingService.number,
        date: value => billingService.date(value),
        money: (amount, currency) => billingService.money(amount, currency),
    },
};
</script>
