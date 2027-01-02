<template>
    <AuthLayoutComponent>
        <h1 class="auth-title">{{ $t('auth.forgot_title') }}</h1>
        <p class="auth-intro">{{ $t('auth.forgot_intro') }}</p>
        <p v-if="errors.validation" class="auth-alert" role="alert">{{ errors.validation }}</p>
        <form class="mt-7 grid gap-5" @submit.prevent="sendCode">
            <AuthFieldComponent id="resetEmail" ref="email" v-model.trim="email" type="email" :label="$t('label.email')"
                :error="errors.email" required autocomplete="username" autocapitalize="none" spellcheck="false" />
            <button type="submit" class="auth-primary" :disabled="busy">{{ $t(busy ? 'auth.sending' : 'auth.send_code') }}</button>
        </form>
        <router-link class="auth-link mt-6" :to="{ name: 'auth.login' }">{{ $t('auth.back_to_sign_in') }}</router-link>
    </AuthLayoutComponent>
</template>

<script>
import signInService from "../../../services/signInService";
import AuthFieldComponent from "./AuthFieldComponent.vue";
import AuthLayoutComponent from "./AuthLayoutComponent.vue";

export default {
    name: "ForgetPasswordComponent",
    components: { AuthFieldComponent, AuthLayoutComponent },
    data() {
        return { busy: false, email: this.$store.getters.resetInfo.email || "", errors: {} };
    },
    mounted() {
        this.$refs.email.focus();
    },
    methods: {
        async sendCode() {
            if (this.busy) return;
            this.busy = true;
            this.errors = {};
            try {
                await this.$store.dispatch('forgetPassword', { email: this.email });
                await this.$router.push({ name: 'auth.verifyEmail' });
            } catch (error) {
                this.errors = signInService.errors(error);
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>
