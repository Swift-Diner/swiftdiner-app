<template>
    <div>
        <PlatformListComponent :key="version" url="events" :filters="filters" :columns="['Received', 'Type', 'Restaurant', 'Status', 'Attempts', 'Outcome', 'Action']" v-slot="{ row }">
            <td class="db-table-body-td">{{ dateTime(row.created_at) }}</td>
            <td class="db-table-body-td">{{ row.type }}<span class="block text-xs">{{ row.reference }}</span></td>
            <td class="db-table-body-td">
                <router-link v-if="row.restaurant_id" class="text-primary underline" :to="{ name: 'platform.restaurant', params: { id: row.restaurant_id } }">{{ row.restaurant_id }}</router-link>
                <template v-else>Not matched</template>
            </td>
            <td class="db-table-body-td">{{ words(row.status) }}</td>
            <td class="db-table-body-td">{{ row.attempts }}</td>
            <td class="db-table-body-td">{{ row.outcome }}</td>
            <td class="db-table-body-td">
                <button v-if="canRetry && row.status !== 'processed'" type="button" class="text-primary underline" @click="action = { title: 'Retry event', button: 'Retry', url: `events/${row.id}/retry`, text: 'Reads the current state from Paystack and applies it. Running it twice changes nothing.' }">Retry</button>
            </td>
        </PlatformListComponent>
        <PlatformActionComponent v-if="action" :action="action" @close="action = null" @done="version += 1" />
    </div>
</template>

<script>
import billingService from '../../services/billingService';
import PlatformActionComponent from './PlatformActionComponent.vue';
import PlatformListComponent from './PlatformListComponent.vue';
import { words } from './labels';

export default {
    name: 'PlatformEventsComponent',
    components: { PlatformActionComponent, PlatformListComponent },
    data() {
        return {
            action: null,
            version: 0,
            filters: [
                { name: 'status', label: 'Status', options: [{ value: 'unresolved', label: 'Needs attention' }, ...['received', 'processing', 'processed', 'unmatched', 'failed'].map(value => ({ value, label: words(value) }))] },
                { name: 'restaurant_id', label: 'Restaurant number', type: 'number' },
            ],
        };
    },
    computed: {
        canRetry() {
            return this.$store.getters['platform/can']('platform.events.reconcile');
        },
    },
    methods: { words, dateTime: billingService.dateTime },
};
</script>
