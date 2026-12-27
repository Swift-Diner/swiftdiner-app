<template>
    <div>
        <p v-if="error" class="db-card p-5 text-sm text-red-700" role="alert">{{ error }}</p>
        <p v-else-if="!directory" class="db-card p-5 text-sm" role="status">Loading…</p>
        <div v-else class="grid grid-cols-1 gap-5">
            <section class="db-card">
                <header class="flex flex-wrap items-center justify-between gap-3 p-5 pb-3">
                    <h2 class="text-lg font-semibold text-heading">Platform staff</h2>
                    <button type="button" class="db-btn bg-primary text-white" @click="edit()">Add staff member</button>
                </header>
                <div class="db-table-responsive">
                    <table class="db-table">
                        <thead class="db-table-head">
                            <tr><th v-for="column in ['Name', 'Role', 'Added permissions', 'Two-step sign-in', 'Action']" :key="column" scope="col" class="db-table-head-th">{{ column }}</th></tr>
                        </thead>
                        <tbody class="db-table-body">
                            <tr v-for="person in directory.staff" :key="person.id" class="db-table-body-tr">
                                <td class="db-table-body-td">{{ person.name }}<span class="block text-xs">{{ person.email }}</span></td>
                                <td class="db-table-body-td">{{ person.role_label }}</td>
                                <td class="db-table-body-td">{{ person.extra_permissions.map(label).join(', ') || 'None' }}</td>
                                <td class="db-table-body-td">{{ person.mfa_enrolled ? 'On' : 'Off' }}</td>
                                <td class="db-table-body-td">
                                    <div class="flex flex-wrap gap-4">
                                        <button type="button" class="text-primary underline" @click="edit(person)">Edit</button>
                                        <button v-if="person.mfa_enrolled" type="button" class="text-primary underline" @click="action = { title: 'Reset two-step sign-in', url: `staff/${person.id}/reset-mfa`, text: `Confirm that it is really ${person.name} who asked. This turns two-step sign-in off and signs them out everywhere. They can turn it on again afterwards.` }">Reset two-step sign-in</button>
                                        <button type="button" class="text-red-700 underline" @click="action = { title: 'Remove platform access', button: 'Remove access', danger: true, url: `staff/${person.id}/revoke`, text: `${person.name} loses access to this area now. Their restaurant access does not change.` }">Remove</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
            <section class="db-card p-5">
                <h2 class="text-lg font-semibold text-heading">What each role can do</h2>
                <dl class="mt-3 grid gap-4 text-sm lg:grid-cols-3">
                    <div v-for="role in directory.roles" :key="role.key">
                        <dt class="font-semibold text-heading">{{ role.label }}</dt>
                        <dd><ul class="mt-1 list-inside list-disc"><li v-for="permission in role.permissions" :key="permission">{{ permission }}</li></ul></dd>
                    </div>
                </dl>
            </section>
        </div>
        <PlatformActionComponent v-if="action" :action="action" @close="action = null" @done="load" />
    </div>
</template>

<script>
import axios from 'axios';
import billingService from '../../services/billingService';
import PlatformActionComponent from './PlatformActionComponent.vue';

export default {
    name: 'PlatformStaffComponent',
    components: { PlatformActionComponent },
    data() {
        return { directory: null, error: '', action: null };
    },
    mounted() {
        this.load();
    },
    methods: {
        label(key) {
            return this.directory.grantable.find(permission => permission.key === key)?.label || key;
        },
        async load() {
            try {
                this.directory = (await axios.get('platform/staff')).data;
            } catch (error) {
                this.error = billingService.errors(error)[0];
            }
        },
        edit(person = null) {
            this.action = {
                title: person ? `Edit access for ${person.name}` : 'Add staff member',
                button: 'Save access',
                url: 'staff',
                text: person ? '' : 'Use the email address of an existing, verified account.',
                fields: [
                    ...(person ? [] : [{ name: 'email', label: 'Email', type: 'email' }]),
                    { name: 'role', label: 'Role', value: person?.role || 'support', options: this.directory.roles.map(role => ({ value: role.key, label: role.label })) },
                    { name: 'extra_permissions', label: 'Added permissions', value: [...(person?.extra_permissions || [])], choices: this.directory.grantable.map(permission => ({ value: permission.key, label: permission.label })) },
                ],
                body: values => ({ ...values, email: person?.email || values.email }),
            };
        },
    },
};
</script>
