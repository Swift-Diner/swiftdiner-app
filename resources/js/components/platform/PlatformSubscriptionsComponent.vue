<template>
    <PlatformListComponent url="subscriptions" :filters="filters" :columns="['Restaurant', 'Plan', 'Price', 'Status', 'Access until', 'Next']" v-slot="{ row }">
        <td class="db-table-body-td"><router-link class="font-medium text-primary underline" :to="{ name: 'platform.restaurant', params: { id: row.restaurant_id } }">{{ row.restaurant }}</router-link></td>
        <td class="db-table-body-td">{{ row.plan }}<span class="block text-xs">Version {{ row.version }}</span></td>
        <td class="db-table-body-td">{{ row.price ? price(row.price) : row.source === 'trial' ? 'Free' : 'Assigned, no charge' }}</td>
        <td class="db-table-body-td">{{ stateLabel(row) }}</td>
        <td class="db-table-body-td">{{ date(row.access_ends_at) }}</td>
        <td class="db-table-body-td">{{ next(row) }}</td>
    </PlatformListComponent>
</template>

<script>
import billingService from '../../services/billingService';
import PlatformListComponent from './PlatformListComponent.vue';
import { plans, sources, stateLabel, states } from './labels';

export default {
    name: 'PlatformSubscriptionsComponent',
    components: { PlatformListComponent },
    data() {
        return {
            filters: [
                { name: 'search', label: 'Restaurant' },
                { name: 'focus', label: 'Show', any: 'All subscriptions', options: [
                    { value: 'trial_ending', label: 'Trials ending in 7 days' }, { value: 'renewing', label: 'Renewals in 7 days' },
                    { value: 'cancelling', label: 'Cancellations scheduled' }, { value: 'setup', label: 'Renewals not set up' },
                ] },
                { name: 'status', label: 'Status', options: ['trialing', 'active', 'grace', 'expired'].map(value => ({ value, label: states[value] })) },
                { name: 'plan', label: 'Plan', options: plans },
                { name: 'source', label: 'Access', options: Object.entries(sources).map(([value, label]) => ({ value, label })) },
            ],
        };
    },
    methods: {
        stateLabel,
        price: price => billingService.price(price),
        date: value => billingService.date(value),
        next(row) {
            if (row.renewal_pending) return 'Renewal not set up';
            if (row.change) return row.change.type === 'cancellation' ? 'Ends, cancelled' : `Moves to ${row.change.plan}`;
            return row.source === 'paystack' && row.state === 'active' ? 'Renews' : '';
        },
    },
};
</script>
