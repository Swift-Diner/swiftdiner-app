import axios from 'axios';

/** The signed-in platform colleague. Kept apart from the selected restaurant and never saved. */
export const platform = {
    namespaced: true,
    state: {
        session: null,
    },
    getters: {
        session: state => state.session,
        can: state => permission => Boolean(state.session?.permissions.includes(permission)),
    },
    actions: {
        async load({ commit }) {
            const { data } = await axios.get('platform/session');
            commit('session', data);
        },
    },
    mutations: {
        session(state, data) {
            state.session = data;
        },
        /** The server asked for the authenticator check again, for example after a long day. */
        challenged(state, code) {
            if (!state.session || code !== 'mfa_required') return;
            state.session = { ...state.session, mfa: { ...state.session.mfa, verified: false, enrolled: true } };
        },
    },
};
