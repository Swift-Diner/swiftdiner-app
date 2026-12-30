const page = (name, path, title, icon, permission, component) => ({ name: `platform.${name}`, path, title, icon, permission, component });

/** The one list of platform pages. The sidebar and the routes are both built from it. */
export const sections = [
    { title: '', pages: [
        page('overview', 'overview', 'Overview', 'fa-gauge-high', 'platform.view', () => import('./PlatformOverviewComponent.vue')),
    ] },
    { title: 'Customers', pages: [
        page('restaurants', 'restaurants', 'Restaurants', 'fa-utensils', 'platform.view', () => import('./PlatformRestaurantsComponent.vue')),
        page('users', 'users', 'Users', 'fa-users', 'platform.view', () => import('./PlatformUsersComponent.vue')),
    ] },
    { title: 'Billing', pages: [
        page('subscriptions', 'subscriptions', 'Subscriptions', 'fa-rotate', 'platform.view', () => import('./PlatformSubscriptionsComponent.vue')),
        page('payments', 'payments', 'Payments', 'fa-receipt', 'platform.view', () => import('./PlatformPaymentsComponent.vue')),
        page('checkouts', 'checkouts', 'Checkouts', 'fa-cart-shopping', 'platform.view', () => import('./PlatformCheckoutsComponent.vue')),
        page('plans', 'plans', 'Plans', 'fa-tags', 'platform.view', () => import('./PlatformPlansComponent.vue')),
        page('events', 'events', 'Billing events', 'fa-bolt', 'platform.view', () => import('./PlatformEventsComponent.vue')),
    ] },
    { title: 'Administration', pages: [
        page('settings', 'settings', 'Settings', 'fa-gear', 'platform.settings.manage'),
        page('staff', 'staff', 'Staff', 'fa-user-shield', 'platform.staff.manage', () => import('./PlatformStaffComponent.vue')),
        page('audit', 'audit', 'Audit log', 'fa-clock-rotate-left', 'platform.audit.view', () => import('./PlatformAuditComponent.vue')),
    ] },
    { title: 'My account', pages: [
        page('security', 'security', 'Sign-in security', 'fa-key', null, () => import('./PlatformSecurityComponent.vue')),
    ] },
];

export const pages = sections.flatMap(section => section.pages);
