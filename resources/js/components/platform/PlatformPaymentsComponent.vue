<template>
    <PlatformListComponent url="invoices" :filters="filters" :columns="['Date', 'Restaurant', 'Description', 'Amount', 'Refunded', 'Status', 'Reference']" v-slot="{ row }">
        <td class="db-table-body-td">{{ date(row.paid_at) }}</td>
        <td class="db-table-body-td"><router-link class="font-medium text-primary underline" :to="{ name: 'platform.restaurant', params: { id: row.restaurant_id } }">{{ row.restaurant }}</router-link></td>
        <td class="db-table-body-td">{{ row.description }}</td>
        <td class="db-table-body-td">{{ money(row.amount, row.currency) }}</td>
        <td class="db-table-body-td">{{ row.refunded_amount ? money(row.refunded_amount, row.currency) : 'None' }}</td>
        <td class="db-table-body-td">{{ words(row.status) }}</td>
        <td class="db-table-body-td">{{ row.provider_reference }}</td>
    </PlatformListComponent>
    <p class="mt-4 text-sm">These are SwiftDinner fees paid by restaurants. To refund one, open the restaurant.</p>
</template>

<script>
import billingService from '../../services/billingService';
import PlatformListComponent from './PlatformListComponent.vue';
import { words } from './labels';

export default {
    name: 'PlatformPaymentsComponent',
    components: { PlatformListComponent },
    data() {
        return {
            filters: [
                { name: 'search', label: 'Restaurant or reference' },
                { name: 'status', label: 'Status', options: ['paid', 'refunded'].map(value => ({ value, label: words(value) })) },
                { name: 'from', label: 'From', type: 'date' }, { name: 'to', label: 'To', type: 'date' },
            ],
        };
    },
    methods: {
        words,
        date: value => billingService.date(value),
        money: (amount, currency) => billingService.money(amount, currency),
    },
};
</script>
