<template>
    <aside class="platform-sidebar">
        <div class="flex items-center justify-between gap-3 px-5 pb-5 pt-6">
            <router-link :to="{ name: 'platform.overview' }" class="min-w-0">
                <span class="block truncate text-lg font-semibold leading-6 text-white">{{ session.name }}</span>
                <span class="block text-xs text-[#9fc0b1]">Platform admin</span>
            </router-link>
            <button type="button" class="fa-solid fa-xmark p-2 text-lg text-white lg:hidden" aria-label="Close menu" @click="$emit('close')"></button>
        </div>
        <nav class="flex-auto overflow-y-auto px-3 pb-6 thin-scrolling" aria-label="Platform">
            <section v-for="group in groups" :key="group.title" class="mt-5 first:mt-0">
                <h2 v-if="group.title" class="mb-1 px-3 text-xs font-medium text-[#9fc0b1]">{{ group.title }}</h2>
                <router-link v-for="page in group.pages" :key="page.name" :to="{ name: page.name }" class="platform-link" :class="{ current: isCurrent(page) }"
                    :aria-current="isCurrent(page) ? 'page' : null">
                    <i class="fa-solid w-5 text-center text-sm" :class="page.icon" aria-hidden="true"></i>{{ page.title }}
                </router-link>
            </section>
        </nav>
        <div class="border-t border-white/10 px-3 py-4">
            <p class="truncate px-3 text-sm font-medium text-white">{{ $store.getters.authInfo.name }}</p>
            <p class="mb-2 truncate px-3 text-xs text-[#9fc0b1]">{{ session.role }}</p>
            <router-link v-if="!$store.getters.authPlatformOnly" :to="{ name: 'admin.dashboard' }" class="platform-link">
                <i class="fa-solid fa-store w-5 text-center text-sm" aria-hidden="true"></i>My restaurant dashboard
            </router-link>
            <PlatformSignOutComponent class="platform-link w-full">
                <i class="fa-solid fa-arrow-right-from-bracket w-5 text-center text-sm" aria-hidden="true"></i>Sign out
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
        groups() {
            const can = this.$store.getters['platform/can'];
            return sections.map(group => ({ ...group, pages: group.pages.filter(page => !page.permission || can(page.permission)) })).filter(group => group.pages.length);
        },
    },
    methods: {
        isCurrent(page) {
            return page.name === this.$route.name || page.name === this.$route.meta.parent?.name;
        },
    },
};
</script>
