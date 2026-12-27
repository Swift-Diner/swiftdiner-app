const meta = { isFrontend: false, auth: true, resume: true };

export default [
    {
        path: '/billing',
        component: () => import('../../components/admin/billing/BillingComponent.vue'),
        meta,
        children: [
            { path: '', name: 'billing', component: () => import('../../components/admin/billing/BillingOverviewComponent.vue'), meta },
            { path: 'plans', name: 'billing.plans', redirect: to => ({ name: 'billing', query: to.query, hash: '#plans' }) },
            { path: 'change/:price(\\d+)', name: 'billing.change', component: () => import('../../components/admin/billing/BillingChangeComponent.vue'), meta },
            { path: 'checkout/:reference', name: 'billing.checkout', component: () => import('../../components/admin/billing/BillingCheckoutComponent.vue'), meta },
        ],
    },
];
