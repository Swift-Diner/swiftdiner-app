import axios from "axios";

export const theme = {
    namespaced: true,
    state: {
        lists: [],
    },

    getters: {
        lists: function (state) {
            return state.lists;
        },
    },

    actions: {
        lists: function (context, restaurant) {
            return new Promise((resolve, reject) => {
                axios
                    .get(restaurant ? "admin/setting/theme" : "platform/settings/theme")
                    .then((res) => {
                        context.commit("lists", res.data.data);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        save: function (context, payload) {
            return new Promise((resolve, reject) => {
                let method = axios.post;
                const url = payload.restaurant ? "admin/setting/theme" : "platform/settings/theme";
                method(url, payload.form)
                    .then((res) => {
                        context.commit("lists", res.data.data);
                        context.commit("frontendSetting/branding", {
                            data: res.data.data,
                            restaurantId: res.config.restaurantContext,
                        }, { root: true });
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
    },

    mutations: {
        lists: function (state, payload) {
            state.lists = payload;
        },
    },
};
