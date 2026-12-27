<template>
    <div>
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-semibold text-heading">{{ quote ? title : 'Review your plan' }}</h1>
            <router-link :to="{ name: 'billing.plans' }" class="db-btn text-heading">Back to plans</router-link>
        </header>
        <p v-if="error" class="db-card mt-5 p-4 text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-if="!quote && !error" class="db-card mt-5 p-5 text-sm" role="status">Working out the price…</p>
        <div v-if="quote" class="mt-5 grid grid-cols-1 gap-5">
            <section class="db-card p-5">
                <dl class="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-2">
                    <div v-for="row in terms" :key="row.label" class="flex justify-between gap-4 border-b border-slate-100 pb-2">
                        <dt>{{ row.label }}</dt><dd class="text-end font-medium text-heading">{{ row.value }}</dd>
                    </div>
                </dl>
            </section>

            <section class="db-card p-5" aria-labelledby="change-effects">
                <h2 id="change-effects" class="text-lg font-semibold text-heading">What changes</h2>
                <p v-if="overLimit" class="mt-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-heading">
                    You use more than {{ quote.plan }} includes. Nothing is deleted, but you cannot add more of the items marked below until you are under the limit.
                </p>
                <div class="db-table-responsive mt-3">
                    <table class="db-table">
                        <thead class="db-table-head">
                            <tr>
                                <th v-for="heading in ['Limit', 'In use', 'Now', quote.plan]" :key="heading" scope="col" class="db-table-head-th">{{ heading }}</th>
                            </tr>
                        </thead>
                        <tbody class="db-table-body">
                            <tr v-for="limit in quote.limits" :key="limit.key" class="db-table-body-tr">
                                <th scope="row" class="db-table-body-td font-normal">{{ limit.label }}</th>
                                <td class="db-table-body-td">{{ number(limit.used) }}</td>
                                <td class="db-table-body-td">{{ limit.allowed === null ? 'No limit' : number(limit.allowed) }}</td>
                                <td class="db-table-body-td font-medium text-heading">
                                    {{ number(limit.new_allowed) }}
                                    <span v-if="limit.over" class="db-badge yellow ms-2">{{ number(limit.over) }} over</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-for="group in featureChanges" :key="group.title" class="mt-4 text-sm">
                    <h3 class="font-semibold text-heading">{{ group.title }}</h3>
                    <ul class="mt-1 list-inside list-disc">
                        <li v-for="feature in group.items" :key="feature">{{ feature }}</li>
                    </ul>
                </div>
            </section>

            <p v-if="!quote.payable" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-heading" role="status">Online payment is not set up for this plan yet, so you cannot subscribe for now.</p>
            <div v-else class="flex flex-wrap items-center gap-4">
                <button type="button" class="db-btn bg-primary text-white" :disabled="busy" @click="confirm">
                    {{ busy ? 'Please wait…' : immediate ? `Pay ${money(quote.amount_due)}` : 'Schedule change' }}
                </button>
                <p class="text-sm">
                    {{ immediate ? 'You pay on Paystack\'s secure page.' : 'Nothing is charged today.' }}
                    <template v-if="immediate && summary.state === 'trialing'">Your free trial ends when the paid plan starts.</template>
                </p>
            </div>
        </div>
    </div>
</template>

<script>
import axios from 'axios';
import alertService from '../../../services/alertService';
import billingService from '../../../services/billingService';

export default {
    name: 'BillingChangeComponent',
    props: { summary: { type: Object, required: true } },
    data() {
        return { quote: null, busy: false, error: '' };
    },
    computed: {
        priceId() {
            return Number(this.$route.params.price);
        },
        url() {
            return `restaurants/${this.summary.restaurant_id}/billing`;
        },
        immediate() {
            return this.quote.mode === 'now';
        },
        title() {
            return this.immediate ? `Start ${this.quote.plan}` : `Move to ${this.quote.plan}`;
        },
        terms() {
            const { quote } = this;
            return [
                { label: 'Restaurant', value: quote.restaurant_name },
                { label: 'Plan', value: quote.plan },
                { label: 'Price', value: billingService.price(quote.price) },
                { label: 'Starts', value: this.immediate ? 'As soon as your payment is confirmed' : billingService.date(quote.effective_at) },
                ...(quote.credit ? [{ label: 'Credit for unused time', value: this.money(quote.credit) }] : []),
                { label: 'Due today', value: this.money(quote.amount_due) },
                { label: 'Next renewal', value: `${this.money(quote.renewal_amount)} on ${billingService.date(quote.renews_at)}` },
                { label: 'Renewal', value: 'Automatic until you cancel' },
            ];
        },
        overLimit() {
            return this.quote.limits.some(limit => limit.over);
        },
        featureChanges() {
            return [
                { title: 'You gain', items: this.quote.features_gained },
                { title: 'You lose', items: this.quote.features_lost },
            ].filter(group => group.items.length);
        },
    },
    watch: {
        priceId() {
            if (this.$route.name === 'billing.change') this.load();
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        money(amount) {
            return billingService.money(amount, this.quote.currency);
        },
        number: value => billingService.number(value),
        async load() {
            this.quote = null;
            this.error = '';
            try {
                this.quote = await this.fetchQuote();
            } catch (error) {
                this.show(error);
            }
        },
        async fetchQuote() {
            const { data } = await axios.post(`${this.url}/quote`, { price_id: this.priceId });
            return data.quote;
        },
        async confirm() {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                if (this.immediate) {
                    const { data } = await axios.post(`${this.url}/checkout`, { price_id: this.priceId, amount: this.quote.amount_due });
                    window.location.assign(data.url);
                    return;
                }
                await axios.post(`${this.url}/change`, { price_id: this.priceId });
                await this.$store.dispatch('billing/refresh');
                alertService.success('Your plan change is scheduled.');
                await this.$router.push({ name: 'billing' });
            } catch (error) {
                this.show(error);
                if (['quote_changed', 'takes_effect_at_renewal', 'payment_required'].includes(error.response?.data?.code)) {
                    this.quote = await this.fetchQuote().catch(() => this.quote);
                }
            }
            this.busy = false;
        },
        show(error) {
            if (!axios.isCancel(error)) this.error = billingService.errors(error).join(' ');
        },
    },
};
</script>
