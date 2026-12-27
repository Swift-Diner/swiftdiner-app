import { pages } from '../../components/platform/navigation';

const secure = { isFrontend: false, auth: true, resume: true, layout: 'platform' };
const detail = (path, name, title, parent, component) => ({
    path, name, component, meta: { ...secure, title, permission: 'platform.view', parent },
});

export default [
    {
        path: '/platform',
        name: 'platform',
        redirect: { name: 'platform.overview' },
        component: () => import('../../components/platform/PlatformComponent.vue'),
        meta: secure,
        children: [
            ...pages.map(({ path, name, component, title, permission }) => ({ path, name, component, meta: { ...secure, title, permission } })),
            detail('users/:id(\\d+)', 'platform.user', 'User', { name: 'platform.users', title: 'users' }, () => import('../../components/platform/PlatformUserComponent.vue')),
            detail('restaurants/:id(\\d+)', 'platform.restaurant', 'Restaurant', { name: 'platform.restaurants', title: 'restaurants' }, () => import('../../components/platform/PlatformRestaurantComponent.vue')),
        ],
    },
];
