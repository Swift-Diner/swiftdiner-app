<template>
    <section class="db-card max-w-3xl" aria-labelledby="restaurant-invitations-title">
        <header class="db-card-header !flex-row !justify-between !gap-3">
            <h1 id="restaurant-invitations-title" class="db-card-title">Restaurant invitations</h1>
            <router-link :to="{ name: 'admin.dashboard' }" class="db-btn-outline">Back to dashboard</router-link>
        </header>
        <div class="db-card-body">
            <p v-if="error" class="mb-4 text-sm text-red-700" role="alert">{{ error }}</p>
            <p v-if="!loaded && busy" class="text-sm" role="status">Loading invitations…</p>
            <button v-else-if="!loaded" class="db-btn mt-4 bg-primary text-white" type="button" @click="perform(loadInvitations)">Try again</button>
            <ul v-else-if="invitations.length" class="divide-y divide-gray-200">
                <li v-for="invite in invitations" :key="invite.url" class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <span class="min-w-0 break-words font-medium text-heading">{{ invite.restaurant }}</span>
                    <button type="button" class="db-btn bg-primary text-white" :disabled="busy" @click="accept(invite.url)">Accept invitation</button>
                </li>
            </ul>
            <p v-else class="text-sm">You have no pending restaurant invitations.</p>
        </div>
    </section>
</template>

<script>
import axios from 'axios';

export default {
    data() {
        return { invitations: [], loaded: false, busy: false, error: '' };
    },
    mounted() {
        this.perform(this.loadInvitations);
    },
    methods: {
        async perform(action) {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                await action();
            } catch (error) {
                this.error = error.response?.data?.message || error.message || 'Please try again.';
            } finally {
                this.busy = false;
            }
        },
        async loadInvitations() {
            const { data } = await axios.get('restaurants');
            this.$store.commit('restaurantOverview', data);
            if (!data.restaurant_email_verified) {
                await this.$router.replace({
                    name: 'auth.workspaceEmailVerification',
                    query: { ...this.$route.query, restaurantInvitations: '1' },
                });
                return;
            }
            this.invitations = data.invitations;
            this.loaded = true;
        },
        async accept(link) {
            await this.perform(async () => {
                const endpoint = new URL(new URL(link).searchParams.get('invitation'));
                if (endpoint.origin !== new URL(axios.defaults.baseURL).origin || !/^\/api\/restaurants\/invitations\/\d+\/accept$/.test(endpoint.pathname)) {
                    throw new Error('This invitation link is invalid.');
                }
                const { data } = await axios.post(endpoint.href);
                await this.$store.dispatch('selectRestaurant', data.restaurant_id);
                window.location.assign(this.$router.resolve({ name: 'admin.dashboard' }).href);
            });
        },
    },
};
</script>
