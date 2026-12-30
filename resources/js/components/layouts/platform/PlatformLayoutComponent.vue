<template>
    <div ref="scrollArea" class="db-main platform-main">
        <a href="#platform-content" class="platform-skip">Skip to content</a>
        <div v-if="menuOpen" class="fixed inset-0 z-40 bg-black/60 lg:hidden" @click="closeMenu"></div>
        <PlatformSidebarComponent id="platform-sidebar" :class="{ open: menuOpen }"
            :session="session" @close="closeMenu" @keydown.esc="closeMenu" />
        <header class="db-header h-16 gap-4">
            <router-link :to="{ name: 'platform.overview' }" class="flex min-w-0 items-center gap-3">
                <img v-if="branding.theme_logo_uploaded" :src="branding.theme_logo" :alt="session.name"
                    class="max-h-9 w-28 object-contain sm:w-40">
                <template v-else>
                    <img v-if="branding.theme_favicon_logo" :src="branding.theme_favicon_logo" class="h-8 w-8 shrink-0 rounded object-contain" alt="">
                    <span class="truncate text-base font-semibold text-heading">{{ session.name }}</span>
                </template>
                <span class="text-xs text-paragraph">Platform admin</span>
            </router-link>
            <div class="db-header-right">
                <form class="relative hidden w-72 sm:block" role="search" @submit.prevent="find">
                    <i class="fa-solid fa-magnifying-glass pointer-events-none absolute top-1/2 -translate-y-1/2 text-xs ltr:left-3 rtl:right-3" aria-hidden="true"></i>
                    <input v-model.trim="search" type="search" aria-label="Find a restaurant" placeholder="Find a restaurant" maxlength="100" class="db-field-control ltr:pl-9 rtl:pr-9">
                </form>
                <button ref="menu" type="button" class="grid h-9 w-9 place-items-center rounded-lg bg-primary/5 text-primary lg:hidden"
                    aria-label="Open menu" aria-controls="platform-sidebar" :aria-expanded="menuOpen" @click="openMenu" @keydown.esc="closeMenu">
                    <i class="fa-solid fa-bars" aria-hidden="true"></i>
                </button>
            </div>
        </header>
        <main id="platform-content" tabindex="-1">
            <div class="db-breadcrumb mb-5 !items-start !pt-0 sm:!items-center">
                <h1 class="db-breadcrumb-title">{{ $route.meta.title }}</h1>
                <router-link v-if="$route.meta.parent" :to="{ name: $route.meta.parent.name }" class="db-btn-outline">All {{ $route.meta.parent.title }}</router-link>
            </div>
            <slot />
        </main>
    </div>
</template>

<script>
import PlatformSidebarComponent from './PlatformSidebarComponent.vue';

export default {
    name: 'PlatformLayoutComponent',
    components: { PlatformSidebarComponent },
    props: { session: { type: Object, required: true } },
    data() {
        return { menuOpen: false, search: '' };
    },
    computed: {
        branding() {
            return this.$store.getters['frontendSetting/platformBranding'];
        },
    },
    watch: {
        '$route.path'() {
            const focusContent = this.menuOpen;
            this.menuOpen = false;
            this.$refs.scrollArea.scrollTop = 0;
            if (focusContent) this.$el.querySelector('#platform-content')?.focus();
        },
    },
    methods: {
        async openMenu() {
            this.menuOpen = true;
            await this.$nextTick();
            this.$refs.scrollArea?.querySelector('#platform-sidebar nav a')?.focus({ preventScroll: true });
        },
        closeMenu() {
            if (!this.menuOpen) return;
            this.menuOpen = false;
            this.$refs.menu.focus();
        },
        find() {
            if (!this.search) return;
            this.$router.push({ name: 'platform.restaurants', query: { search: this.search } });
            this.search = '';
        },
    },
};
</script>
