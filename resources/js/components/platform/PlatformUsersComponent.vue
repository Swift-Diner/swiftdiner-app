<template>
    <PlatformListComponent url="users" :filters="filters" :columns="['Name', 'Email', 'Status', 'Restaurants']" v-slot="{ row }">
        <td class="db-table-body-td"><router-link class="font-medium text-primary underline" :to="{ name: 'platform.user', params: { id: row.id } }">{{ row.name }}</router-link></td>
        <td class="db-table-body-td">{{ row.email }}</td>
        <td class="db-table-body-td">{{ row.suspended ? 'Suspended' : !row.active ? 'Inactive' : row.verified ? 'Verified' : 'Not verified' }}</td>
        <td class="db-table-body-td">{{ row.restaurants_count }}</td>
    </PlatformListComponent>
</template>

<script>
import PlatformListComponent from './PlatformListComponent.vue';

export default {
    name: 'PlatformUsersComponent',
    components: { PlatformListComponent },
    data() {
        return {
            filters: [
                { name: 'search', label: 'Name or email' },
                { name: 'status', label: 'Status', options: [
                    { value: 'verified', label: 'Verified' }, { value: 'unverified', label: 'Not verified' }, { value: 'suspended', label: 'Suspended' },
                ] },
            ],
        };
    },
};
</script>
