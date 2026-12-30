<template>
    <section class="db-card max-w-3xl" aria-labelledby="restaurant-create-title">
        <header class="db-card-header !flex-row !justify-between !gap-3">
            <h1 id="restaurant-create-title" class="db-card-title">Create restaurant</h1>
            <router-link :to="cancelRoute" class="db-btn-outline">Cancel</router-link>
        </header>
        <div class="db-card-body">
            <ul v-if="errors.length" class="mb-4 text-sm text-red-700" role="alert">
                <li v-for="(message, index) in errors" :key="index">{{ message }}</li>
            </ul>
            <p v-if="loading" class="text-sm" role="status">Loading currencies…</p>
            <button v-else-if="!ready" type="button" class="db-btn mt-4 bg-primary text-white" @click="loadCurrencies">
                Try again
            </button>
            <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="createRestaurant">
                <h2 class="text-base font-semibold text-heading sm:col-span-2">Restaurant details</h2>
                <label>
                    <span class="db-field-title required">Restaurant name</span>
                    <input ref="restaurantName" v-model.trim="form.name" required maxlength="190" class="db-field-control">
                </label>
                <label>
                    <span class="db-field-title required">Public address</span>
                    <input v-model.trim="form.slug" required maxlength="100" pattern="[a-z0-9]+(?:-[a-z0-9]+)*"
                        placeholder="example-kitchen" class="db-field-control">
                </label>
                <label>
                    <span class="db-field-title required">Timezone</span>
                    <input v-model.trim="form.timezone" required class="db-field-control">
                </label>
                <label>
                    <span class="db-field-title required">Currency</span>
                    <select v-model="form.currency_id" required class="db-field-control">
                        <option value="">Choose a currency</option>
                        <option v-for="currency in currencies" :key="currency.id" :value="currency.id">
                            {{ currency.code }} · {{ currency.name }} ({{ currency.symbol }})
                        </option>
                    </select>
                </label>
                <h2 class="mt-3 text-base font-semibold text-heading sm:col-span-2">First branch</h2>
                <label>
                    <span class="db-field-title required">Branch name</span>
                    <input v-model.trim="form.branch.name" required maxlength="190" class="db-field-control">
                </label>
                <label>
                    <span class="db-field-title required">Street address</span>
                    <input v-model.trim="form.branch.address" required maxlength="500" class="db-field-control">
                </label>
                <label>
                    <span class="db-field-title required">City</span>
                    <input v-model.trim="form.branch.city" required maxlength="190" class="db-field-control">
                </label>
                <label>
                    <span class="db-field-title">Opening hours</span>
                    <input v-model.trim="form.branch.opening_hours" maxlength="1000" class="db-field-control">
                </label>
                <div class="mt-2 flex flex-wrap gap-3 sm:col-span-2">
                    <button type="submit" class="db-btn bg-primary text-white" :disabled="saving">
                        {{ saving ? 'Creating…' : 'Create restaurant' }}
                    </button>
                </div>
            </form>
        </div>
    </section>
</template>

<script>
import axios from 'axios';

export default {
    data() {
        return {
            loading: false,
            ready: false,
            saving: false,
            errors: [],
            currencies: [],
            form: {
                name: '',
                slug: '',
                timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
                currency_id: '',
                branch: { name: '', address: '', city: '', opening_hours: '' },
            },
        };
    },
    computed: {
        cancelRoute() {
            const { invitation } = this.$route.query;
            return invitation
                ? { name: 'restaurants.invitations', query: { invitation } }
                : { name: 'admin.dashboard' };
        },
    },
    mounted() {
        this.loadCurrencies();
    },
    methods: {
        async loadCurrencies() {
            this.loading = true;
            this.errors = [];
            try {
                const { data } = await axios.get('restaurants');
                this.$store.commit('restaurantOverview', data);
                if (!data.restaurant_email_verified) {
                    await this.$router.replace({
                        name: 'auth.workspaceEmailVerification',
                        query: { ...this.$route.query, createRestaurant: '1' },
                    });
                    return;
                }
                this.currencies = data.currencies;
                this.ready = true;
            } catch (error) {
                this.errors = [error.response?.data?.message || 'Could not load currencies. Please try again.'];
            } finally {
                this.loading = false;
            }
            await this.$nextTick();
            this.$refs.restaurantName?.focus();
        },
        async createRestaurant() {
            if (this.saving) return;
            this.saving = true;
            this.errors = [];
            try {
                const { data } = await axios.post('restaurants', this.form);
                await this.$store.dispatch('selectRestaurant', data.restaurant_id);
                window.location.assign(this.$router.resolve({ name: 'admin.dashboard' }).href);
            } catch (error) {
                const result = error.response?.data;
                this.errors = result?.errors ? Object.values(result.errors).flat() : [result?.message || 'Could not create the restaurant. Please try again.'];
            } finally {
                this.saving = false;
            }
        },
    },
};
</script>
