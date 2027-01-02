import { useToast } from 'vue-toastification';
import i18n from '../i18n';
import router, { routes } from '../router';
import store from '../store';
import alertService from './alertService';
import appService from './appService';

const { t } = i18n.global;

export default {
    /**
     * Opens the right page after someone signs in, by password or through Google.
     * Set confirmEmail for a new account whose email address still has to be confirmed.
     */
    async open(session, query = {}, { confirmEmail = false } = {}) {
        await store.dispatch('restoreRestaurant');
        appService.recursiveRouter(routes, store.getters.authPermission);
        alertService.success(session.message);
        if (session.password_removed) useToast().info(t('auth.password_removed'), { timeout: 15000 });

        const kept = query.invitation ? { invitation: query.invitation } : {};
        if (query.createRestaurant === '1') kept.createRestaurant = '1';
        if (query.restaurantInvitations === '1') kept.restaurantInvitations = '1';
        if (confirmEmail || query.verifyEmail === '1') {
            return router.push({ name: 'auth.workspaceEmailVerification', query: confirmEmail ? { ...kept, send: '1' } : kept });
        }

        // Only pages that ask to be reopened after sign-in are, so a link cannot send people elsewhere.
        const wanted = query.next ? router.resolve(String(query.next)) : null;
        return router.push(wanted?.meta.resume ? wanted.fullPath : { name: 'admin.dashboard', query: kept });
    },

    /** One message per field, plus `validation` for anything that is not about a field. */
    errors(error) {
        const { errors, message } = error.response?.data || {};
        if (!errors) return { validation: message || t('auth.try_again') };
        return Object.fromEntries(Object.entries(errors).map(([field, text]) => [field, [].concat(text)[0]]));
    },
};
