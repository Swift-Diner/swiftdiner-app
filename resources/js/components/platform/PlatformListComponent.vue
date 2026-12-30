<template>
    <div class="db-card">
        <form class="db-card-header !flex-row !items-end !justify-start !gap-3" role="search" @submit.prevent="apply">
            <label v-for="filter in filters" :key="filter.name" class="w-full min-w-0 sm:w-auto">
                <span class="db-field-title">{{ filter.label }}</span>
                <select v-if="filter.options" v-model="values[filter.name]" class="db-field-control sm:min-w-36">
                    <option value="">{{ filter.any || 'Any' }}</option>
                    <option v-for="option in filter.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <input v-else v-model.trim="values[filter.name]" :type="filter.type || 'search'" class="db-field-control">
            </label>
            <button type="submit" class="db-btn bg-primary text-white">Search</button>
        </form>
        <p v-if="error" class="db-card-body text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-else-if="!result" class="db-card-body text-sm" role="status">Loading…</p>
        <p v-else-if="!result.data.length" class="db-card-body text-sm" role="status">Nothing matches these filters.</p>
        <template v-else>
            <div class="db-table-responsive">
                <table class="db-table">
                    <thead class="db-table-head">
                        <tr><th v-for="column in columns" :key="column" scope="col" class="db-table-head-th">{{ column }}</th></tr>
                    </thead>
                    <tbody class="db-table-body">
                        <tr v-for="row in result.data" :key="row.id" class="db-table-body-tr"><slot :row="row" /></tr>
                    </tbody>
                </table>
            </div>
            <nav v-if="result.last_page > 1" class="db-card-body flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 text-sm" aria-label="Pages">
                <button type="button" class="db-btn-outline disabled:opacity-40" :disabled="result.current_page <= 1" @click="go(result.current_page - 1)">Previous</button>
                <span>Page {{ result.current_page }} of {{ result.last_page }}</span>
                <button type="button" class="db-btn-outline disabled:opacity-40" :disabled="result.current_page >= result.last_page" @click="go(result.current_page + 1)">Next</button>
            </nav>
        </template>
    </div>
</template>

<script>
import axios from 'axios';
import billingService from '../../services/billingService';

/** A searchable, paged table. Filters live in the address, so a search can be shared and survives Back. */
export default {
    name: 'PlatformListComponent',
    props: {
        url: { type: String, required: true },
        filters: { type: Array, required: true },
        columns: { type: Array, required: true },
    },
    data() {
        return { values: {}, result: null, error: '', request: 0 };
    },
    watch: {
        '$route.query': { immediate: true, handler: 'load' },
    },
    methods: {
        apply() {
            const query = Object.fromEntries(Object.entries(this.values).filter(([, value]) => value !== ''));
            if (JSON.stringify(query) === JSON.stringify(this.$route.query)) this.load();
            else this.$router.push({ query });
        },
        go(page) {
            this.$router.push({ query: { ...this.$route.query, page } });
        },
        async load() {
            const { query } = this.$route;
            this.values = Object.fromEntries(this.filters.map(filter => [filter.name, query[filter.name] || '']));
            const request = this.request += 1;
            this.error = '';
            try {
                const params = Object.fromEntries(['page', ...this.filters.map(filter => filter.name)].filter(name => query[name]).map(name => [name, query[name]]));
                const { data } = await axios.get(`platform/${this.url}`, { params });
                // A slow earlier search must not replace a newer one.
                if (request === this.request) this.result = data;
            } catch (error) {
                if (request === this.request) this.error = billingService.errors(error).join(' ');
            }
        },
    },
};
</script>
