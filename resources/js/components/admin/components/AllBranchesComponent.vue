<template>
    <label v-if="available" class="db-card-filter-btn !flex cursor-pointer items-center gap-2 self-stretch">
        <input v-model="search.all_branches" type="checkbox" :true-value="1" :false-value="null" class="accent-primary" @change="$emit('change')">
        All branches
    </label>
</template>

<script>
/** Shown when the plan includes consolidated reports and the reader can open every branch. */
export default {
    name: 'AllBranchesComponent',
    props: { search: { type: Object, required: true } },
    emits: ['change'],
    computed: {
        available() {
            const branches = this.$store.getters['billing/usage']('branches')?.used || 0;
            return branches > 1 && this.$store.getters['billing/allows']('consolidated_reports')
                && (this.$store.getters.authRestaurantOwner || this.$store.getters.authRestaurantBranches >= branches);
        },
    },
};
</script>
