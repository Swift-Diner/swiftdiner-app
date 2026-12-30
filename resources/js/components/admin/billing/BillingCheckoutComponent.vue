<template>
    <section class="db-card max-w-xl" aria-live="polite">
        <header class="db-card-header !items-start">
            <h1 class="db-card-title">{{ view.title }}</h1>
        </header>
        <div class="db-card-body">
            <p class="text-sm">{{ view.text }}</p>
            <dl v-if="checkout" class="mt-4 grid gap-2 text-sm">
                <div v-for="row in rows" :key="row.label" class="flex justify-between gap-4 border-b border-slate-100 pb-2">
                    <dt>{{ row.label }}</dt><dd class="break-all text-end font-medium text-heading">{{ row.value }}</dd>
                </div>
            </dl>
            <p v-if="error" class="mt-4 text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="mt-5 flex flex-wrap gap-3">
                <button v-if="waiting && !polling" type="button" class="db-btn bg-primary text-white" @click="start">Check again</button>
                <router-link v-if="view.retry" :to="{ name: 'billing.plans' }" class="db-btn bg-primary text-white">Choose a plan</router-link>
                <router-link :to="{ name: 'billing' }" class="db-btn-outline">Go to billing</router-link>
            </div>
        </div>
    </section>
</template>

<script>
import axios from 'axios';
import billingService from '../../../services/billingService';

const ATTEMPTS = 12;
const PAUSE = 4000;

/** Reports what the server has confirmed. Opening this page never grants anything by itself. */
export default {
    name: 'BillingCheckoutComponent',
    props: { summary: { type: Object, required: true } },
    data() {
        return { checkout: null, polling: false, attempts: 0, timer: null, error: '' };
    },
    computed: {
        waiting() {
            return !this.checkout || this.checkout.status === 'pending';
        },
        rows() {
            const { checkout } = this;
            return [
                { label: 'Restaurant', value: checkout.restaurant_name },
                { label: 'Plan', value: checkout.plan },
                { label: 'Amount', value: billingService.money(checkout.amount, checkout.currency) },
                { label: 'Reference', value: checkout.reference },
            ];
        },
        view() {
            return {
                completed: { title: 'Payment confirmed', text: `${this.checkout?.plan} is active for ${this.checkout?.restaurant_name}.` },
                review: { title: 'We are checking your payment', text: 'Your money was received, but it does not match the request. Our team will review it. Please do not pay again.' },
                failed: { title: 'Payment not completed', text: 'The payment did not go through and your current access has not changed.', retry: true },
                expired: { title: 'This checkout has expired', text: 'No payment was received in time and your current access has not changed.', retry: true },
                superseded: { title: 'This checkout was replaced', text: 'You started another checkout after this one.', retry: true },
            }[this.checkout?.status] || {
                title: 'Confirming your payment',
                text: this.polling ? 'This usually takes a few seconds. Your current access stays as it is.'
                    : 'Paystack has not confirmed the payment yet. You can leave this page. We will apply the plan when it is confirmed.',
            };
        },
    },
    mounted() {
        this.start();
    },
    beforeUnmount() {
        clearTimeout(this.timer);
        this.polling = false;
    },
    methods: {
        start() {
            this.attempts = 0;
            this.polling = true;
            this.check();
        },
        async check() {
            this.error = '';
            try {
                const { data } = await axios.get(`restaurants/${this.summary.restaurant_id}/billing/checkout/${encodeURIComponent(this.$route.params.reference)}`);
                this.checkout = data;
                if (!this.waiting) {
                    this.polling = false;
                    await this.$store.dispatch('billing/refresh').catch(() => {});
                    return;
                }
            } catch (error) {
                if (axios.isCancel(error)) return;
                this.error = billingService.errors(error, 'We could not check the payment just now.').join(' ');
            }
            if (!this.polling) return;
            this.attempts += 1;
            if (this.attempts < ATTEMPTS) this.timer = setTimeout(this.check, PAUSE);
            else this.polling = false;
        },
    },
};
</script>
