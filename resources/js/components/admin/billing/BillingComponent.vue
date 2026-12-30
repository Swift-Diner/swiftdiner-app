<template>
    <section>
        <div v-if="error" class="db-card p-5" role="alert">
            <p class="text-sm text-red-700">{{ error }}</p>
            <button type="button" class="db-btn mt-4 bg-primary text-white" @click="prepare">Try again</button>
        </div>
        <p v-else-if="ready && !restaurantId" class="db-card p-5 text-sm">Select a restaurant from the sidebar to see its billing.</p>
        <p v-else-if="!ready || !summary" class="db-card p-5 text-sm" role="status">Loading billing…</p>
        <router-view v-else-if="summary.is_owner" :summary="summary" />
        <div v-else class="db-card">
            <header class="db-card-header !items-start"><h1 class="db-card-title">Plan limits</h1></header>
            <div class="db-card-body">
                <p class="text-sm">The restaurant owner manages the plan. Ask them if you need more room.</p>
                <UsageListComponent class="mt-5" :usage="summary.usage" :counts-only="!summary.open" />
            </div>
        </div>
    </section>
</template>

<script>
import axios from 'axios';
import appService from '../../../services/appService';
import billingService from '../../../services/billingService';
import { routes } from '../../../router';
import UsageListComponent from './UsageListComponent.vue';

/** Settles which restaurant a billing page is about, then loads that restaurant's billing. */
export default {
    name: 'BillingComponent',
    components: { UsageListComponent },
    data() {
        return { ready: false, error: '' };
    },
    computed: {
        restaurantId() {
            return this.$store.getters.authRestaurantId;
        },
        summary() {
            return this.$store.getters['billing/summary'];
        },
    },
    mounted() {
        this.prepare();
    },
    methods: {
        async prepare() {
            this.error = '';
            this.ready = false;
            try {
                await this.$store.dispatch('restaurantReady');
                const target = await this.linkedRestaurant();
                if (target && target !== this.restaurantId) {
                    // Selecting another restaurant reopens this page with that restaurant's data.
                    await this.$store.dispatch('selectRestaurant', target);
                    appService.recursiveRouter(routes, this.$store.getters.authPermission);
                    return;
                }
                if (this.$route.query.restaurant) {
                    await this.$router.replace({ name: this.$route.name, params: this.$route.params, hash: this.$route.hash });
                }
                await this.$store.dispatch('billing/refresh');
                this.ready = true;
            } catch (error) {
                if (!axios.isCancel(error)) this.error = this.explain(error);
            }
        },
        /** Emails name the restaurant in the link. Payment returns only carry the payment reference. */
        async linkedRestaurant() {
            const { reference } = this.$route.params;
            if (reference) {
                const { data } = await axios.get(`billing/checkouts/${encodeURIComponent(reference)}`);
                return data.restaurant_id;
            }
            return Number(this.$route.query.restaurant) || null;
        },
        explain(error) {
            if ([403, 404].includes(error.response?.status)) {
                return 'You cannot open this billing page. Check that you are signed in as the restaurant owner.';
            }
            return billingService.errors(error, 'Billing could not be loaded. Check your connection.')[0];
        },
    },
};
</script>
