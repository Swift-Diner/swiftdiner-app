<template>
    <section class="db-card">
        <header class="db-card-header"><h2 class="db-card-title">Restaurant operations</h2></header>
        <div class="db-card-body">
            <p v-if="error" class="mb-4 text-sm text-red-700" role="alert">{{ error }}</p>
            <p v-if="!options && busy" role="status" class="text-sm">Loading settings…</p>
            <button v-else-if="!options" type="button" class="db-btn bg-primary text-white" @click="load">Try again</button>
            <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
                <label>
                    <span class="db-field-title required">Default branch</span>
                    <select v-model.number="form.site_default_branch" class="db-field-control" required>
                        <option v-for="branch in options.branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
                    </select>
                </label>
                <label>
                    <span class="db-field-title required">Currency</span>
                    <select v-model.number="form.site_default_currency" class="db-field-control" required>
                        <option v-for="currency in options.currencies" :key="currency.id" :value="currency.id">
                            {{ currency.code }} · {{ currency.name }} ({{ currency.symbol }})
                        </option>
                    </select>
                </label>
                <label>
                    <span class="db-field-title required">Timezone</span>
                    <select v-model="form.site_default_timezone" class="db-field-control" required>
                        <option v-for="timezone in timezones" :key="timezone">{{ timezone }}</option>
                    </select>
                </label>
                <label>
                    <span class="db-field-title required">Food preparation time (minutes)</span>
                    <input v-model.number="form.site_food_preparation_time" type="number" min="1" max="1440"
                        step="1" class="db-field-control" required>
                </label>
                <div class="sm:col-span-2">
                    <button type="submit" :disabled="busy" class="db-btn bg-primary text-white disabled:opacity-60">Save settings</button>
                </div>
            </form>
            <p v-if="saved" class="mt-4 text-sm text-green-700" role="status">Settings saved.</p>
        </div>
    </section>
</template>

<script>
import axios from 'axios';
import billingService from '../../../services/billingService';

const path = 'admin/setting/operations';

export default {
    data: () => ({ options: null, form: {}, busy: false, error: '', saved: false }),
    computed: {
        timezones() {
            const zones = this.options.timezones;
            return zones.includes(this.form.site_default_timezone) ? zones : [...zones, this.form.site_default_timezone];
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        async load() {
            this.busy = true;
            this.error = '';
            try {
                this.options = (await axios.get(path)).data;
                this.form = { ...this.options.settings };
            } catch (error) {
                this.error = billingService.errors(error).join(' ');
            } finally {
                this.busy = false;
            }
        },
        async save() {
            this.busy = true;
            this.saved = false;
            this.error = '';
            try {
                const { data } = await axios.put(path, this.form);
                this.form = { ...data.settings };
                this.saved = true;
                await this.$store.dispatch('frontendSetting/lists');
            } catch (error) {
                this.error = billingService.errors(error).join(' ');
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>
