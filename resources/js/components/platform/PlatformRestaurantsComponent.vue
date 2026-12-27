<template>
    <PlatformListComponent url="restaurants" :filters="filters" :columns="['Restaurant', 'Owner', 'Plan', 'Status', 'Access until', 'Limits']" v-slot="{ row }">
        <td class="db-table-body-td">
            <router-link class="font-medium text-primary underline" :to="{ name: 'platform.restaurant', params: { id: row.id } }">{{ row.name }}</router-link>
            <span class="block text-xs">{{ row.slug }}</span>
        </td>
        <td class="db-table-body-td">{{ row.owner_email }}</td>
        <td class="db-table-body-td">{{ row.plan || 'None' }}</td>
        <td class="db-table-body-td">{{ stateLabel(row) }}</td>
        <td class="db-table-body-td">{{ date(row.access_ends_at) }}</td>
        <td class="db-table-body-td">{{ row.enforced ? 'Enforced' : 'Reported only' }}</td>
    </PlatformListComponent>
</template>

<script>
import billingService from '../../services/billingService';
import PlatformListComponent from './PlatformListComponent.vue';
import { plans, stateLabel, states } from './labels';

export default {
    name: 'PlatformRestaurantsComponent',
    components: { PlatformListComponent },
    data() {
        return {
            filters: [
                { name: 'search', label: 'Restaurant, address, or owner' },
                { name: 'status', label: 'Status', options: [...['trialing', 'active', 'grace', 'expired', 'none'].map(value => ({ value, label: states[value] })), { value: 'suspended', label: 'Suspended' }] },
                { name: 'plan', label: 'Plan', options: plans },
            ],
        };
    },
    methods: {
        stateLabel,
        date: value => billingService.date(value),
    },
};
</script>
