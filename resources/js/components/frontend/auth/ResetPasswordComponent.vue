<template>
    <AuthLayoutComponent>
        <h1 class="auth-title">{{ $t('auth.new_password_title') }}</h1>
        <p class="auth-intro">{{ $t('auth.new_password_intro') }}</p>
        <p v-if="errors.validation || errors.email" class="auth-alert" role="alert">{{ errors.validation || errors.email }}</p>
        <form class="mt-7 grid gap-5" @submit.prevent="save">
            <!-- Tells password managers which account the new password is for. -->
            <input type="email" :value="email" autocomplete="username" class="hidden" readonly tabindex="-1" aria-hidden="true">
            <AuthFieldComponent id="newPassword" ref="password" v-model="password" type="password" :label="$t('label.new_password')"
                :error="errors.password" :hint="$t('auth.password_hint', { count: 6 })" required minlength="6" maxlength="72" autocomplete="new-password" />
            <button type="submit" class="auth-primary" :disabled="busy">{{ $t(busy ? 'auth.saving' : 'auth.save_password') }}</button>
        </form>
        <router-link v-if="errors.email || errors.reset_token" class="auth-link mt-6" :to="{ name: 'auth.forgetPassword' }">{{ $t('auth.resend') }}</router-link>
    </AuthLayoutComponent>
</template>

<script>
import signInService from "../../../services/signInService";
import alertService from "../../../services/alertService";
import AuthFieldComponent from "./AuthFieldComponent.vue";
import AuthLayoutComponent from "./AuthLayoutComponent.vue";

export default {
    name: "ResetPasswordComponent",
    components: { AuthFieldComponent, AuthLayoutComponent },
    data() {
        return { busy: false, email: this.$store.getters.resetInfo.email, password: "", errors: {} };
    },
    mounted() {
        if (!this.email) {
            this.$router.replace({ name: 'auth.forgetPassword' });
            return;
        }
        this.$refs.password.focus();
    },
    methods: {
        async save() {
            if (this.busy) return;
            this.busy = true;
            this.errors = {};
            try {
                const credentials = { email: this.email, password: this.password };
                const reset = await this.$store.dispatch('resetPassword', { ...credentials, password_confirmation: this.password });
                try {
                    const { data } = await this.$store.dispatch('login', credentials);
                    await signInService.open(data);
                } catch {
                    // The new password is saved either way, so they can sign in with it themselves.
                    alertService.success(reset.data.message);
                    await this.$router.push({ name: 'auth.login' });
                }
            } catch (error) {
                this.errors = signInService.errors(error);
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>
