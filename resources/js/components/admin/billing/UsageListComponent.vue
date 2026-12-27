<template>
    <ul class="grid gap-4 sm:grid-cols-2">
        <li v-for="entry in entries" :key="entry.key">
            <div class="flex items-baseline justify-between gap-3 text-sm">
                <span class="text-heading">{{ entry.label }}</span>
                <span class="whitespace-nowrap font-medium text-heading">
                    {{ number(entry.used) }}<template v-if="entry.allowed !== null"> of {{ number(entry.allowed) }}</template>
                </span>
            </div>
            <div v-if="entry.allowed !== null" class="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-200" aria-hidden="true">
                <div class="h-full rounded-full" :class="tone(entry)" :style="{ width: share(entry) + '%' }"></div>
            </div>
            <p v-if="note(entry)" class="mt-1 text-xs text-paragraph">{{ note(entry) }}</p>
        </li>
    </ul>
</template>

<script>
import billingService from '../../../services/billingService';

export default {
    name: 'UsageListComponent',
    props: {
        usage: { type: Array, required: true },
        /** Without a plan every allowance is zero, so only the counts mean anything. */
        countsOnly: { type: Boolean, default: false },
    },
    computed: {
        entries() {
            return this.countsOnly ? this.usage.map(entry => ({ ...entry, allowed: null, resets_at: null })) : this.usage;
        },
    },
    methods: {
        number: value => billingService.number(value),
        share: ({ used, allowed }) => (allowed ? Math.min(100, Math.round((used / allowed) * 100)) : (used ? 100 : 0)),
        tone(entry) {
            if (entry.used >= entry.allowed) return 'bg-red-500';
            return this.share(entry) >= 80 ? 'bg-amber-500' : 'bg-primary';
        },
        note({ used, allowed, resets_at: resets }) {
            const notes = [];
            if (allowed !== null && used > allowed) notes.push(`${this.number(used - allowed)} over the limit. Nothing is removed, but you cannot add more.`);
            else if (allowed !== null && used === allowed) notes.push('Limit reached.');
            if (resets) notes.push(`Resets on ${billingService.utcDate(resets)}.`);
            return notes.join(' ');
        },
    },
};
</script>
