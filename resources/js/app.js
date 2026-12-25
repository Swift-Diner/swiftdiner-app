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
        const diningTable = router.currentRoute.value.meta.isTable
            ? router.currentRoute.value.params.slug : null;
        if (diningTable && /^(frontend|table)\//.test(config.url.replace(/^\//, ''))) {
            config.headers['X-Dining-Table'] = diningTable;
        } else {
            const restaurant = store.getters.authRestaurantId;
            if (restaurant && /^(admin|frontend)\//.test(config.url.replace(/^\//, ''))) {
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
    return response;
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
