<template>
    <div class="auth" :class="{ 'auth-with-aside': aside }">
        <div class="auth-column">
            <header class="auth-header">
                <img v-if="logo" :src="logo" :alt="siteTitle" class="h-7 w-auto max-w-[200px] object-contain sm:h-8">
            </header>
            <main class="auth-main">
                <div class="auth-card"><slot /></div>
            </main>
        </div>
        <aside v-if="aside" class="auth-aside">
            <div class="mx-auto w-full max-w-[640px]">
                <slot name="aside">
                    <h2 class="auth-aside-title">{{ $t('auth.panel_title') }}</h2>
                    <p class="mt-3 max-w-[44ch] text-base leading-7 text-heading/80">{{ $t('auth.panel_text') }}</p>
                </slot>
                <AuthSceneComponent class="mt-8" />
            </div>
        </aside>
    </div>
</template>

<script>
import AuthSceneComponent from './AuthSceneComponent.vue';

/** The frame every account page shares: logo and form, with the restaurant panel beside them on wide screens. */
export default {
    name: 'AuthLayoutComponent',
    components: { AuthSceneComponent },
    props: { aside: { type: Boolean, default: true } },
    computed: {
        logo() {
            return this.$store.getters['frontendSetting/platformBranding'].theme_logo;
        },
        siteTitle: () => document.documentElement.dataset.siteTitle,
        language() {
            return this.$store.getters['frontendLanguage/show'].code;
        },
    },
    watch: {
        language: {
            immediate: true,
            handler(code) {
                if (this.$i18n.availableLocales.includes(code)) this.$i18n.locale = code;
            },
        },
    },
};
</script>
