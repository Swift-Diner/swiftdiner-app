<template>
    <LoadingComponent :props="loading" />
    <section class="pt-8 pb-16">
        <div class="container max-w-[360px] py-6 p-4 mb-6 sm:px-6 shadow-xs rounded-2xl bg-white">
            <h2 class="capitalize mb-6 text-center text-[22px] font-semibold leading-[34px] text-heading">
                {{ registering ? 'Create an account' : $t('label.welcome_back') }}
            </h2>
            <div v-if="errors.validation"
                class="bg-red-100 border border-red-400 text-red-700 px-3 py-3 mb-5 rounded relative flex items-start gap-2"
                role="alert">
                <span class="block sm:inline text-sm flex-auto">{{ errors.validation }}</span>
                <button type="button" @click="close" class="leading-none">
                    <i class="lab lab-close-circle-line"></i>
                </button>
            </div>
            <form @submit.prevent="login">
                <div v-if="registering" class="mb-4">
                    <label for="registerName" class="text-sm mb-1 text-heading">Full name</label>
                    <input id="registerName" v-model="name" required autocomplete="name"
                        class="w-full h-12 rounded-lg border px-4 border-[#D9DBE9]">
                    <small v-if="errors.name" class="db-field-alert">{{ errors.name[0] }}</small>
                </div>
                <div class="mb-4">
                    <label for="formEmail" class="text-sm capitalize mb-1 text-heading">{{ $t('label.email') }}</label>
                    <input type="text" :class="errors.email ? 'invalid' : ''" v-model="form.email"
                        class="w-full h-12 rounded-lg border px-4 border-[#D9DBE9]" id="formEmail">
                    <small class="db-field-alert" v-if="errors.email">{{ errors.email[0] }}</small>
                </div>
                <div class="mb-4">
                    <label for="formPassword" class="text-sm capitalize mb-1 text-heading">{{
                        $t('label.password')
                        }}</label>
                    <input autocomplete="off" type="password" :class="errors.password ? 'invalid' : ''"
                        v-model="form.password" class="w-full h-12 rounded-lg border px-4 border-[#D9DBE9]"
                        id="formPassword">
                    <small class="db-field-alert" v-if="errors.password">{{ errors.password[0] }}</small>
                </div>
                <div v-if="registering" class="mb-4">
                    <label for="registerConfirm" class="text-sm mb-1 text-heading">Confirm password</label>
                    <input id="registerConfirm" v-model="confirmation" type="password" required minlength="8" autocomplete="new-password"
                        class="w-full h-12 rounded-lg border px-4 border-[#D9DBE9]">
                </div>
                <div v-if="!registering" class="flex items-center justify-between mb-6">
                    <div class="db-field-checkbox p-0">
                        <div class="custom-checkbox w-3 h-3">
                            <input type="checkbox" id="checkbox2" class="custom-checkbox-field">
                            <i
                                class="fa-solid fa-check custom-checkbox-icon leading-[9px] text-[9px] rounded-[3px] border-[#6E7191]"></i>
                        </div>
                        <label for="checkbox2" class="db-field-label text-xs text-heading">
                            {{ $t('label.remember_me') }}
                        </label>
                    </div>
                    <router-link :to="{ name: 'auth.forgetPassword' }"
                        class="capitalize text-xs font-medium transition text-primary">
                        {{ $t('button.forget_password') }}
                    </router-link>
                </div>
                <button type="submit"
                    class="w-full h-12 text-center capitalize font-medium rounded-3xl mb-6 text-white bg-primary">
                    {{ registering ? 'Create account' : $t('button.login') }}
                </button>
            </form>
            <p class="text-center text-sm">
                <router-link class="text-primary underline"
                    :to="{ name: 'auth.login', query: { ...$route.query, register: registering ? undefined : 1 } }"
                    @click="close">
                    {{ registering ? 'Back to sign-in' : 'Create an account' }}
                </router-link>
            </p>
        </div>

        <div v-if="demo === 'true' || demo === 'TRUE' || demo === 'True' || demo === '1' || demo === 1"
            class="container max-w-[360px] py-6 p-4 sm:px-6 shadow-xs rounded-2xl bg-white">
            <h2 class="mb-6 text-center text-lg font-medium text-heading">{{ $t('message.for_quick_demo') }}</h2>
            <nav class="grid grid-cols-2 gap-3">
                <button @click.prevent="setupCredit('admin')"
                    class="click-to-prop w-full h-10 leading-10 rounded-lg text-center text-sm capitalize text-white bg-orange-500"
                    id="adminClick">
                    {{ $t('label.admin') }}
                </button>
                <button @click.prevent="setupCredit('branchManager')"
                    class="click-to-prop w-full h-10 leading-10 rounded-lg text-center text-sm capitalize text-white bg-sky-600"
                    id="branchManagerClick">
                    {{ $t('label.branch_manager') }}
                </button>
                <button @click.prevent="setupCredit('posOperator')"
                    class="click-to-prop w-full h-10 leading-10 rounded-lg text-center text-sm capitalize text-white bg-purple-500"
                    id="posOperatorClick">
                    {{ $t('label.pos_operator') }}
                </button>
                <button @click.prevent="setupCredit('chef')"
                    class="click-to-prop w-full h-10 leading-10 rounded-lg text-center text-sm capitalize text-white bg-green-500"
                    id="chefClick">
                    {{ $t('label.chef_kitchen') }}
                </button>
            </nav>
        </div>
    </section>
