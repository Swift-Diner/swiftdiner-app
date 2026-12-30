<template>
    <aside class="db-sidebar platform-sidebar">
        <div class="db-sidebar-header !mb-4">
            <div class="flex items-center gap-2">
                <img v-if="icon" :src="icon" class="h-8 w-8 rounded object-contain" alt="">
                <span class="text-sm font-medium text-heading">Platform admin</span>
            </div>
            <button type="button" class="grid h-9 w-9 place-items-center rounded-lg bg-primary/5 text-primary" aria-label="Close menu" @click="$emit('close')">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
        <nav class="min-h-0 flex-auto overflow-y-auto pb-3 thin-scrolling" aria-label="Platform">
            <section v-for="group in groups" :key="group.title" class="db-sidebar-nav">
                <h2 v-if="group.title" class="db-sidebar-nav-title !mb-1">{{ group.title }}</h2>
                <ul>
                    <li v-for="page in group.pages" :key="page.name" class="db-sidebar-nav-item" :class="{ active: isCurrent(page) }">
                        <router-link :to="{ name: page.name }" class="db-sidebar-nav-menu"
                            :aria-current="isCurrent(page) ? 'page' : null">
                            <i class="fa-solid w-5 text-center" :class="page.icon" aria-hidden="true"></i>{{ page.title }}
                        </router-link>
                    </li>
                </ul>
            </section>
        </nav>
        <div class="border-t border-gray-200 pt-3">
            <p class="truncate px-3 text-sm font-medium text-heading">{{ $store.getters.authInfo.name }}</p>
            <p class="mb-2 truncate px-3 text-xs">{{ session.role }}</p>
            <router-link v-if="!$store.getters.authPlatformOnly" :to="{ name: 'admin.dashboard' }" class="db-sidebar-nav-menu text-sm">
                <i class="fa-solid fa-store w-5 text-center" aria-hidden="true"></i>My restaurant dashboard
            </router-link>
            <PlatformSignOutComponent class="db-sidebar-nav-menu text-sm">
                <i class="fa-solid fa-arrow-right-from-bracket w-5 text-center" aria-hidden="true"></i>Sign out
            </PlatformSignOutComponent>
        </div>
    </aside>
</template>

<script>
import { sections } from '../../platform/navigation';
import PlatformSignOutComponent from '../../platform/PlatformSignOutComponent.vue';

export default {
    name: 'PlatformSidebarComponent',
    components: { PlatformSignOutComponent },
    props: { session: { type: Object, required: true } },
    emits: ['close'],
    computed: {
        icon() {
            return this.$store.getters['frontendSetting/platformBranding'].theme_favicon_logo;
        },
        groups() {
            const can = this.$store.getters['platform/can'];
            return sections.map(group => ({ ...group, pages: group.pages.filter(page => !page.permission || can(page.permission)) })).filter(group => group.pages.length);
        },
    },
    methods: {
        isCurrent(page) {
            return this.$route.matched.some(route => route.name === page.name) || page.name === this.$route.meta.parent?.name;
        },
    },
};
</script>
