<template>
    <PlatformLayoutComponent v-if="session && !checking" :session="session">
        <p v-if="session.mfa.enrolled && session.mfa.recovery_codes_left < 3" class="mb-5 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-heading" role="status">
            You have {{ session.mfa.recovery_codes_left }} recovery codes left.
            <router-link :to="{ name: 'platform.security' }" class="text-primary underline">Turn two-step sign-in off and on again</router-link> to get new ones.
        </p>
        <router-view v-if="allowed" />
        <p v-else class="db-card p-5 text-sm" role="alert">Your role does not include this page.</p>
    </PlatformLayoutComponent>
    <AuthLayoutComponent v-else :aside="false">
        <section v-if="error" aria-labelledby="platform-sign-in-error">
            <h1 id="platform-sign-in-error" class="auth-title">Platform admin did not open</h1>
            <p class="auth-alert" role="alert">{{ error }}</p>
            <div class="mt-7 grid justify-items-start gap-4">
                <button type="button" class="auth-primary" @click="load">Try again</button>
                <router-link :to="{ name: 'admin.dashboard' }" class="auth-link">Restaurant dashboard</router-link>
            </div>
        </section>
        <p v-else-if="!session" role="status">Loading…</p>
        <PlatformMfaComponent v-else enrolled standalone @verified="load">
            <div class="mt-6"><PlatformSignOutComponent class="auth-link" /></div>
        </PlatformMfaComponent>
    </AuthLayoutComponent>
</template>

<script>
import billingService from '../../services/billingService';
import AuthLayoutComponent from '../frontend/auth/AuthLayoutComponent.vue';
import PlatformLayoutComponent from '../layouts/platform/PlatformLayoutComponent.vue';
import PlatformMfaComponent from './PlatformMfaComponent.vue';
import PlatformSignOutComponent from './PlatformSignOutComponent.vue';

export default {
    name: 'PlatformComponent',
    components: { AuthLayoutComponent, PlatformLayoutComponent, PlatformMfaComponent, PlatformSignOutComponent },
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
