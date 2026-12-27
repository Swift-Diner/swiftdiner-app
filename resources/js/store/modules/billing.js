import axios from 'axios';

const DENIALS = ['feature_unavailable', 'limit_reached', 'subscription_required', 'restaurant_suspended'];

/** Plan access and usage of the selected restaurant. Never saved between visits. */
export const billing = {
    namespaced: true,
    state: {
        summary: null,
        denial: null,
    },
    getters: {
        /** Null while another restaurant's data is still the last one loaded. */
        summary: (state, getters, rootState, rootGetters) =>
            state.summary?.restaurant_id === rootGetters.authRestaurantId ? state.summary : null,
        denial: state => state.denial,
        allows: (state, getters) => feature => Boolean(getters.summary?.features.find(entry => entry.key === feature)?.enabled),
        usage: (state, getters) => limit => getters.summary?.usage.find(entry => entry.key === limit),
    },
    actions: {
        async refresh({ commit, rootGetters }) {
            const id = rootGetters.authRestaurantId;
            if (!id) return;
            const { data } = await axios.get(`restaurants/${id}/billing`);
            commit('summary', data);
        },
    },
    mutations: {
        summary(state, data) {
            state.summary = data;
        },
        denied(state, data) {
            if (DENIALS.includes(data.code)) state.denial = data;
        },
        clearDenial(state) {
            state.denial = null;
        },
        clear(state) {
            state.summary = state.denial = null;
        },
    },
};
