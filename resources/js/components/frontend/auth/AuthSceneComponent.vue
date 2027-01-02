<template>
    <div class="auth-scene" :class="{ ready }" :style="{ '--scene-brand': `url(${brandParts})` }" aria-hidden="true">
        <!-- "loading" comes first, or the browser starts the download before it knows the panel is hidden on phones -->
        <img loading="lazy" :src="picture" width="1368" height="1014" alt="" @load="show">
    </div>
</template>

<script>
import picture from '../../../../images/auth/restaurant.webp';
import brandParts from '../../../../images/auth/restaurant-brand.webp';

/** A 3D restaurant where an order travels from a table to the kitchen, tinted with the site's brand colour. Decorative. */
export default {
    name: 'AuthSceneComponent',
    data: () => ({ picture, brandParts, ready: false }),
    methods: {
        /** Waits for the brand-coloured parts too, so they never flash white. */
        async show() {
            const parts = new Image();
            parts.src = brandParts;
            await parts.decode().catch(() => {});
            this.ready = true;
        },
    },
};
</script>
