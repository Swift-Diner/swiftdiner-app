<template>
    <div class="grid gap-5 md:grid-cols-[minmax(12rem,1fr)_3fr]">
        <nav class="db-card grid grid-cols-2 gap-x-2 self-start p-3 sm:grid-cols-3 md:block" aria-label="Platform settings">
            <router-link v-for="section in sections" :key="section.name" :to="{ name: section.name }"
                class="db-tab-btn" :class="{ active: $route.matched.some(route => route.name === section.name) }">
                {{ section.label }}
            </router-link>
        </nav>
        <div class="min-w-0"><router-view /></div>
    </div>
</template>

<script>
import { platformSettingSections } from '../../router/modules/platformSettingRoutes';

export default {
    data: () => ({ sections: platformSettingSections }),
};
</script>
