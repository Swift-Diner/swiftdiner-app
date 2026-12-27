<template>
    <PlatformLayoutComponent v-if="session && !checking" :session="session">
        <p v-if="session.mfa.enrolled && session.mfa.recovery_codes_left < 3" class="mb-5 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-heading" role="status">
            You have {{ session.mfa.recovery_codes_left }} recovery codes left.
            <router-link :to="{ name: 'platform.security' }" class="text-primary underline">Turn two-step sign-in off and on again</router-link> to get new ones.
        </p>
        <router-view v-if="allowed" />
        <p v-else class="db-card p-5 text-sm" role="alert">Your role does not include this page.</p>
    </PlatformLayoutComponent>
    <main v-else class="platform grid min-h-screen place-items-center p-4">
        <div v-if="error" class="db-card w-full max-w-lg p-6" role="alert">
            <h1 class="text-lg font-semibold text-heading">Platform admin did not open</h1>
            <p class="mt-2 text-sm">{{ error }}</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="button" class="db-btn bg-primary text-white" @click="load">Try again</button>
                <router-link :to="{ name: 'admin.dashboard' }" class="db-btn text-heading">Restaurant dashboard</router-link>
            </div>
        </div>
        <p v-else-if="!session" class="text-sm" role="status">Loading…</p>
        <div v-else class="w-full max-w-lg">
            <PlatformMfaComponent enrolled @verified="load" />
            <PlatformSignOutComponent class="mt-4 text-sm text-primary underline" />
        </div>
    </main>
</template>

<script>
import billingService from '../../services/billingService';
import PlatformLayoutComponent from '../layouts/platform/PlatformLayoutComponent.vue';
import PlatformMfaComponent from './PlatformMfaComponent.vue';
import PlatformSignOutComponent from './PlatformSignOutComponent.vue';

export default {
    name: 'PlatformComponent',
    components: { PlatformLayoutComponent, PlatformMfaComponent, PlatformSignOutComponent },
    data() {
        return { error: '' };
    },
    computed: {
        session() {
            return this.$store.getters['platform/session'];
        },
        /** Two-step sign-in is optional, but anyone who turned it on must pass it. */
        checking() {
            return this.session.mfa.enrolled && !this.session.mfa.verified;
        },
        allowed() {
            const { permission } = this.$route.meta;
            return !permission || this.$store.getters['platform/can'](permission);
        },
    },
    mounted() {
        this.load();
    },
    beforeUnmount() {
        this.$store.commit('platform/session', null);
    },
    methods: {
        async load() {
            this.error = '';
            try {
                await this.$store.dispatch('platform/load');
            } catch (error) {
                this.error = billingService.errors(error, 'Please try again.')[0];
            }
        },
    },
};
</script>
