<template>
    <dialog ref="dialog" class="w-[calc(100%-2rem)] max-w-lg rounded-lg bg-white p-0 shadow-xl backdrop:bg-black/60"
        :aria-label="title" @cancel.prevent="$emit('close')">
        <div class="flex items-start justify-between gap-4 border-b border-slate-200 p-4">
            <h2 class="text-lg font-semibold text-heading">{{ title }}</h2>
            <button type="button" class="fa-solid fa-xmark p-1 text-lg text-paragraph" aria-label="Close" @click="$emit('close')"></button>
        </div>
        <div class="p-4">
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
