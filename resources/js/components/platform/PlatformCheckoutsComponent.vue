<template>
    <PlatformListComponent url="checkouts" :filters="filters" :columns="['Started', 'Restaurant', 'Purpose', 'Amount', 'Status', 'Outcome', 'Reference']" v-slot="{ row }">
        <td class="db-table-body-td">{{ dateTime(row.created_at) }}</td>
        <td class="db-table-body-td"><router-link class="font-medium text-primary underline" :to="{ name: 'platform.restaurant', params: { id: row.restaurant_id } }">{{ row.restaurant }}</router-link></td>
        <td class="db-table-body-td">{{ words(row.purpose) }}<span v-if="row.plan" class="block text-xs">{{ row.plan }}</span></td>
        <td class="db-table-body-td">{{ money(row.amount, row.currency) }}</td>
        <td class="db-table-body-td">{{ checkouts[row.status] }}</td>
        <td class="db-table-body-td">{{ row.outcome }}</td>
        <td class="db-table-body-td">{{ row.reference }}</td>
    </PlatformListComponent>
</template>

<script>
import billingService from '../../services/billingService';
import PlatformListComponent from './PlatformListComponent.vue';
import { words } from './labels';

const checkouts = { pending: 'Waiting for payment', completed: 'Completed', failed: 'Failed', expired: 'Expired', superseded: 'Replaced', review: 'Needs review' };

export default {
    name: 'PlatformCheckoutsComponent',
    components: { PlatformListComponent },
    data() {
        return {
            checkouts,
            filters: [
                { name: 'search', label: 'Restaurant or reference' },
                { name: 'status', label: 'Status', options: Object.entries(checkouts).map(([value, label]) => ({ value, label })) },
            ],
        };
    },
    methods: {
        words,
        dateTime: billingService.dateTime,
        money: (amount, currency) => billingService.money(amount, currency),
    },
};
</script>
