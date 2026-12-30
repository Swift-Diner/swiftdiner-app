<template>
    <section id="plans" ref="section" class="scroll-mt-24" aria-labelledby="billing-plans">
        <header class="db-card db-card-header !items-start !justify-start sm:!items-center sm:!justify-between">
            <div>
                <h2 id="billing-plans" class="db-card-title">Plans</h2>
                <p class="mt-1 text-sm">Limits cover all branches of {{ summary.restaurant_name }}.</p>
            </div>
            <fieldset v-if="onSale" class="inline-flex rounded-lg border border-gray-200 p-1">
                <legend class="sr-only">Billing interval</legend>
                <label v-for="option in intervals" :key="option.value" class="cursor-pointer rounded-md px-4 py-2 text-sm focus-within:outline focus-within:outline-2 focus-within:outline-primary"
                    :class="interval === option.value ? 'bg-primary font-semibold text-white' : 'text-heading'">
                    <input v-model="interval" type="radio" name="interval" :value="option.value" class="sr-only">{{ option.label }}
                </label>
            </fieldset>
        </header>
        <p v-if="error" class="db-card mt-4 p-5 text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-else-if="!plans" class="db-card mt-4 p-5 text-sm" role="status">Loading plans…</p>
        <template v-else>
            <p v-if="!onSale" class="db-card mt-4 p-4 text-sm" role="status">
                Prices have not been published yet, so you cannot subscribe for now.
                {{ offer ? 'You can compare the plans and start a free trial.' : 'You can compare what each plan includes.' }}
            </p>
            <ul class="mt-4 grid grid-cols-1 gap-5 md:grid-cols-2 xl:grid-cols-3">
                <li v-for="plan in plans" :key="plan.code" class="db-card db-card-body flex min-w-0 flex-col" :class="{ 'ring-1 ring-inset ring-primary': plan.is_current }">
                    <h3 class="db-card-title flex flex-wrap items-center justify-between gap-2">
                        {{ plan.name }} <span v-if="plan.is_current" class="db-badge blue">Your plan</span>
                    </h3>
                    <p v-if="plan.description" class="mt-1 text-sm">{{ plan.description }}</p>
                    <div class="my-4 grid grid-cols-1 gap-3">
                        <div v-for="price in pricesOf(plan)" :key="price.id">
                            <p class="text-2xl font-semibold tabular-nums text-heading">{{ money(price.amount, price.currency) }}</p>
                            <p class="text-sm">per {{ price.interval === 'annually' ? 'year' : 'month' }}<template v-if="saving(plan, price)">, {{ saving(plan, price) }}% less than paying monthly</template></p>
                            <p v-if="price.is_current && !renewable" class="mt-3 text-sm font-medium text-heading">You are on this plan.</p>
                            <router-link v-else :to="{ name: 'billing.change', params: { price: price.id } }" class="db-btn mt-3 w-full bg-primary text-center text-white">
                                {{ label(plan, price) }}
                            </router-link>
                        </div>
                        <p v-if="onSale && !pricesOf(plan).length" class="text-sm">Not available with this billing interval.</p>
                        <button v-if="offer?.plan_code === plan.code" type="button" class="db-btn-outline primary w-full" @click="$emit('trial')">
                            Start {{ offer.days }}-day free trial
                        </button>
                    </div>
                    <h4 class="text-sm font-semibold text-heading">Limits</h4>
                    <ul class="mt-1 text-sm">
                        <li v-for="limit in plan.limits" :key="limit.key" class="flex justify-between gap-3 border-b border-slate-100 py-1.5">
                            <span>{{ limit.key === 'monthly_orders' ? 'New orders per month' : limit.label }}</span><span class="font-medium text-heading">{{ number(limit.value) }}</span>
                        </li>
                    </ul>
                    <h4 class="mt-4 text-sm font-semibold text-heading">Features</h4>
                    <ul class="mt-1 text-sm">
                        <li v-for="feature in plan.features" :key="feature.key" class="flex items-center gap-2 py-1" :class="{ 'text-heading': feature.included }">
                            <i class="fa-solid w-4 text-xs" :class="feature.included ? 'fa-check text-green-700' : 'fa-minus'" aria-hidden="true"></i>
                            {{ feature.included ? feature.label : `${feature.label} (not included)` }}
                        </li>
                    </ul>
                </li>
            </ul>
            <p class="mt-4 text-sm">QR menus, table orders, the dashboard, and recording payments by hand are part of every plan. Online diner payments also need an approved payment gateway.</p>
        </template>
    </section>
</template>

<script>
import axios from 'axios';
import billingService from '../../../services/billingService';

export default {
    name: 'PlanPickerComponent',
    props: { summary: { type: Object, required: true } },
    emits: ['trial'],
    data() {
        return {
            plans: null,
            error: '',
            interval: this.summary.subscription?.price?.interval || 'monthly',
            intervals: [{ value: 'monthly', label: 'Monthly' }, { value: 'annually', label: 'Yearly' }],
        };
    },
    computed: {
        offer() {
            return this.summary.trial_offer;
        },
        onSale() {
            return Boolean(this.plans?.some(plan => plan.prices.length));
        },
        /** After a failed or ended renewal, the same plan can be bought again. */
        renewable() {
            return ['grace', 'expired', 'none'].includes(this.summary.state);
        },
    },
    async mounted() {
        try {
            const { data } = await axios.get(`restaurants/${this.summary.restaurant_id}/billing/plans`);
            this.plans = data.plans;
        } catch (error) {
            if (!axios.isCancel(error)) this.error = billingService.errors(error, 'Plans could not be loaded.').join(' ');
        }
        if (this.$route.hash === '#plans') {
            await this.$nextTick();
            this.$refs.section?.scrollIntoView();
        }
    },
    methods: {
        money: (amount, currency) => billingService.money(amount, currency),
        number: value => billingService.number(value),
        pricesOf(plan) {
            return plan.prices.filter(price => price.interval === this.interval);
        },
        saving(plan, price) {
            const monthly = price.interval === 'annually' && plan.prices.find(other => other.interval === 'monthly' && other.currency === price.currency);
            return monthly ? Math.max(0, Math.floor((1 - price.amount / (monthly.amount * 12)) * 100)) : 0;
        },
        label(plan, price) {
            if (price.is_current) return 'Pay again';
            if (this.renewable || !this.summary.subscription?.price) return `Subscribe to ${plan.name}`;
            return plan.is_current ? `Switch to ${price.interval === 'annually' ? 'yearly' : 'monthly'}` : `Switch to ${plan.name}`;
        },
    },
};
</script>
