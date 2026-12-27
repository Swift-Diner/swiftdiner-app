<template>
    <div>
        <p v-if="error" class="db-card mb-4 p-5 text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-if="!catalogue && !error" class="db-card p-5 text-sm" role="status">Loading…</p>
        <div v-if="catalogue" class="grid grid-cols-1 gap-5">
            <p class="text-sm">Published versions never change. To change a price or limit, draft a new version. New customers get the newest published version, and current subscribers keep theirs until you move them.</p>
            <section v-for="plan in catalogue.plans" :key="plan.id" class="db-card">
                <header class="flex flex-wrap items-center justify-between gap-3 p-5 pb-3">
                    <h2 class="flex items-center gap-3 text-lg font-semibold text-heading">{{ plan.name }} <span v-if="plan.retired_at" class="db-badge red">Retired</span></h2>
                    <div v-if="!plan.retired_at" class="flex flex-wrap gap-3">
                        <button v-if="can('draft') && !plan.versions.some(isDraft)" type="button" class="db-btn border border-slate-300 bg-white text-heading" :disabled="busy" @click="draft(plan)">Draft new version</button>
                        <button v-if="can('publish')" type="button" class="db-btn text-red-700" @click="action = { title: 'Retire plan', danger: true, url: `plans/${plan.id}/retire`, text: `${plan.name} can no longer be bought. Current subscribers keep it.` }">Retire</button>
                    </div>
                </header>
                <div class="db-table-responsive">
                    <table class="db-table">
                        <thead class="db-table-head">
                            <tr><th v-for="column in ['Version', 'Status', 'Prices', 'Subscribers', 'Action']" :key="column" scope="col" class="db-table-head-th">{{ column }}</th></tr>
                        </thead>
                        <tbody class="db-table-body">
                            <tr v-for="version in plan.versions" :key="version.id" class="db-table-body-tr">
                                <td class="db-table-body-td">{{ version.version }}</td>
                                <td class="db-table-body-td">{{ version.id === plan.current_version_id ? 'On sale' : isDraft(version) ? 'Draft' : 'Earlier version' }}</td>
                                <td class="db-table-body-td">
                                    <span v-for="price in version.prices" :key="price.id" class="block whitespace-nowrap">{{ priceText(price) }}</span>
                                    <span v-if="!version.prices.length">No prices</span>
                                </td>
                                <td class="db-table-body-td">{{ version.subscribers }}</td>
                                <td class="db-table-body-td">
                                    <div class="flex flex-wrap gap-4">
                                        <button type="button" class="text-primary underline" @click="editing = { plan, version }">{{ isDraft(version) && can('draft') ? 'Edit' : 'View' }}</button>
                                        <button v-if="isDraft(version) && can('publish')" type="button" class="text-primary underline" @click="action = { title: `Publish version ${version.version}`, button: 'Publish', url: `plan-versions/${version.id}/publish`, text: `${plan.name} version ${version.version} goes on sale and can no longer be edited. Each price is first compared with its plan on Paystack.` }">Publish</button>
                                        <button v-if="can('migrate') && movable(plan, version)" type="button" class="text-primary underline" :disabled="busy" @click="preview(version)">Move subscribers</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <DialogComponent v-if="migration" title="Move subscribers" @close="migration = null">
            <p class="text-sm">
                {{ migration.plan }}, version {{ migration.from_version }} to version {{ migration.to_version }}. Paying restaurants move at their next renewal.
                Trials and assigned plans move now.
            </p>
            <div v-if="differences.length" class="mt-3 text-sm">
                <h3 class="font-semibold text-heading">What changes</h3>
                <ul class="mt-1 list-inside list-disc"><li v-for="line in differences" :key="line">{{ line }}</li></ul>
            </div>
            <h3 class="mt-3 text-sm font-semibold text-heading">{{ migration.eligible }} of {{ migration.restaurants.length }} can move</h3>
            <ul class="mt-1 max-h-60 divide-y divide-slate-200 overflow-y-auto text-sm">
                <li v-for="row in migration.restaurants" :key="row.restaurant_id" class="py-2">
                    <span class="font-medium text-heading">{{ row.restaurant }}</span>
                    <span class="block">{{ row.problem || moveText(row) }}</span>
                </li>
            </ul>
            <div class="mt-4 flex justify-end gap-3">
                <button type="button" class="db-btn text-heading" @click="migration = null">Close</button>
                <button v-if="migration.eligible" type="button" class="db-btn bg-primary text-white" @click="approve">Continue</button>
            </div>
        </DialogComponent>
        <PlatformPlanEditorComponent v-if="editing" :catalogue="catalogue" :plan="editing.plan" :version="editing.version"
            :editable="isDraft(editing.version) && can('draft')" @close="editing = null" @saved="load" />
        <PlatformActionComponent v-if="action" :action="action" @close="action = null" @done="load" />
    </div>