</template>

<script>
import router from "../../../router";
import LoadingComponent from "../components/LoadingComponent";
import alertService from "../../../services/alertService";
import ENV from "../../../config/env";
import { routes } from "../../../router";
import appService from "../../../services/appService";
import axios from "axios";

export default {
    name: "LoginComponent",
    components: { LoadingComponent },
    data() {
        return {
            loading: {
                isActive: false,
            },
            form: {
                email: "",
                password: ""
            },
            name: '',
            confirmation: '',
            errors: {},
            permissions: {},
            firstMenu: null,
            demo: ENV.DEMO
        }
    },
    computed: {
        registering() {
            return this.$route.query.register === '1';
        },
        permission: function () {
            return this.$store.getters.authPermission;
        }
    },
    methods: {
        async login() {
            this.errors = {};
            this.loading.isActive = true;
            const registered = this.registering;
            try {
                if (registered) {
                    await axios.post('auth/signup/workspace', {
                        ...this.form, name: this.name, password_confirmation: this.confirmation
                    });
                }
                const response = await this.$store.dispatch('login', this.form);
                await this.$store.dispatch('restoreRestaurant');
                appService.recursiveRouter(routes, this.permission);
                alertService.success(response.data.message);
                const query = this.$route.query.invitation ? { invitation: this.$route.query.invitation } : {};
                if (this.$route.query.createRestaurant === '1') query.createRestaurant = '1';
                if (this.$route.query.restaurantInvitations === '1') query.restaurantInvitations = '1';
                if (registered || this.$route.query.verifyEmail === '1') {
                    await router.push({ name: 'auth.workspaceEmailVerification', query: registered ? { ...query, send: '1' } : query });
                } else {
                    // Only pages that ask to be reopened after sign-in are, so a link cannot send people elsewhere.
                    const wanted = this.$route.query.next ? router.resolve(String(this.$route.query.next)) : null;
                    await router.push(wanted?.meta.resume ? wanted.fullPath : { name: 'admin.dashboard', query });
                }
            } catch (err) {
                this.errors = err.response?.data.errors || { validation: err.response?.data.message || 'Please try again.' };
            } finally {
                this.loading.isActive = false;
            }
        },
        close: function () {
            this.errors = {}
        },
        setupCredit: function (e) {
            if (e === 'admin') {
                this.form.email = 'admin@example.com';
                this.form.password = '123456';
            } else if (e === 'customer') {
                this.form.email = 'customer@example.com';
                this.form.password = '123456';
            } else if (e === 'branchManager') {
                this.form.email = 'branchmanager@example.com';
                this.form.password = '123456';
            } else if (e === 'posOperator') {
                this.form.email = 'posoperator@example.com';
                this.form.password = '123456';
            } else if (e === 'chef') {
                this.form.email = 'chef@example.com';
                this.form.password = '123456';
            }
        }
    }
}
</script>
