<template>
    <div class="grid min-w-0 grid-cols-1 gap-5">
        <header class="db-breadcrumb !items-start !pt-0 sm:!items-center">
            <h1 class="db-breadcrumb-title">Billing</h1>
            <p class="text-sm">{{ summary.restaurant_name }}</p>
        </header>

        <p v-if="error" class="db-card p-4 text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-if="summary.pending_checkout" class="db-card flex flex-wrap items-center justify-between gap-3 p-4 text-sm" role="status">
            A payment for {{ summary.pending_checkout.plan }} has not been confirmed yet.
            <router-link class="font-semibold text-primary underline" :to="{ name: 'billing.checkout', params: { reference: summary.pending_checkout.reference } }">Check payment</router-link>
        </p>

        <section class="db-card" aria-labelledby="billing-plan">
            <header class="db-card-header !flex-row !justify-between">
                <h2 id="billing-plan" class="db-card-title">{{ summary.plan?.name || 'No plan' }}</h2>
                <span class="db-badge" :class="status.tone">{{ status.label }}</span>
            </header>
            <div class="db-card-body">
                <p class="text-sm">{{ status.text }}</p>
                <p v-if="summary.subscription?.renewal_being_set_up" class="mt-2 text-sm">Your renewal is being set up. No action is needed.</p>

                <div v-if="summary.change" class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-heading" role="status">
                    <p>{{ changeText }}</p>
                    <button v-if="summary.change.can_undo" type="button" class="db-btn-outline mt-3" :disabled="busy" @click="undo">
                        {{ summary.change.type === 'cancellation' ? 'Keep my plan' : 'Undo this change' }}
                    </button>
                </div>

                <button v-if="offer" type="button" class="db-btn mt-4 bg-primary text-white" @click="trying = true">Start {{ offer.days }}-day free trial</button>
                <div v-if="summary.subscription?.can_update_payment" class="mt-4 flex flex-wrap gap-3">
                    <button type="button" class="db-btn-outline primary" :disabled="busy" @click="manage">Update payment method</button>
                    <button v-if="!summary.change" type="button" class="db-btn-outline danger" :disabled="busy" @click="cancelling = true">Cancel plan</button>
                </div>
            </div>
        </section>

        <PlanPickerComponent :key="`${summary.state}-${summary.plan?.code}`" :summary="summary" @trial="trying = true" />

        <section class="db-card" aria-labelledby="billing-usage">
            <header class="db-card-header !items-start">
                <h2 id="billing-usage" class="db-card-title">Usage</h2>
            </header>
            <UsageListComponent class="db-card-body" :usage="summary.usage" :counts-only="['none', 'expired'].includes(summary.state)" />
        </section>

        <section class="db-card min-w-0" aria-labelledby="billing-invoices">
            <header class="db-card-header !items-start">
                <h2 id="billing-invoices" class="db-card-title">Invoices</h2>
            </header>
            <p v-if="!summary.invoices.length" class="db-card-body text-sm">Your payments will be listed here.</p>
            <div v-else class="db-table-responsive">
                <table class="db-table">
                    <thead class="db-table-head">
                        <tr>
                            <th v-for="heading in ['Date', 'Description', 'Amount', 'Status', 'Reference']" :key="heading" scope="col" class="db-table-head-th">{{ heading }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body">
                        <tr v-for="invoice in summary.invoices" :key="invoice.id" class="db-table-body-tr">
                            <td class="db-table-body-td">{{ date(invoice.paid_at) }}</td>
                            <td class="db-table-body-td">{{ invoice.description }}</td>
                            <td class="db-table-body-td">
                                {{ money(invoice.amount, invoice.currency) }}
                                <span v-if="invoice.refunded_amount" class="block text-xs">{{ money(invoice.refunded_amount, invoice.currency) }} refunded</span>
                            </td>
                            <td class="db-table-body-td capitalize">{{ invoice.status }}</td>
                            <td class="db-table-body-td">{{ invoice.reference }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="summary.contact" class="db-card" aria-labelledby="billing-contact">
            <header class="db-card-header !items-start">
                <h2 id="billing-contact" class="db-card-title">Billing contact</h2>
            </header>
            <div class="db-card-body">
                <p class="text-sm">Reminders and payment problems are sent here.</p>
                <p v-if="summary.contact.review_required" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-heading" role="status">
                    This restaurant changed owner. Check that these details and the payment method are yours.
                </p>
                <form class="mt-4 grid gap-4 sm:grid-cols-2" @submit.prevent="saveContact">
                    <label>
                        <span class="db-field-title required">Name</span>
                        <input v-model.trim="contact.name" required maxlength="190" autocomplete="name" class="db-field-control">
                    </label>
                    <label>
                        <span class="db-field-title required">Email</span>
                        <input v-model.trim="contact.email" type="email" required maxlength="254" autocomplete="email" class="db-field-control">
                    </label>
                    <button type="submit" class="db-btn w-fit bg-primary text-white" :disabled="busy">Save contact</button>
                </form>
            </div>
        </section>

        <DialogComponent v-if="trying && offer" title="Start your free trial?" @close="trying = false">
            <p class="text-sm">
                {{ summary.restaurant_name }} gets {{ offer.plan }} for {{ offer.days }} days, except online diner payments. You do not need a card, and nothing is charged
                when the trial ends.
            </p>
            <p class="mt-3 text-sm">You can use one free trial, so start it at the restaurant where you want it. Subscribe before it ends to keep the plan.</p>
            <p v-if="error" class="mt-3 text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="mt-4 flex flex-wrap justify-end gap-3">
                <button type="button" class="db-btn-outline" @click="trying = false">Not now</button>
                <button type="button" class="db-btn bg-primary text-white" :disabled="busy" @click="startTrial">Start free trial</button>
            </div>
        </DialogComponent>

        <DialogComponent v-if="cancelling" title="Cancel this plan?" @close="cancelling = false">
            <p class="text-sm">
                You keep {{ summary.plan.name }} until {{ date(summary.subscription.period_end) }}. After that, new orders pause and you cannot add branches,
                staff, tables, or menu items. Your menu and records stay available, and you can choose a plan again at any time.
            </p>
            <label class="mt-4 block text-sm text-heading">Reason (optional)
                <textarea v-model.trim="reason" maxlength="500" class="db-field-control mt-1"></textarea>
            </label>
            <p v-if="error" class="mt-3 text-sm text-red-700" role="alert">{{ error }}</p>
            <div class="mt-4 flex flex-wrap justify-end gap-3">
                <button type="button" class="db-btn-outline" @click="cancelling = false">Keep plan</button>
                <button type="button" class="db-btn bg-red-600 text-white" :disabled="busy" @click="cancel">Cancel plan</button>
            </div>
        </DialogComponent>
    </div>
</template>

<script>
import axios from 'axios';
import alertService from '../../../services/alertService';
import billingService from '../../../services/billingService';
import DialogComponent from '../components/DialogComponent.vue';
import PlanPickerComponent from './PlanPickerComponent.vue';
import UsageListComponent from './UsageListComponent.vue';

export default {
    name: 'BillingOverviewComponent',
    components: { DialogComponent, PlanPickerComponent, UsageListComponent },
    props: { summary: { type: Object, required: true } },
    data() {
        return {
            busy: false,
            error: '',
            cancelling: false,
            trying: false,
            reason: '',
            contact: { name: this.summary.contact?.name || '', email: this.summary.contact?.email || '' },
        };
    },
    computed: {
        offer() {
            return this.summary.trial_offer;
        },
        status() {
            const { state, subscription, access_ends_at: endsAt, change, open } = this.summary;
            const next = this.offer ? `Try ${this.offer.plan} free for ${this.offer.days} days, or subscribe to a plan below.` : 'Subscribe to a plan below.';
            const ends = billingService.dateTime(endsAt);
            const price = subscription?.price && billingService.price(subscription.price);
            return {
                unmanaged: { label: 'Not subscribed', tone: 'blue', text: `${next} Nothing is limited for now.` },
                none: { label: 'Not subscribed', tone: open ? 'blue' : 'red', text: open ? next : `New orders are paused. ${next}` },
                trialing: { label: 'Free trial', tone: 'blue', text: `Your trial ends on ${ends}. Subscribe before then to keep your plan.` },
                active: price
                    ? { label: 'Active', tone: 'green', text: change ? `${price}. Paid until ${ends}.` : `${price}. Renews on ${ends}.` }
                    : { label: 'Active', tone: 'green', text: `This plan is provided by SwiftDinner until ${ends}.` },
                grace: { label: 'Payment failed', tone: 'red', text: `The last renewal payment did not go through. Access continues until ${ends}. Choose your plan again to pay now.` },
                expired: { label: 'Ended', tone: 'red', text: `Your ${subscription?.source === 'trial' ? 'free trial' : 'plan'} has ended${open ? '' : ' and new orders are paused'}. Subscribe to a plan below to continue. Your menu and records stay available.` },
            }[state];
        },
        changeText() {
            const { type, plan, price, effective_at: at, confirmed } = this.summary.change;
            const when = billingService.date(at);
            const text = type === 'cancellation' ? `Your plan ends on ${when}.`
                : `You move to ${plan}${price ? ` at ${billingService.price(price)}` : ''} on ${when}.`;
            return confirmed ? text : `${text} We are confirming this with Paystack.`;
        },
    },
    methods: {
        date: value => billingService.date(value),
        money: (amount, currency) => billingService.money(amount, currency),
        async perform(action, message) {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            try {
                await action(`restaurants/${this.summary.restaurant_id}/billing`);
                if (message) alertService.success(message);
                await this.$store.dispatch('billing/refresh');
            } catch (error) {
                if (!axios.isCancel(error)) this.error = billingService.errors(error).join(' ');
            } finally {
                this.busy = false;
            }
        },
        startTrial() {
            return this.perform(async url => {
                await axios.post(`${url}/trial`);
                this.trying = false;
            }, 'Your free trial has started.');
        },
        undo() {
            return this.perform(url => axios.post(`${url}/resume`), 'Your plan will renew as before.');
        },
        cancel() {
            return this.perform(async url => {
                await axios.post(`${url}/cancel`, { reason: this.reason || null });
                this.cancelling = false;
            }, 'Cancellation scheduled.');
        },
        manage() {
            return this.perform(async url => {
                const { data } = await axios.post(`${url}/management-link`);
                window.location.assign(data.url);
            });
        },
        saveContact() {
            return this.perform(url => axios.patch(`${url}/contact`, this.contact), 'Billing contact saved.');
        },
    },
};
</script>
