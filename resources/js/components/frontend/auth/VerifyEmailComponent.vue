<template>
    <AuthLayoutComponent>
        <h1 class="auth-title">{{ $t('auth.check_email_title') }}</h1>
        <p class="auth-intro">{{ $t('auth.check_email_intro') }}</p>
        <p class="mt-2 break-all font-medium text-heading">{{ email }}</p>
        <p v-if="errors.validation || errors.email" class="auth-alert" role="alert">{{ errors.validation || errors.email }}</p>
        <form class="mt-7 grid gap-5" @submit.prevent="verify">
            <AuthFieldComponent id="resetCode" ref="code" v-model="code" class="auth-code" :label="$t('auth.code')" :error="errors.code" required
                inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" />
            <button type="submit" class="auth-primary" :disabled="busy">{{ $t(busy ? 'auth.checking' : 'button.continue') }}</button>
        </form>
        <div class="mt-6 flex flex-wrap items-center gap-x-6 gap-y-3">
            <button type="button" class="auth-link" :disabled="resending || wait > 0" @click="resend">
                {{ wait > 0 ? $t('auth.resend_in', { seconds: wait }) : $t('auth.resend') }}
            </button>
            <router-link class="auth-link" :to="{ name: 'auth.forgetPassword' }">{{ $t('auth.different_email') }}</router-link>
        </div>
        <p class="mt-3 text-sm text-heading" role="status">{{ notice }}</p>
    </AuthLayoutComponent>
</template>

<script>
import signInService from "../../../services/signInService";
import AuthFieldComponent from "./AuthFieldComponent.vue";
import AuthLayoutComponent from "./AuthLayoutComponent.vue";

export default {
    name: "VerifyEmailComponent",
    components: { AuthFieldComponent, AuthLayoutComponent },
    data() {
        return { busy: false, resending: false, code: "", errors: {}, notice: "", wait: 0, timer: null };
    },
    computed: {
        email() {
            return this.$store.getters.resetInfo.email;
        },
    },
    watch: {
        code(value) {
            // Pasted codes often bring spaces along.
            const digits = value.replace(/\D/g, '').slice(0, 6);
            if (digits !== value) {
                this.code = digits;
            } else if (digits.length === 6) {
                this.verify();
            }
        },
    },
    mounted() {
        if (!this.email) {
            this.$router.replace({ name: 'auth.forgetPassword' });
            return;
        }
        this.$refs.code.focus();
        this.startWaiting();
    },
    beforeUnmount() {
        clearInterval(this.timer);
    },
    methods: {
        /** Asking again too soon is refused, so the button waits with the reader. */
        startWaiting() {
            clearInterval(this.timer);
            this.wait = 30;
            this.timer = setInterval(() => {
                this.wait -= 1;
                if (this.wait <= 0) clearInterval(this.timer);
            }, 1000);
        },
        async resend() {
            this.resending = true;
            this.errors = {};
            this.notice = "";
            try {
                await this.$store.dispatch('forgetPassword', { email: this.email });
                this.code = "";
                this.notice = this.$t('auth.code_sent');
                this.startWaiting();
                this.$refs.code.focus();
            } catch (error) {
                this.errors = signInService.errors(error);
            } finally {
                this.resending = false;
            }
        },
        async verify() {
            if (this.busy) return;
            this.busy = true;
            this.errors = {};
            this.notice = "";
            try {
                await this.$store.dispatch('verifyCode', { email: this.email, code: this.code });
                await this.$router.push({ name: 'auth.resetPassword' });
            } catch (error) {
                this.errors = signInService.errors(error);
                this.$refs.code?.focus();
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>
