import axios from 'axios'

const selectionKey = userId => `restaurant-selection-${userId}`;
let restoring = Promise.resolve();

export const auth = {
    state: {
        authStatus: false,
        authToken: null,
        authBranchId: '',
        authInfo: {},
        authMenu: [],
        resetInfo: {
            email: null
        },
        authPermission: {},
        authDefaultPermission: {},
        authDefaultMenu: {},
        authRestaurants: [],
        authRestaurantId: null,
        authRestaurantBranch: null,
        authRestaurantOwner: false,
        authLegacyDashboard: false,
        authRestaurantVerified: false,
        authRestaurantBranches: 0,
        authPlatformStaff: false,
    },
    getters: {
        authStatus: function (state) {
            return state.authStatus;
        },
        authToken: function (state) {
            return state.authToken;
        },
        authBranchId: function (state) {
            return state.authBranchId;
        },
        authInfo: function (state) {
            return state.authInfo;
        },
        authMenu: function (state) {
            return state.authMenu;
        },
        authPermission: function (state) {
            return state.authPermission;
        },
        authDefaultPermission: function (state) {
            return state.authDefaultPermission;
        },
        authDefaultMenu: function (state) {
            return state.authDefaultMenu;
        },
        resetInfo: function (state) {
            return state.resetInfo;
        },
        authRestaurants: state => state.authRestaurants || [],
        authRestaurantId: state => state.authRestaurantId,
        authRestaurantBranch: state => state.authRestaurantBranch,
        authRestaurantOwner: state => state.authRestaurantOwner,
        authLegacyDashboard: state => state.authLegacyDashboard,
        authRestaurantBranches: state => state.authRestaurantBranches,
        authPlatformStaff: state => state.authPlatformStaff,
        /** Platform colleagues who do not run a restaurant have no use for the restaurant dashboard. */
        authPlatformOnly: state => Boolean(state.authPlatformStaff && !state.authRestaurants?.length && !state.authLegacyDashboard),
        authRestaurantVerified: state => state.authRestaurantVerified,
        authNeedsRestaurantVerification: state => Boolean(state.authInfo?.email) && !state.authRestaurantVerified
            && !state.authLegacyDashboard && !state.authRestaurants?.length,
    },
    actions: {
        login: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post('auth/login', payload).then((res) => {
                    context.commit('authLogin', res.data);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        /** Collects the session for a Google sign-in this browser just finished. */
        async loginWithGoogle({ commit }) {
            const res = await axios.post(`${window.location.origin}/auth/google/complete`);
            commit('authLogin', res.data);
            return res;
        },
        authcheck: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post('auth/authcheck', payload).then((res) => {
                    if (res.data.status === false){
                        context.commit('authLogout');
                    };
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        logout: function (context) {
            return new Promise((resolve, reject) => {
                axios.post('auth/logout').then((res) => {
                    context.commit('authLogout');
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        forgetPassword: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post('auth/forgot-password', payload).then((res) => {
                    context.commit('forgetPassword', payload);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        verifyCode: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post('auth/forgot-password/verify-code', payload).then((res) => {
                    context.commit('resetProof', res.data.reset_token);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        resetPassword: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post('auth/forgot-password/reset-password', { ...payload, reset_token: context.state.resetInfo.token }).then((res) => {
                    context.commit('resetPassword', res.data.token);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        updateAuthInfo: function (context, payload) {
            return new Promise((resolve, reject) => {
                if (context.state.authInfo.id === payload.id) {
                    context.commit('authInfo', payload);
                    resolve(payload);
                } else {
                    reject('user data not match');
                }
            });
        },
        GuestLoginVerify: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post('auth/guest-signup/verify', payload).then((res) => {
                    context.commit('authLogin', res.data);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        loginDataReset: function (context) {
            context.commit('authLogout');
        },
        restoreRestaurant({ dispatch }) {
            restoring = dispatch('loadSavedRestaurant');
            return restoring;
        },
        /** Resolves once the first restaurant selection of this visit has settled. */
        restaurantReady: () => restoring.catch(() => {}),
        async loadSavedRestaurant({ state, commit, dispatch }) {
            const { data } = await axios.get('restaurants');
            commit('restaurantOverview', data);
            const saved = sessionStorage.getItem(selectionKey(state.authInfo.id));
            const restaurant = data.restaurants.find(entry => String(entry.id) === saved)
                || data.restaurants.find(entry => entry.id === state.authRestaurantId)
                || (data.restaurants.length === 1 ? data.restaurants[0] : null);
            if (restaurant) {
                await dispatch('selectRestaurant', restaurant.id);
            } else {
                commit('clearRestaurant');
            }
        },
        async selectRestaurant({ state, commit }, id) {
            const { data } = await axios.post(`restaurants/${id}/context`);
            if (state.authRestaurantId && state.authRestaurantId !== data.restaurant_id) {
                commit('posCart/resetCart', null, { root: true });
            }
            commit('restaurantContext', data);
        }
    },
    mutations: {
        authLogin: function (state, payload) {
            state.authStatus = true;
            state.authToken = payload.token;
            state.authBranchId = payload.branch_id;
            state.authInfo = payload.user;
            state.authMenu = payload.menu || [];
            state.authPermission = payload.permission || [];
            state.authDefaultPermission = payload.defaultPermission || {};
            state.authDefaultMenu = payload.defaultMenu || {};
            state.authRestaurants = payload.restaurants || [];
            state.authRestaurantId = payload.restaurant_id || null;
            state.authLegacyDashboard = !!payload.legacy_dashboard;
            state.authPlatformStaff = !!payload.platform_staff;
            state.authRestaurantVerified = !!payload.restaurant_email_verified;
        },
        authLogout: function (state) {
            sessionStorage.removeItem(selectionKey(state.authInfo.id));
            state.authStatus = false;
            state.authToken = null;
            state.authBranchId = '';
            state.authInfo = {};
            state.authMenu = [];
            state.authPermission = {};
            state.authDefaultPermission = {};
            state.authDefaultMenu = {};
            state.authRestaurants = [];
            state.authRestaurantId = null;
            state.authRestaurantBranch = null;
            state.authRestaurantOwner = false;
            state.authLegacyDashboard = false;
            state.authRestaurantVerified = false;
            state.authRestaurantBranches = 0;
            state.authPlatformStaff = false;
        },
        forgetPassword: function (state, payload) {
            state.resetInfo = {
                email: payload.email
            }
        },
        resetPassword: function (state) {
            state.resetInfo = {
                email: null
            }
        },
        resetProof(state, token) {
            state.resetInfo = { ...state.resetInfo, token };
        },
        restaurantOverview(state, data) {
            state.authRestaurants = data.restaurants;
            state.authLegacyDashboard = data.legacy_dashboard;
            state.authPlatformStaff = !!data.platform_staff;
            state.authRestaurantVerified = data.restaurant_email_verified;
        },
        restaurantEmailVerified(state, verified) {
            state.authRestaurantVerified = verified;
        },
        clearRestaurant(state) {
            state.authRestaurantId = null;
            state.authRestaurantBranch = null;
            state.authRestaurantOwner = false;
            if (!state.authLegacyDashboard) {
                state.authMenu = [];
                state.authPermission = [];
            }
        },
        restaurantContext(state, data) {
            state.authRestaurantId = data.restaurant_id;
            state.authRestaurantBranch = data.branch_id;
            state.authRestaurantOwner = data.is_owner;
            state.authRestaurantBranches = data.branches.length;
            state.authRestaurants = data.restaurants;
            state.authBranchId = data.branches.length > 1 ? 0 : data.branch_id;
            state.authMenu = data.menu || [];
            state.authPermission = data.permission || [];
            state.authDefaultPermission = data.defaultPermission || {};
            state.authDefaultMenu = data.defaultMenu || {};
            sessionStorage.setItem(selectionKey(state.authInfo.id), String(data.restaurant_id));
        },
        authInfo: function (state, payload) {
            state.authInfo = payload;
        }
    },
}
