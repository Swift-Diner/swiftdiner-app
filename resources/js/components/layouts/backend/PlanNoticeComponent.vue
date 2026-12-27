<template>
    <div v-if="notice" class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border p-3 text-sm text-heading"
        :class="notice.urgent ? 'border-red-300 bg-red-50' : 'border-amber-300 bg-amber-50'" :role="notice.urgent ? 'alert' : 'status'">
        <p class="min-w-0 flex-1 basis-64">
            {{ notice.text }}
            <template v-if="notice.action && !owner">Ask the restaurant owner to review the plan.</template>
        </p>
        <router-link v-if="notice.action && owner && !$route.path.startsWith('/billing')" :to="{ name: notice.action.route }" class="db-btn bg-primary text-white">
            {{ notice.action.label }}
        </router-link>
        <button v-if="notice.dismiss" type="button" class="fa-solid fa-xmark p-2" aria-label="Dismiss" @click="$store.commit('billing/clearDenial')"></button>
    </div>
</template>

<script>
import billingService from '../../../services/billingService';

const SOON = 3 * 24 * 60 * 60 * 1000;
const plans = { route: 'billing.plans', label: 'View plans' };
const billing = { route: 'billing', label: 'Open billing' };

/** One message at a time: what was just refused, then whatever most affects today's work. */
export default {
    name: 'PlanNoticeComponent',
    computed: {
        owner() {
            return this.$store.getters.authRestaurantOwner;
        },
        summary() {
            return this.$store.getters['billing/summary'];
        },
        notice() {
            const denial = this.$store.getters['billing/denial'];
            if (denial) {
                const resets = denial.resets_at ? ` The count resets on ${billingService.utcDate(denial.resets_at)}.` : '';
                return { text: denial.message + resets, urgent: true, dismiss: true, action: denial.action === 'contact_support' ? null : plans };
            }
            // Guests can see this screen, so it only ever shows a refusal.
            if (!this.summary || this.$route.path.includes('order-status-screen')) return null;
            return this.standing(this.summary) || this.ending(this.summary) || this.orders(this.summary);
        },
    },
    watch: {
        '$route.path'() {
            this.$store.commit('billing/clearDenial');
        },
    },
    methods: {
        standing(summary) {
            if (summary.suspended) {
                const contact = summary.support_contact ? ` Contact ${summary.support_contact}.` : ' Contact support.';
                return { text: `This restaurant is suspended. New orders are paused, and existing orders can still be completed.${contact}`, urgent: true };
            }
            if (!summary.open) {
                return { text: 'This restaurant has no active plan. New orders are paused, and existing orders can still be completed.', urgent: true, action: plans };
            }
            return null;
        },
        ending({ state, enforced, access_ends_at: endsAt }) {
            if (!endsAt || !enforced) return null;
            if (state === 'grace') {
                return { text: `The last renewal payment did not go through. Access continues until ${billingService.dateTime(endsAt)}.`, urgent: true, action: billing };
            }
            if (state === 'trialing' && new Date(endsAt) - Date.now() < SOON) {
                return { text: `Your free trial ends on ${billingService.dateTime(endsAt)}. Choose a plan to keep taking orders.`, action: plans };
            }
            return null;
        },
        orders({ usage, accepts_orders: accepts }) {
            const orders = usage.find(entry => entry.key === 'monthly_orders');
            if (!orders?.allowed || orders.used < orders.allowed * 0.8) return null;
            const count = `${billingService.number(orders.used)} of ${billingService.number(orders.allowed)} new orders used this month.`;
            return {
                text: `${count}${accepts ? '' : ' New orders are paused.'} The count resets on ${billingService.utcDate(orders.resets_at)}.`,
                urgent: !accepts, action: plans,
            };
        },
    },
};
</script>
