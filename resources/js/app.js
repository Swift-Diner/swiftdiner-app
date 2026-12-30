/**
 * First we will load all of this project's JavaScript dependencies which
 * includes Vue and other libraries. It is a great starting point when
 * building robust, powerful web applications using Vue and Laravel.
 */
import {createApp} from 'vue';
import DefaultComponent from "./components/DefaultComponent.vue";
import router from './router';
import store from './store';
import axios from 'axios';
import i18n from "./i18n";
import Toast from "vue-toastification";
import "vue-toastification/dist/index.css";
import VueSimpleAlert from "vue3-simple-alert";
import VueNextSelect from 'vue-next-select';
import 'vue-next-select/dist/index.css';
import ENV from './config/env';
import { settingsScope } from './config/settingsScope';
import 'sweetalert2/dist/sweetalert2.min.css';

/* Start tooltip alert code */
const options = {
    timeout: 2000,
    closeOnClick: true,
    pauseOnFocusLoss: true,
    pauseOnHover: true,
    draggable: true,
    draggablePercent: 0.6,
    showCloseButtonOnHover: false,
    hideProgressBar: false,
    closeButton: "button",
    icon: true,
    rtl: false
};
/* End tooltip alert code */


/* Start axios code*/
const API_URL = ENV.API_URL;
const API_KEY = ENV.API_KEY;

axios.defaults.baseURL = (API_URL || window.location.origin) + '/api';
axios.interceptors.request.use(
    config => {
        config.headers['x-api-key'] = API_KEY;
        config.headers['Accept'] = 'application/json';
        const token = store.getters.authToken;
        if (token) {
            config.headers['Authorization'] = `Bearer ${token}`;
        }
        config.headers['x-localization'] = store.getters['globalState/lists']?.language_code || 'en';
        const route = router.currentRoute.value;
        const url = config.url.replace(/^\//, '');
        const restaurant = store.getters.authRestaurantId;
        if (/^frontend\/setting(?:\?|$)/.test(url)) {
            config.settingsScope = settingsScope(route, restaurant);
        }
        const diningTable = route.meta.isTable ? route.params.slug : null;
        if (diningTable && /^(frontend|table)\//.test(url)) {
            config.headers['X-Dining-Table'] = diningTable;
        } else {
            const billing = /^restaurants\/(\d+)\/billing/.exec(url);
            if (billing) config.restaurantContext = Number(billing[1]);
            if (restaurant && config.settingsScope !== 'platform' && /^(admin|frontend)\//.test(url)) {
                config.headers['X-Restaurant-Id'] = restaurant;
                config.restaurantContext = restaurant;
            }
        }
        return config;
    },
    error => Promise.reject(error),
);
axios.interceptors.response.use(response => {
    if (response.config.restaurantContext && response.config.restaurantContext !== store.getters.authRestaurantId) {
        throw new axios.CanceledError('The selected restaurant changed.');
    }
    if (response.config.settingsScope && response.config.settingsScope !== settingsScope(router.currentRoute.value, store.getters.authRestaurantId)) {
        throw new axios.CanceledError('The settings context changed.');
    }
    return response;
}, async error => {
    const { response, config } = error;
    if (response?.data instanceof Blob && response.data.type.includes('json')) {
        // A refused download still arrives as a file.
        response.data = JSON.parse(await response.data.text());
    }
    if (response?.status === 403 && response.data?.code) {
        if (config.restaurantContext && config.restaurantContext === store.getters.authRestaurantId) {
            store.commit('billing/denied', response.data);
        } else if (/^\/?platform\//.test(config.url)) {
            store.commit('platform/challenged', response.data.code);
        }
    }
    throw error;
});
/* End axios code */

const app = createApp(DefaultComponent);
app.component('vue-select', VueNextSelect)
app.use(router)
app.use(store)
app.use(VueSimpleAlert)
app.use(Toast, options)
app.use(i18n)
app.mount('#app');
