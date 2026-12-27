<template>
    <section v-if="orders?.allowed" class="db-card mb-6 p-5" aria-label="Order allowance">
        <UsageListComponent class="!grid-cols-1" :usage="[orders]" />
    </section>
</template>

<script>
import UsageListComponent from '../billing/UsageListComponent.vue';

export default {
    name: 'OrderAllowanceComponent',
    components: { UsageListComponent },
    computed: {
        orders() {
            return this.$store.getters['billing/usage']('monthly_orders');
        },
    },
    mounted() {
        this.$store.dispatch('billing/refresh').catch(() => {});
    },
};
</script>
