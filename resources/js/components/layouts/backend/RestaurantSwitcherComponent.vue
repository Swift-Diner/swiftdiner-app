<template>
    <div class="relative mb-6" @focusout="closeWhenLeaving" @keydown.esc.stop.prevent="closeAndFocus">
        <button ref="trigger" type="button" class="switcher-trigger" aria-controls="restaurant-switcher-options"
            :aria-expanded="open" :aria-label="currentRestaurant ? `${currentRestaurant.name}, switch restaurant` : undefined"
            @click="open = !open">
            <i class="lab lab-shop text-lg text-primary" aria-hidden="true"></i>
            <span class="min-w-0 flex-1 truncate">{{ currentRestaurant?.name || 'Restaurants' }}</span>
            <i class="lab lab-arrow-down text-xs" :class="{ 'rotate-180': open }" aria-hidden="true"></i>
        </button>

        <div v-show="open" id="restaurant-switcher-options" class="switcher-options">
            <ul v-if="restaurants.length" class="max-h-56 overflow-y-auto thin-scrolling">
                <li v-for="restaurant in restaurants" :key="restaurant.id">
                    <button type="button" class="switcher-option" :aria-current="restaurant.id === restaurantId || undefined"
                        :aria-disabled="switching || undefined" @click="switchRestaurant(restaurant.id)">
                        <span class="min-w-0 flex-1 break-words">{{ restaurant.name }}</span>
                        <i v-if="restaurant.id === restaurantId" class="fa-solid fa-check text-xs" aria-hidden="true"></i>
                    </button>
                </li>
            </ul>
            <p v-else class="px-2 py-1 text-sm text-paragraph">No restaurants yet</p>

            <div class="mt-1 border-t border-slate-200 pt-1">
                <button type="button" class="switcher-option switcher-create"
                    :aria-disabled="switching || undefined" @click="navigate('restaurants.create')">
                    <i class="lab lab-plus" aria-hidden="true"></i>
                    Create New Restaurant
                </button>
                <button type="button" class="switcher-option"
                    :aria-disabled="switching || undefined" @click="navigate('restaurants.invitations')">
                    <i class="lab lab-mail" aria-hidden="true"></i>
                    Invitations
                </button>
            </div>
            <p v-if="error" class="px-2 py-1 text-sm text-red-700" role="alert">{{ error }}</p>
        </div>
    </div>
</template>

<script>
export default {
    emits: ['navigate'],
    data() {
        return { open: false, switching: false, error: '' };
    },
    computed: {
        restaurants() {
            return this.$store.getters.authRestaurants;
        },
        restaurantId() {
            return this.$store.getters.authRestaurantId;
        },
        currentRestaurant() {
            return this.restaurants.find(restaurant => restaurant.id === this.restaurantId);
        },
    },
    watch: {
        '$route.fullPath'() {
            this.open = false;
            this.error = '';
        },
    },
    mounted() {
        document.addEventListener('pointerdown', this.closeOnOutsidePress);
    },
    beforeUnmount() {
        document.removeEventListener('pointerdown', this.closeOnOutsidePress);
    },
    methods: {
        closeOnOutsidePress(event) {
            if (!this.$el.contains(event.target)) this.open = false;
        },
        closeWhenLeaving(event) {
            if (!this.$el.contains(event.relatedTarget)) this.open = false;
        },
        closeAndFocus() {
            if (!this.open) return;
            this.open = false;
            this.$refs.trigger.focus();
        },
        async switchRestaurant(id) {
            if (this.switching) return;
            if (id === this.restaurantId) {
                this.closeAndFocus();
                return;
            }

            this.switching = true;
            this.error = '';
            try {
                await this.$store.dispatch('selectRestaurant', id);
                window.location.assign(this.$router.resolve({ name: 'admin.dashboard' }).href);
            } catch (error) {
                this.error = error.response?.data?.message || 'Could not switch restaurants. Please try again.';
                this.open = true;
            } finally {
                this.switching = false;
            }
        },
        async navigate(name) {
            if (this.switching) return;
            this.closeAndFocus();
            const { invitation } = this.$route.query;
            const query = invitation ? { invitation } : {};
            await this.$router.push({ name, query });
            this.$emit('navigate');
        },
    },
};
</script>

<style scoped>
.switcher-trigger {
    @apply flex min-h-11 w-full items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-start text-sm font-semibold text-heading hover:bg-primary-light;
}

.switcher-options {
    @apply absolute inset-x-0 top-full z-50 mt-1 rounded-lg border border-slate-200 bg-white p-1 shadow-lg;
}

.switcher-option {
    @apply flex min-h-11 w-full items-center gap-2 rounded-md px-2 py-1.5 text-start text-sm hover:bg-primary-light;
}

.switcher-option[aria-current='true'] {
    @apply bg-primary-light;
}

.switcher-option[aria-current='true'],
.switcher-create {
    @apply font-semibold text-blue-800;
}

.switcher-trigger:focus-visible,
.switcher-option:focus-visible {
    @apply outline outline-2 -outline-offset-2 outline-primary;
}

.switcher-option[aria-disabled='true'] {
    @apply cursor-wait opacity-60;
}
</style>
