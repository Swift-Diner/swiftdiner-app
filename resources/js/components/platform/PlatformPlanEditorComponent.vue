<template>
    <DialogComponent :title="`${plan.name}, version ${version.version}`" @close="$emit('close')">
        <form class="grid gap-5 text-sm" @submit.prevent="save">
            <fieldset :disabled="!editable" class="grid gap-3 sm:grid-cols-2">
                <legend class="mb-2 font-semibold text-heading">Limits</legend>
                <label v-for="limit in catalogue.limits" :key="limit.key" class="text-heading">{{ limit.label }}
                    <input v-model.number="limits[limit.key]" type="number" min="0" max="100000000" step="1" required class="db-field-control mt-1">
                </label>
            </fieldset>
            <fieldset :disabled="!editable" class="grid gap-2">
                <legend class="mb-2 font-semibold text-heading">Features</legend>
                <label v-for="feature in catalogue.features" :key="feature.key" class="flex items-center gap-2 text-heading">
                    <input v-model="features[feature.key]" type="checkbox"> {{ feature.label }}
                </label>
            </fieldset>
            <fieldset :disabled="!editable" class="grid gap-4">
                <legend class="mb-2 font-semibold text-heading">Prices</legend>
                <p>To publish, each currency needs a monthly and a yearly price, each with its own Paystack plan.</p>
                <div v-for="(price, index) in prices" :key="index" class="grid grid-cols-2 gap-3 rounded-lg border border-slate-200 p-3">
                    <label class="text-heading">Billed
                        <select v-model="price.interval" required class="db-field-control mt-1"><option value="monthly">Monthly</option><option value="annually">Yearly</option></select>
                    </label>
                    <label class="text-heading">Currency
                        <input v-model.trim="price.currency" required minlength="3" maxlength="3" pattern="[A-Za-z]{3}" placeholder="Three letters" class="db-field-control mt-1 uppercase placeholder:normal-case">
                    </label>
                    <label class="text-heading">Amount
                        <input v-model="price.amount" type="number" min="0.01" step="0.01" required class="db-field-control mt-1">
                    </label>
                    <label class="text-heading">Paystack plan code
                        <input v-model.trim="price.provider_plan_code" pattern="PLN_[A-Za-z0-9_]+" maxlength="100" placeholder="PLN_" class="db-field-control mt-1">
                    </label>
                    <button v-if="editable" type="button" class="w-fit text-red-700 underline" @click="prices.splice(index, 1)">Remove price</button>
                </div>
                <button v-if="editable" type="button" class="db-btn w-fit border border-slate-300 bg-white text-heading" @click="addPrice">Add price</button>
            </fieldset>
            <p v-if="error" class="text-red-700" role="alert">{{ error }}</p>
            <div class="flex justify-end gap-3">
                <button type="button" class="db-btn text-heading" @click="$emit('close')">Close</button>
                <button v-if="editable" type="submit" class="db-btn bg-primary text-white" :disabled="busy">Save draft</button>
            </div>
        </form>
    </DialogComponent>
</template>

<script>
import axios from 'axios';
import alertService from '../../services/alertService';
import billingService from '../../services/billingService';
import DialogComponent from '../admin/components/DialogComponent.vue';

export default {
    name: 'PlatformPlanEditorComponent',
    components: { DialogComponent },
    props: {
        catalogue: { type: Object, required: true },
        plan: { type: Object, required: true },
        version: { type: Object, required: true },
        editable: { type: Boolean, required: true },
    },
    emits: ['close', 'saved'],
    data() {
        return {
            limits: { ...this.version.limits },
            features: { ...this.version.features },
            prices: this.version.prices.map(price => ({ ...price, amount: price.amount / 100 })),
            busy: false,
            error: '',
        };
    },
    methods: {
        addPrice() {
            this.prices.push({ interval: 'monthly', currency: this.prices[0]?.currency || '', amount: '', provider_plan_code: '' });
        },
        async save() {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                await axios.put(`platform/plan-versions/${this.version.id}`, {
                    limits: this.limits,
                    features: this.features,
                    prices: this.prices.map(price => ({
                        interval: price.interval, currency: price.currency.toUpperCase(), amount: Math.round(price.amount * 100),
                        provider_plan_code: price.provider_plan_code || null,
                    })),
                });
                alertService.success('Draft saved.');
                this.$emit('saved');
                this.$emit('close');
            } catch (error) {
                this.error = billingService.errors(error).join(' ');
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>
