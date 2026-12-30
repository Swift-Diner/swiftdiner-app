<template>
    <div :dir="direction">
        <div v-if="theme === 'frontend'">
            <router-view></router-view>
        </div>

        <div v-if="theme === 'backend'">
            <main class="db-main" v-if="logged">
                <BackendNavbarComponent />
                <BackendMenuComponent />
                <PlanNoticeComponent />
                <router-view :key="restaurantId || 'dashboard'"></router-view>
            </main>

            <div v-if="!logged">
                <router-view></router-view>
            </div>
        </div>

        <router-view v-if="theme === 'platform'"></router-view>

        <div v-if="theme === 'table'">
            <TableNavbarComponent />
            <TableCartComponent />
            <router-view></router-view>
            <TableFooterComponent />
        </div>
    </div>
</template>

<script>
import BackendNavbarComponent from "./layouts/backend/BackendNavbarComponent";
import BackendMenuComponent from "./layouts/backend/BackendMenuComponent";
import PlanNoticeComponent from "./layouts/backend/PlanNoticeComponent.vue";
import TableNavbarComponent from "./layouts/table/TableNavBarComponent.vue";
import TableFooterComponent from "./layouts/table/TableFooterComponent.vue";
import TableCartComponent from "./layouts/table/TableCartComponent.vue";
import displayModeEnum from "../enums/modules/displayModeEnum";
import env from "../config/env";
import appService from "../services/appService";
import { routes } from "../router";
import { settingsScope } from "../config/settingsScope";

export default {
    name: "DefaultComponent",
    components: {
        TableCartComponent,
        TableFooterComponent,
        TableNavbarComponent,

        BackendNavbarComponent,
        BackendMenuComponent,
        PlanNoticeComponent
    },
    data() {
        return {
            theme: "frontend",
        }
    },
    computed: {
        direction: function () {
            return this.$store.getters['frontendLanguage/show'].display_mode === displayModeEnum.RTL ? 'rtl' : 'ltr';
        },
        logged: function () {
            return this.$store.getters.authStatus;
        },
        restaurantId() {
            return this.$store.getters.authRestaurantId;
        },
        settingsScope() {
            return settingsScope(this.$route, this.restaurantId);
        },
        branding() {
            return this.$store.getters['frontendSetting/branding'](this.settingsScope);
        },
    },
    async beforeMount() {
        if (this.logged && !this.$route.meta.isTable) {
            try {
                await this.$store.dispatch('restoreRestaurant');
                appService.recursiveRouter(routes, this.$store.getters.authPermission);
            } catch (error) {
                if (error.response?.status === 401) this.$store.commit('authLogout');
            }
        }
        this.$store.dispatch('frontendSetting/lists').then(res => {
            this.$store.dispatch('frontendLanguage/show', res.data.data.site_default_language).then(res => {

            }).catch();

            this.$store.dispatch("globalState/init", {
                branch_id: res.data.data.site_default_branch,
                language_id: res.data.data.site_default_language
            });
        }).catch();

        if (env.DEMO === "true" || env.DEMO === 'TRUE' || env.DEMO === true || env.DEMO === "1" || env.DEMO === 1) {
            this.$store.dispatch("authcheck").then(res => {
                if (res.data.status === false && this.$route.name !== 'auth.workspaceEmailVerification'
                    && (this.theme == "frontend" || this.theme == "backend")) {
                    this.$router.push({ name: "auth.login" });
                };
            }).catch();
        }
    },
    watch: {
        settingsScope() {
            this.$store.dispatch('frontendSetting/lists').catch(() => {});
        },
        branding(setting) {
            const color = setting.theme_primary_color;
            if (/^#[0-9a-f]{6}$/i.test(color)) {
                const channels = color.slice(1).match(/.{2}/g).map(channel => parseInt(channel, 16));
                document.documentElement.style.setProperty('--brand', channels.join(' '));
            }

            const favicon = document.querySelector('link[rel="icon"]');
            if (favicon && setting.theme_favicon_logo && favicon.href !== setting.theme_favicon_logo) {
                favicon.href = setting.theme_favicon_logo;
            }
        },
        restaurantId: {
            immediate: true,
            handler() {
                this.$store.commit('billing/clear');
                // Missing plan details never block the page. The server still decides every request.
                if (this.logged) this.$store.dispatch('billing/refresh').catch(() => {});
            },
        },
        $route(e) {
            const { platformTitle, siteTitle } = document.documentElement.dataset;
            document.title = e.meta.layout === "platform" ? platformTitle : siteTitle;
            if (e.meta.isFrontend === true) {
                this.theme = "frontend";
            } else if (e.meta.layout === "platform") {
                this.theme = "platform";
            } else if (e.meta.isTable === true) {
                this.theme = "table";
            } else {
                this.theme = "backend";
            }
        }
    }
}
</script>
