import axios from "axios";
import appService from "../../../services/appService";

const theme = document.documentElement.dataset;
const initialBranding = {
    theme_logo: theme.themeLogo,
    theme_logo_uploaded: theme.themeLogoUploaded === "1",
    theme_favicon_logo: theme.themeFaviconLogo,
    theme_footer_logo: theme.themeFooterLogo,
    theme_primary_color: theme.themePrimaryColor,
};
const publicBranding = theme.publicBranding ? JSON.parse(theme.publicBranding) : null;

export const frontendSetting = {
    namespaced: true,
    state: {
        lists: { ...(publicBranding || initialBranding) },
        platformBranding: initialBranding,
        scopedBranding: publicBranding && { scope: `table:${theme.diningTableSlug}`, data: publicBranding },
    },
    getters: {
        lists: function (state) {
            return state.lists;
        },
        platformBranding: state => state.platformBranding,
        branding: state => scope => state.scopedBranding?.scope === scope ? state.scopedBranding.data : state.platformBranding,
    },
    actions: {
        lists: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "frontend/setting";
                if (payload) {
                    url = url + appService.requestHandler(payload);
                }
                axios.get(url).then((res) => {
                    context.commit("lists", { data: res.data.data, scope: res.config.settingsScope });
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        }
    },
    mutations: {
        lists: function (state, { data, scope }) {
            if (data.platform_branding) state.platformBranding = data.platform_branding;
            state.lists = { ...state.platformBranding, ...data };
            if (scope && scope !== "platform") {
                state.scopedBranding = data.restaurant_id ? { scope, data: state.lists } : null;
            }
        },
        branding: function (state, { data, restaurantId }) {
            if (restaurantId) {
                state.scopedBranding = { scope: `restaurant:${restaurantId}`, data };
                if (state.lists.restaurant_id === restaurantId) {
                    state.lists = { ...state.lists, ...data };
                }
            } else {
                state.platformBranding = data;
                if (!state.lists.restaurant_id) {
                    state.lists = { ...state.lists, ...data };
                }
            }
        }
    },
};
