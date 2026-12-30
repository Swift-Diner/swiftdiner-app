<template>
    <section :class="standalone ? 'auth-card' : 'db-card db-card-body max-w-lg'">
        <div v-if="recoveryCodes">
            <h2 class="db-card-title">Save your recovery codes</h2>
            <p class="mt-2 text-sm">Each code works once if you lose your phone. They are shown only now, so store them in your password manager.</p>
            <ul class="mt-4 grid grid-cols-2 gap-2 rounded-lg bg-slate-100 p-4 font-mono text-sm text-heading">
                <li v-for="entry in recoveryCodes" :key="entry">{{ entry }}</li>
            </ul>
            <label class="mt-4 flex items-center gap-2 text-sm text-heading"><input v-model="saved" type="checkbox"> I have saved these codes</label>
            <button type="button" class="db-btn mt-4 bg-primary text-white disabled:opacity-50" :disabled="!saved" @click="$emit('verified')">Continue</button>
        </div>
        <form v-else-if="!enrolled && !setup" @submit.prevent="enrol">
            <h2 class="db-card-title">Turn on two-step sign-in</h2>
            <p class="mt-2 text-sm">You will then need a code from an authenticator app to open this dashboard. Enter your password to start.</p>
            <label class="mt-4 block text-sm text-heading">Password
                <input ref="first" v-model="password" type="password" required autocomplete="current-password" class="db-field-control mt-1">
            </label>
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="submit" class="db-btn bg-primary text-white" :disabled="busy">Continue</button>
                <button type="button" class="db-btn-outline" @click="$emit('cancel')">Cancel</button>
            </div>
        </form>
        <form v-else @submit.prevent="submitCode">
            <template v-if="setup">
                <h2 class="db-card-title">Scan this code</h2>
                <p class="mt-2 text-sm">Scan it with your authenticator app, then enter the six digits the app shows.</p>
                <img :src="setup.qr" alt="QR code for your authenticator app" class="mt-4 h-[220px] w-[220px]">
                <p class="mt-2 text-sm">Cannot scan? Enter this key by hand: <code class="break-all text-heading">{{ setup.secret }}</code></p>
            </template>
            <template v-else>
                <h1 class="auth-title !mb-3">Confirm it is you</h1>
                <p class="text-center text-sm">Enter the code from your authenticator app, or one of your recovery codes.</p>
            </template>
            <label class="mt-4 block text-sm text-heading">Code
                <input ref="first" v-model.trim="code" required maxlength="20" autocomplete="one-time-code"
                    class="mt-1" :class="standalone ? 'auth-input' : 'db-field-control'">
            </label>
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="submit" :class="standalone ? 'auth-primary' : 'db-btn bg-primary text-white'" :disabled="busy">Confirm</button>
                <button v-if="setup" type="button" class="db-btn-outline" @click="$emit('cancel')">Cancel</button>
            </div>
        </form>
        <p v-if="error" class="mt-4 text-sm text-red-700" role="alert">{{ error }}</p>
        <slot />
    </section>
</template>

<script>
import axios from 'axios';
import billingService from '../../services/billingService';

export default {
    name: 'PlatformMfaComponent',
    props: { enrolled: { type: Boolean, required: true }, standalone: Boolean },
    emits: ['cancel', 'verified'],
    data() {
        return { password: '', code: '', setup: null, recoveryCodes: null, saved: false, busy: false, error: '' };
    },
    mounted() {
        this.$refs.first?.focus();
    },
    methods: {
        async perform(action) {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                await action();
            } catch (error) {
                this.error = billingService.errors(error).join(' ');
            } finally {
                this.busy = false;
                this.code = '';
            }
            await this.$nextTick();
            this.$refs.first?.focus();
        },
        enrol() {
            return this.perform(async () => {
                const { data } = await axios.post('platform/mfa/enrol', { password: this.password });
                this.password = '';
                this.setup = data;
            });
        },
        submitCode() {
            return this.perform(async () => {
                if (!this.setup) {
                    await axios.post('platform/mfa/verify', { code: this.code });
                    this.$emit('verified');
                    return;
                }
                const { data } = await axios.post('platform/mfa/confirm', { code: this.code });
                this.recoveryCodes = data.recovery_codes;
                this.setup = null;
            });
        },
    },
};
</script>
