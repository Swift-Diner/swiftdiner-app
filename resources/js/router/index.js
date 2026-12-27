import { createRouter, createWebHistory } from "vue-router";
import ENV from '../config/env';
import appService from "../services/appService";
import DashboardComponent from "../components/admin/dashboard/DashboardComponent";
import NotFoundComponent from "../components/frontend/otherPage/NotFoundComponent";
import ExceptionComponent from "../components/frontend/otherPage/ExceptionComponent";
import store from "../store";
import authRoutes from "./modules/authRoutes";
import settingRoutes from "./modules/settingRoutes";
import offerRoutes from "./modules/offerRoutes";
import itemRoutes from "./modules/itemRoutes";
import customerRoutes from "./modules/customerRoutes";
import administratorRoutes from "./modules/administratorRoutes";
import employeeRoutes from "./modules/employeeRoutes";
import salesReportRoutes from "./modules/salesReportRoutes";
import itemsReportRoutes from "./modules/itemsReportRoutes";
import posRoutes from "./modules/posRoutes";
import profileRoutes from "./modules/profileRoutes";
import posOrderRoutes from "./modules/posOrderRoutes";
import transactionRoutes from "./modules/transactionRoutes";
import creditBalanceReportRoutes from "./modules/creditBalanceReportRoutes";
import tableOrderRoutes from "./modules/tableOrderRoutes";
import adminTableOrderRoutes from "./modules/adminTableOrderRoutes";
import diningTableRoutes from "./modules/diningTableRoutes";
import kitchenDisplaySystemRoutes from "./modules/kitchenDisplaySystemRoutes";
import orderStatusScreenRoutes from "./modules/orderStatusScreenRoutes";
import waiterRoutes from "./modules/waiterRoutes";
import chefRoutes from "./modules/chefRoutes";
import billingRoutes from "./modules/billingRoutes";
import platformRoutes from "./modules/platformRoutes";


const baseRoutes = [
    {
        path: "/dashboard",
        redirect: { name: "admin.dashboard" },
    },
    {
        path: "/:pathMatch(.*)*",
        name: "route.notFound",
        component: NotFoundComponent,
        meta: {
            isFrontend: true,
        },
    },
    {
        path: "/exception",
        name: "route.exception",
        component: ExceptionComponent,
    },
    {
        path: "/",
        component: DashboardComponent,
        name: "admin.dashboard",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "dashboard",
            breadcrumb: "dashboard",
        },
    },
    {
        path: '/restaurants/new',
        name: 'restaurants.create',
        component: () => import('../components/admin/restaurants/RestaurantCreateComponent.vue'),
        meta: { isFrontend: false, auth: true },
    },
    {
        path: '/restaurants/invitations',
        name: 'restaurants.invitations',
        component: () => import('../components/admin/restaurants/RestaurantInvitationsComponent.vue'),
        meta: { isFrontend: false, auth: true },
    },
];

export const routes = baseRoutes.concat(
    authRoutes,
    settingRoutes,
    offerRoutes,
    itemRoutes,
    customerRoutes,
    administratorRoutes,
    employeeRoutes,
    salesReportRoutes,
    itemsReportRoutes,
    profileRoutes,
    posRoutes,
    posOrderRoutes,
    transactionRoutes,
    creditBalanceReportRoutes,
    tableOrderRoutes,
    adminTableOrderRoutes,
    diningTableRoutes,
    kitchenDisplaySystemRoutes,
    orderStatusScreenRoutes,
    waiterRoutes,
    chefRoutes,
    billingRoutes,
    platformRoutes
);

const permission = store.getters.authPermission;
appService.recursiveRouter(routes, permission);

const API_URL = ENV.API_URL;
const router = createRouter({
    linkActiveClass: "active",
    mode: 'history',
    history: createWebHistory(),
    routes,
});

router.beforeEach((to, from, next) => {
    if (to.meta.isTable && sessionStorage.getItem('table-cart-scope') !== to.params.slug) {
        store.dispatch('tableCart/resetCart');
        sessionStorage.setItem('table-cart-scope', to.params.slug);
    }
    const dashboard = to.name === 'admin.dashboard';
    const creating = to.name === 'restaurants.create' || (dashboard && to.query.createRestaurant === '1');
    const reviewingInvitations = to.name === 'restaurants.invitations' || (dashboard && Boolean(to.query.invitation));
    const workspaceQuery = to.query.invitation ? { invitation: to.query.invitation } : {};
    if (creating || to.query.createRestaurant === '1') workspaceQuery.createRestaurant = '1';
    if (!workspaceQuery.invitation && (reviewingInvitations || to.query.restaurantInvitations === '1')) {
        workspaceQuery.restaurantInvitations = '1';
    }

    if (to.meta.auth === true) {
        if (!store.getters.authStatus) {
            next({ name: 'auth.login', query: to.meta.resume ? { next: to.fullPath } : workspaceQuery });
        } else if ((dashboard && store.getters.authNeedsRestaurantVerification)
            || ((creating || reviewingInvitations) && !store.getters.authRestaurantVerified)) {
            next({ name: 'auth.workspaceEmailVerification', query: workspaceQuery });
        } else if (dashboard && (creating || reviewingInvitations || to.query.restaurantInvitations === '1')) {
            const query = to.query.invitation ? { invitation: to.query.invitation } : {};
            next({ name: creating ? 'restaurants.create' : 'restaurants.invitations', query });
        } else if (dashboard && store.getters.authPlatformOnly) {
            next({ name: 'platform' });
        } else {
            if (to.meta.isFrontend === false) {
                if (to.meta.access === false && to.name !== 'admin.dashboard') {
                    next({
                        name: "route.exception",
                    });
                } else {
                    next();
                }
            } else {
                next();
            }
        }
    } else if (to.name === "auth.login" && store.getters.authStatus) {
        next({
            name: to.query.verifyEmail === '1' ? 'auth.workspaceEmailVerification' : 'admin.dashboard',
            query: workspaceQuery,
        });
    } else {
        next();
    }
});
export default router;
