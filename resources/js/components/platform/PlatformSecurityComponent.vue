<template>
    <PlatformMfaComponent v-if="enrolling" :enrolled="false" @cancel="enrolling = false" @verified="finish" />
    <section v-else class="db-card max-w-2xl p-6">
        <h2 class="flex items-center gap-3 text-lg font-semibold text-heading">
            Two-step sign-in <span class="db-badge" :class="mfa.enrolled ? 'green' : 'yellow'">{{ mfa.enrolled ? 'On' : 'Off' }}</span>
        </h2>
        <template v-if="mfa.enrolled">
            <p class="mt-2 text-sm">Opening this dashboard takes a code from your authenticator app. Sensitive changes, such as refunds and suspensions, take a new one.</p>
            <p class="mt-2 text-sm">You have {{ mfa.recovery_codes_left }} recovery codes left.</p>
            <button type="button" class="db-btn mt-4 border border-slate-300 bg-white text-red-700" @click="turningOff = true">Turn off</button>
        </template>
        <template v-else>
            <p class="mt-2 text-sm">Your password alone opens this dashboard. Two-step sign-in is optional. It also asks for a code from your phone, so a stolen password is not enough to refund payments or suspend accounts.</p>
            <button type="button" class="db-btn mt-4 bg-primary text-white" @click="enrolling = true">Turn on</button>
        </template>
        <PlatformActionComponent v-if="turningOff" :action="turnOff" @close="turningOff = false" @done="$store.dispatch('platform/load')" />
    </section>
</template>

<script>
import PlatformActionComponent from './PlatformActionComponent.vue';
import PlatformMfaComponent from './PlatformMfaComponent.vue';

const TURN_OFF = {
    title: 'Turn off two-step sign-in', button: 'Turn off', danger: true, url: 'mfa/disable', reason: false,
    text: 'Your password alone will then open this dashboard.',
    fields: [{ name: 'code', label: 'Authenticator code', hint: 'You can also use a recovery code.' }],
};

export default {
    name: 'PlatformSecurityComponent',
    components: { PlatformActionComponent, PlatformMfaComponent },
    data() {
        return { enrolling: false, turningOff: false, turnOff: TURN_OFF };
    },
    computed: {
        mfa() {
            return this.$store.getters['platform/session'].mfa;
        },
    },
    methods: {
        async finish() {
            await this.$store.dispatch('platform/load');
            this.enrolling = false;
        },
    },
};
</script>
