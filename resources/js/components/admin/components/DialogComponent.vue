<template>
    <dialog ref="dialog" class="db-card max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg overflow-y-auto p-0 text-paragraph backdrop:bg-black/60"
        :aria-label="title" @cancel.prevent="$emit('close')" @keydown.esc.stop.prevent="$emit('close')">
        <div class="db-card-header !items-start !flex-row !justify-between">
            <h2 class="db-card-title min-w-0 flex-1 break-words">{{ title }}</h2>
            <button type="button" class="xmark-btn shrink-0" aria-label="Close" @click="$emit('close')">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
        <div class="db-card-body">
            <slot />
        </div>
    </dialog>
</template>

<script>
/** The browser's own dialog keeps focus inside, closes with Escape, and returns focus afterwards. */
export default {
    name: 'DialogComponent',
    props: { title: { type: String, required: true } },
    emits: ['close'],
    mounted() {
        this.$refs.dialog.showModal();
    },
    beforeUnmount() {
        this.$refs.dialog.close();
    },
};
</script>
