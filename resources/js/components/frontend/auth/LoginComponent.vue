<template>
    <AuthLayoutComponent>
        <div v-if="finishingGoogle" class="py-10 text-center" role="status">
            <i class="fa-solid fa-circle-notch fa-spin text-2xl text-heading" aria-hidden="true"></i>
            <p class="mt-4 text-heading">{{ $t('auth.google_finishing') }}</p>
        </div>
        <template v-else>
            <h1 class="auth-title">{{ registering ? $t('auth.create_account') : $t('label.welcome_back') }}</h1>
            <p class="auth-intro">{{ registering ? $t('auth.create_account_intro') : $t('auth.sign_in_intro') }}</p>

            <p v-if="errors.validation" class="auth-alert" role="alert">{{ errors.validation }}</p>

            <GoogleSignInComponent class="mt-7" />

            <form class="mt-6 grid gap-5" @submit.prevent="submit">
                <AuthFieldComponent v-if="registering" id="registerName" v-model="name" :label="$t('auth.full_name')"
                    :error="errors.name" required maxlength="190" autocomplete="name" />
                <AuthFieldComponent id="formEmail" v-model.trim="form.email" type="email" :label="$t('label.email')"
                    :error="errors.email" required autocomplete="username" autocapitalize="none" spellcheck="false" />
                <div>
                    <AuthFieldComponent id="formPassword" :key="registering ? 'new' : 'current'" v-model="form.password" type="password"
                        :label="$t('label.password')" :error="errors.password" required :minlength="registering ? 8 : null"
                        :hint="registering ? $t('auth.password_hint', { count: 8 }) : ''"
                        :autocomplete="registering ? 'new-password' : 'current-password'" />
                    <router-link v-if="!registering" :to="{ name: 'auth.forgetPassword' }" class="auth-link mt-2.5">
                        {{ $t('auth.forgot') }}
                    </router-link>
                </div>
                <button type="submit" class="auth-primary" :disabled="busy">{{ submitLabel }}</button>
            </form>

            <p class="mt-6 text-[15px]">
                {{ registering ? $t('label.already_have_an_account') : $t('auth.new_here') }}
                <router-link class="auth-link" :to="{ name: 'auth.login', query: otherModeQuery }" @click="errors = {}">
                    {{ registering ? $t('auth.sign_in') : $t('auth.create_account') }}
                </router-link>
            </p>

            <section v-if="demo" class="mt-8 border-t border-gray-200 pt-6">
                <h2 class="text-sm font-medium">{{ $t('message.for_quick_demo') }}</h2>
                <div class="mt-3 grid grid-cols-2 gap-3">
                    <button v-for="account in demoAccounts" :id="`${account.id}Click`" :key="account.id" type="button"
                        class="auth-secondary" @click="useDemo(account)">
                        {{ $t(account.label) }}
                    </button>
                </div>
            </section>
        </template>

        <template v-if="registering && !finishingGoogle" #aside>
            <h2 class="auth-aside-title">{{ $t('auth.steps_title') }}</h2>
            <ol class="auth-steps">
                <li>{{ $t('auth.step_account') }}</li>
                <li>{{ $t('auth.step_email') }}</li>
                <li>{{ $t('auth.step_restaurant') }}</li>
            </ol>
        </template>
    </AuthLayoutComponent>
</template>

<script>
import axios from "axios";
import ENV from "../../../config/env";
import signInService from "../../../services/signInService";
import AuthFieldComponent from "./AuthFieldComponent.vue";
import AuthLayoutComponent from "./AuthLayoutComponent.vue";
import GoogleSignInComponent from "./GoogleSignInComponent.vue";

const googleErrors = ['cancelled', 'expired', 'failed', 'unconfirmed', 'password', 'unavailable'];

export default {
    name: "LoginComponent",
    components: { AuthFieldComponent, AuthLayoutComponent, GoogleSignInComponent },
    data() {
        return {
            busy: false,
            form: { email: "", password: "" },
            name: "",
            errors: {},
            finishingGoogle: this.$route.query.google === 'done',
            demo: ['true', '1'].includes(String(ENV.DEMO).toLowerCase()),
            demoAccounts: [
                { id: 'admin', label: 'label.admin', email: 'admin@example.com' },
                { id: 'branchManager', label: 'label.branch_manager', email: 'branchmanager@example.com' },
                { id: 'posOperator', label: 'label.pos_operator', email: 'posoperator@example.com' },
                { id: 'chef', label: 'label.chef_kitchen', email: 'chef@example.com' },
            ],
        };
    },
    computed: {
        registering() {
            return this.$route.query.register === '1';
        },
        submitLabel() {
            if (this.registering) return this.$t(this.busy ? 'auth.creating_account' : 'auth.create_account');
            return this.$t(this.busy ? 'auth.signing_in' : 'auth.sign_in');
        },
        /** What the page was asked to do next, without what Google just reported. */
        purpose() {
            const { google, googleError, ...query } = this.$route.query;
            return query;
        },
        otherModeQuery() {
            return { ...this.purpose, register: this.registering ? undefined : '1' };
        },
    },
    async mounted() {
        const { googleError } = this.$route.query;
        if (!googleError && !this.finishingGoogle) return;

        // Reloading or going back should not repeat what Google reported.
        const purpose = this.purpose;
        await this.$router.replace({ name: 'auth.login', query: purpose });
        if (this.finishingGoogle) {
            await this.finishGoogle(purpose);
        } else {
            this.errors = { validation: this.$t(`auth.google_${googleErrors.includes(googleError) ? googleError : 'failed'}`) };
        }
    },
    methods: {
        async submit() {
            if (this.busy) return;
            this.errors = {};
            this.busy = true;
            const registered = this.registering;
            try {
                if (registered) {
                    await axios.post('auth/signup/workspace', {
                        ...this.form, name: this.name, password_confirmation: this.form.password,
                    });
                }
                const { data } = await this.$store.dispatch('login', this.form);
                await signInService.open(data, this.$route.query, { confirmEmail: registered });
            } catch (error) {
                this.errors = signInService.errors(error);
                await this.$nextTick();
                this.$el.querySelector('[aria-invalid="true"]')?.focus();
            } finally {
                this.busy = false;
            }
        },
        async finishGoogle(purpose) {
            try {
                const { data } = await this.$store.dispatch('loginWithGoogle');
                await signInService.open(data, purpose, { confirmEmail: data.account_created && !data.restaurant_email_verified });
            } catch (error) {
                this.finishingGoogle = false;
                this.errors = { validation: this.$t(error.response?.status === 410 ? 'auth.google_expired' : 'auth.google_failed') };
            }
        },
        useDemo(account) {
            this.form = { email: account.email, password: '123456' };
        },
    },
};
</script>