</template>

<script>
import axios from 'axios';
import billingService from '../../services/billingService';
import DialogComponent from '../admin/components/DialogComponent.vue';
import PlatformActionComponent from './PlatformActionComponent.vue';
import PlatformPlanEditorComponent from './PlatformPlanEditorComponent.vue';

export default {
    name: 'PlatformPlansComponent',
    components: { DialogComponent, PlatformActionComponent, PlatformPlanEditorComponent },
    data() {
        return { catalogue: null, error: '', busy: false, action: null, editing: null, migration: null };
    },
    computed: {
        differences() {
            const { limits, features } = this.migration;
            return [
                ...this.catalogue.limits.filter(({ key }) => limits.from[key] !== limits.to[key])
                    .map(({ key, label }) => `${label}: ${billingService.number(limits.from[key])} to ${billingService.number(limits.to[key])}`),
                ...this.catalogue.features.filter(({ key }) => features.from[key] !== features.to[key])
                    .map(({ key, label }) => `${label}: ${features.to[key] ? 'added' : 'removed'}`),
            ];
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        isDraft: version => version.status === 'draft',
        can(permission) {
            return this.$store.getters['platform/can'](`platform.plans.${permission}`);
        },
        priceText: price => `${billingService.price(price)}${price.provider_plan_code ? '' : ', no Paystack plan yet'}`,
        movable(plan, version) {
            return !this.isDraft(version) && version.subscribers && plan.current_version_id && version.id !== plan.current_version_id;
        },
        moveText(row) {
            const when = row.effective_at ? `Moves on ${billingService.date(row.effective_at)}` : 'Moves now';
            return row.from && row.to ? `${when}, from ${billingService.price(row.from)} to ${billingService.price(row.to)}` : when;
        },
        async load() {
            await this.perform(async () => {
                this.catalogue = (await axios.get('platform/plans')).data;
            });
        },
        async draft(plan) {
            await this.perform(async () => {
                const { data } = await axios.post(`platform/plans/${plan.id}/draft`);
                this.catalogue = (await axios.get('platform/plans')).data;
                this.editing = { plan, version: data };
            });
        },
        async preview(version) {
            await this.perform(async () => {
                const { data } = await axios.get(`platform/plan-versions/${version.id}/migration`);
                this.migration = { ...data, versionId: version.id };
            });
        },
        approve() {
            const { versionId, eligible, plan, to_version: target } = this.migration;
            this.migration = null;
            this.action = {
                title: 'Approve move', url: `plan-versions/${versionId}/migration`, body: () => ({ expected: eligible }),
                text: `${eligible} ${eligible === 1 ? 'restaurant moves' : 'restaurants move'} to ${plan} version ${target}. Tell them about any new price or limit first.`,
            };
        },
        async perform(action) {
            this.busy = true;
            this.error = '';
            try {
                await action();
            } catch (error) {
                this.error = billingService.errors(error).join(' ');
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>
