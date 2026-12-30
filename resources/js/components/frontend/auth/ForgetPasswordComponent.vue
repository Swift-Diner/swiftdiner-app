<template>
    <LoadingComponent :props="loading" />
    <section class="auth-page">
        <div class="auth-card">
            <h2 class="auth-title">{{
                $t('label.forget_password') }}</h2>
            <form @submit.prevent="forgetPassword">
                <label class="text-sm capitalize mb-1 text-heading">{{ $t('label.email') }}</label>
                <input :class="errors.email ? 'invalid' : ''" v-model="form.email" type="email"
                    class="auth-input">
                <small class="db-field-alert" v-if="errors.email">{{ errors.email[0] }}</small>
                <button type="submit"
                    class="auth-primary mb-6">
                    {{ $t('label.next') }}
                </button>
                <div class="flex items-center justify-center gap-2">
                    <span class="text-base text-[#6E7191]">{{ $t('label.already_have_an_account') }}</span>
                    <router-link class="text-base font-medium text-primary" :to="{ name: 'auth.login' }">
                        {{ $t('button.login') }}
                    </router-link>
                </div>
            </form>
        </div>
    </section>
</template>
<script>

import alertService from "../../../services/alertService";
import LoadingComponent from "../components/LoadingComponent";

export default {
    name: "ForgetPasswordComponent",
    components: { LoadingComponent },
    data() {
        return {
            loading: {
                isActive: false,
            },
            form: {
                email: ""
            },
            errors: {}
        }
    },
    methods: {
        forgetPassword: function () {
            try {
                this.loading.isActive = true;
                this.$store.dispatch('forgetPassword', this.form).then((res) => {
                    this.loading.isActive = false;
                    alertService.success(res.data.message);
                    this.$router.push({ name: 'auth.verifyEmail' });
                }).catch((err) => {
                    this.loading.isActive = false;
                    this.errors = err.response.data.errors;
                })
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err);
            }
        }
    }
}
</script>