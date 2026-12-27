<template>
    <div>
        <p v-if="error" class="db-card p-5 text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-else-if="!user" class="db-card p-5 text-sm" role="status">Loading…</p>
        <div v-else class="grid grid-cols-1 gap-5">
            <section class="db-card p-5">
                <h2 class="flex flex-wrap items-center gap-3 text-lg font-semibold text-heading">
                    {{ user.name }} <span v-if="user.suspended" class="db-badge red">Suspended</span><span v-if="user.platform_staff" class="db-badge blue">Platform staff</span>
                </h2>
                <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                    <div><dt>Email</dt><dd class="font-medium text-heading">{{ user.email }} ({{ user.verified ? 'verified' : 'not verified' }})</dd></div>
                    <div><dt>Joined</dt><dd class="font-medium text-heading">{{ date(user.created_at) }}</dd></div>
                    <div><dt>Signed-in devices</dt><dd class="font-medium text-heading">{{ user.sessions }}</dd></div>
                </dl>
                <div class="mt-4 flex flex-wrap gap-3">
                    <button v-for="entry in actions" :key="entry.title" type="button" class="db-btn border border-slate-300 bg-white" :class="entry.danger ? 'text-red-700' : 'text-heading'" @click="action = entry">{{ entry.title }}</button>
                </div>
            </section>
            <section class="db-card p-5">
                <h2 class="text-lg font-semibold text-heading">Restaurants</h2>
                <p v-if="!user.restaurants.length" class="mt-2 text-sm">This account does not belong to a restaurant.</p>
                <ul v-else class="mt-2 divide-y divide-slate-200 text-sm">
                    <li v-for="restaurant in user.restaurants" :key="restaurant.id" class="flex justify-between gap-3 py-2">
                        <router-link class="text-primary underline" :to="{ name: 'platform.restaurant', params: { id: restaurant.id } }">{{ restaurant.name }}</router-link>
                        <span>{{ restaurant.role }}</span>
                    </li>
                </ul>
            </section>
        </div>
        <PlatformActionComponent v-if="action" :action="action" @close="action = null" @done="load" />
    </div>
</template>

<script>
import axios from 'axios';
import billingService from '../../services/billingService';
import PlatformActionComponent from './PlatformActionComponent.vue';

export default {
    name: 'PlatformUserComponent',
    components: { PlatformActionComponent },
    data() {
        return { user: null, error: '', action: null };
    },
    computed: {
        actions() {
            const { user } = this;
            const url = `users/${user.id}`;
            const can = permission => this.$store.getters['platform/can'](`platform.users.${permission}`);
            return [
                { show: can('recover') && !user.verified && user.active, title: 'Resend verification', url: `${url}/verification`, text: `A new verification link goes to ${user.email}.` },
                { show: can('recover') && user.active, title: 'Start recovery', url: `${url}/recovery`, text: `A recovery code goes to ${user.email}. You will not see it.` },
                { show: can('revoke-sessions'), title: 'Sign out everywhere', url: `${url}/revoke-sessions`, text: 'This person has to sign in again on every device.' },
                { show: can('suspend') && !user.suspended, title: 'Suspend account', danger: true, url: `${url}/suspend`, text: 'They are signed out now and cannot sign in to any restaurant. Their restaurants keep working.' },
                { show: can('suspend') && user.suspended, title: 'Restore account', url: `${url}/restore`, text: 'They can sign in again.' },
            ].filter(entry => entry.show);
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        date: value => billingService.date(value),
        async load() {
            try {
                this.user = (await axios.get(`platform/users/${this.$route.params.id}`)).data;
            } catch (error) {
                this.error = billingService.errors(error)[0];
            }
        },
    },
};
</script>
