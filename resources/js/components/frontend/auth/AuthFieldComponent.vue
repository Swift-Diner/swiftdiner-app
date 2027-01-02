<template>
    <div>
        <label :for="id" class="auth-label">{{ label }}</label>
        <div class="relative">
            <input :id="id" ref="input" v-bind="$attrs" :type="shown ? 'text' : type" :value="modelValue" class="auth-input"
                :class="{ 'auth-input-invalid': error, 'ltr:pr-20 rtl:pl-20': type === 'password' }"
                :aria-invalid="error ? 'true' : null" :aria-describedby="error || hint ? `${id}-note` : null"
                @input="$emit('update:modelValue', $event.target.value)">
            <button v-if="type === 'password'" type="button" class="auth-reveal" :aria-controls="id"
                :aria-label="$t(shown ? 'auth.hide_password' : 'auth.show_password')" @click="shown = !shown">
                {{ $t(shown ? 'auth.hide' : 'auth.show') }}
            </button>
        </div>
        <p v-if="error" :id="`${id}-note`" class="auth-error">{{ error }}</p>
        <p v-else-if="hint" :id="`${id}-note`" class="mt-1.5 text-sm">{{ hint }}</p>
    </div>
</template>

<script>
export default {
    name: 'AuthFieldComponent',
    inheritAttrs: false,
    props: {
        id: { type: String, required: true },
        label: { type: String, required: true },
        modelValue: { type: String, default: '' },
        type: { type: String, default: 'text' },
        error: { type: String, default: '' },
        hint: { type: String, default: '' },
    },
    emits: ['update:modelValue'],
    data: () => ({ shown: false }),
    methods: {
        focus() {
            this.$refs.input.focus();
        },
    },
};
</script>
