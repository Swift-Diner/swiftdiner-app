<template>
    <PlatformListComponent url="audit" :filters="filters" :columns="['Time', 'Who', 'Action', 'Target', 'Reason', 'Change']" v-slot="{ row }">
        <td class="db-table-body-td">{{ dateTime(row.created_at) }}</td>
        <td class="db-table-body-td">{{ row.actor_label }}<span class="block text-xs">{{ row.ip_address }}</span></td>
        <td class="db-table-body-td">{{ words(row.action) }}<span class="block text-xs">{{ words(row.result) }}</span></td>
        <td class="db-table-body-td">
            <template v-if="row.target_type !== 'restaurant'">{{ words(row.target_type) }} {{ row.target_id }}</template>
            <router-link v-if="row.restaurant_id" class="block text-primary underline" :to="{ name: 'platform.restaurant', params: { id: row.restaurant_id } }">Restaurant {{ row.restaurant_id }}</router-link>
        </td>
        <td class="db-table-body-td">{{ row.reason }}</td>
        <td class="db-table-body-td">
            <details v-if="row.before || row.after">
                <summary class="cursor-pointer text-primary underline">Show</summary>
                <pre class="mt-2 max-w-md overflow-x-auto whitespace-pre-wrap text-xs">{{ JSON.stringify({ before: row.before, after: row.after }, null, 2) }}</pre>
                <span class="text-xs">Request {{ row.correlation_id }}</span>
            </details>
        </td>
    </PlatformListComponent>
</template>

<script>
import billingService from '../../services/billingService';
import PlatformListComponent from './PlatformListComponent.vue';
import { words } from './labels';

export default {
    name: 'PlatformAuditComponent',
    components: { PlatformListComponent },
    data() {
        return {
            filters: [
                { name: 'actor', label: 'Who' }, { name: 'action', label: 'Action' },
                { name: 'restaurant_id', label: 'Restaurant number', type: 'number' }, { name: 'user_id', label: 'User number', type: 'number' },
                { name: 'from', label: 'From', type: 'date' }, { name: 'to', label: 'To', type: 'date' }, { name: 'correlation_id', label: 'Request' },
            ],
        };
    },
    methods: { words, dateTime: billingService.dateTime },
};
</script>
