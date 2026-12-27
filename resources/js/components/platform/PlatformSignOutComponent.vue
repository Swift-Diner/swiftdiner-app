<template>
    <button type="button" :disabled="busy" @click="signOut"><slot>Sign out</slot></button>
</template>

<script>
import alertService from '../../services/alertService';
import billingService from '../../services/billingService';

export default {
    name: 'PlatformSignOutComponent',
    data() {
        return { busy: false };
    },
    methods: {
        async signOut() {
            this.busy = true;
            try {
                await this.$store.dispatch('logout');
                await this.$router.push({ name: 'auth.login', query: { next: '/platform' } });
            } catch (error) {
                this.busy = false;
                alertService.error(billingService.errors(error)[0]);
            }
        },
    },
};
</script>
