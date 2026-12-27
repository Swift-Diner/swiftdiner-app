<template>
    <div class="platform">
        <a href="#platform-content" class="platform-skip">Skip to content</a>
        <div v-if="menuOpen" class="fixed inset-0 z-40 bg-black/60 lg:hidden" @click="closeMenu"></div>
        <PlatformSidebarComponent id="platform-sidebar" :class="{ closed: !menuOpen }"
            :session="session" @close="closeMenu" @keydown.esc="closeMenu" />
        <div class="ltr:lg:pl-64 rtl:lg:pr-64">
            <header class="platform-header">
                <button ref="menu" type="button" class="platform-icon-button lg:hidden" aria-label="Open menu" aria-controls="platform-sidebar" :aria-expanded="menuOpen" @click="openMenu">
                    <i class="fa-solid fa-bars" aria-hidden="true"></i>
                </button>
                <div class="min-w-0 flex-auto">
                    <router-link v-if="$route.meta.parent" :to="{ name: $route.meta.parent.name }" class="text-xs text-primary underline">All {{ $route.meta.parent.title }}</router-link>
                    <h1 class="truncate text-xl font-semibold text-heading">{{ $route.meta.title }}</h1>
                </div>
                <form class="relative hidden w-72 md:block" role="search" @submit.prevent="find">
                    <i class="fa-solid fa-magnifying-glass pointer-events-none absolute top-1/2 -translate-y-1/2 text-xs ltr:left-3 rtl:right-3" aria-hidden="true"></i>
                    <input v-model.trim="search" type="search" aria-label="Find a restaurant" placeholder="Find a restaurant" maxlength="100" class="db-field-control ltr:pl-9 rtl:pr-9">
                </form>
            </header>
            <main id="platform-content" class="platform-content" tabindex="-1"><slot /></main>
        </div>
    </div>
</template>

<script>
import PlatformSidebarComponent from './PlatformSidebarComponent.vue';

/** The frame around every platform page. It shares nothing with the restaurant dashboard's layout. */
export default {
    name: 'PlatformLayoutComponent',
    components: { PlatformSidebarComponent },
    props: { session: { type: Object, required: true } },
    data() {
        return { menuOpen: false, search: '' };
    },
    watch: {
        '$route.path'() {
            this.menuOpen = false;
            window.scrollTo(0, 0);
        },
    },
    methods: {
        async openMenu() {
            this.menuOpen = true;
            await this.$nextTick();
            this.$el.querySelector('#platform-sidebar a')?.focus();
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
