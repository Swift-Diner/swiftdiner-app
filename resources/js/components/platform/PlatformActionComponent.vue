<template>
    <DialogComponent :title="action.title" @close="$emit('close')">
        <form class="grid gap-4" @submit.prevent="submit">
            <p v-if="action.text" class="text-sm">{{ action.text }}</p>
            <component :is="field.choices ? 'fieldset' : 'label'" v-for="field in action.fields || []" :key="field.name" class="text-sm text-heading">
                <legend v-if="field.choices" class="db-field-title">{{ field.label }}</legend>
                <span v-else class="db-field-title">{{ field.label }}</span>
                <span v-if="field.choices" class="mt-1 grid gap-1">
                    <label v-for="choice in field.choices" :key="choice.value" class="flex items-center gap-2">
                        <input v-model="values[field.name]" type="checkbox" :value="choice.value"> {{ choice.label }}
                    </label>
                </span>
                <select v-else-if="field.options" v-model="values[field.name]" required class="db-field-control mt-1">
                    <option v-for="option in field.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <input v-else v-model="values[field.name]" :type="field.type || 'text'" :required="!field.optional" :min="field.min" :max="field.max"
                    :step="field.step" class="db-field-control mt-1">
                <span v-if="field.hint" class="mt-1 block text-xs text-paragraph">{{ field.hint }}</span>
            </component>
            <label v-if="action.reason !== false" class="text-sm text-heading"><span class="db-field-title required">Reason</span>
                <textarea v-model.trim="reason" required minlength="5" maxlength="480" class="db-field-control mt-1 !h-24"></textarea>
                <span class="mt-1 block text-xs text-paragraph">Kept in the audit log.</span>
            </label>
            <label v-if="needsCode" class="text-sm text-heading"><span class="db-field-title required">Authenticator code</span>
                <input ref="code" v-model.trim="code" required maxlength="20" autocomplete="one-time-code" class="db-field-control mt-1">
                <span class="mt-1 block text-xs text-paragraph">This change needs a new code. A code works once, so wait for the next one if you just used it.</span>
            </label>
            <p v-if="error" class="text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="flex flex-wrap justify-end gap-3">
                <button type="button" class="db-btn-outline" @click="$emit('close')">Close</button>
                <button type="submit" class="db-btn text-white" :class="action.danger ? 'bg-red-600' : 'bg-primary'" :disabled="busy">{{ action.button || action.title }}</button>
            </div>
        </form>
    </DialogComponent>
</template>

<script>
import axios from 'axios';
import alertService from '../../services/alertService';
import billingService from '../../services/billingService';
import DialogComponent from '../admin/components/DialogComponent.vue';

/**
 * Runs one staff action. Collects its fields and reason, and asks for a new authenticator code when
 * the server requires one. `action.body` can turn the form values into the request body.
 */
export default {
    name: 'PlatformActionComponent',
    components: { DialogComponent },
    props: { action: { type: Object, required: true } },
    emits: ['close', 'done'],
    data() {
        return {
            values: Object.fromEntries((this.action.fields || []).map(field => [field.name, field.value ?? ''])),
            reason: '', code: '', needsCode: false, busy: false, error: '',
        };
    },
    methods: {
        async submit() {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                if (this.needsCode) {
                    await axios.post('platform/mfa/verify', { code: this.code });
                    this.needsCode = false;
                }
                const body = this.action.body ? this.action.body(this.values) : { ...this.values };
                const { data } = await axios.post(`platform/${this.action.url}`, this.action.reason === false ? body : { ...body, reason: this.reason });
                alertService.success(data?.message || 'Done.');
                this.$emit('done', data);
                this.$emit('close');
            } catch (error) {
                this.needsCode = this.needsCode || error.response?.data?.code === 'mfa_fresh_required';
                if (error.response?.data?.code !== 'mfa_fresh_required') this.error = billingService.errors(error).join(' ');
                this.code = '';
                await this.$nextTick();
                this.$refs.code?.focus();
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>
