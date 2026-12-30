<template>
    <LoadingComponent :props="loading" />
    <div id="payment" class="db-tab-div active">
        <p class="mb-4 text-sm" v-if="restaurantId">
            These gateways use this restaurant’s credentials. Online diner payments still require plan access and approval.
        </p>
        <p v-if="error" role="alert" class="mb-4 text-sm text-red-700">{{ error }}</p>
        <p v-else-if="!loading.isActive && !paymentGateways.length" class="text-sm">No gateways are configured.</p>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3 mb-5">
            <button @click="selectActive(index)"
                class="db-tab-sub-btn w-full flex items-center gap-3 h-10 px-4 rounded-lg transition bg-white hover:text-primary hover:bg-primary/5"
                :data-tab="'#' + paymentGateway.slug" v-for="(paymentGateway, index) in paymentGateways.slice(0, 3)"
                :key="paymentGateway" :class="index === selectIndex ? 'active' : ''">
                <span class="capitalize whitespace-nowrap text-[15px]">
                    {{ paymentGateway.name }}
                </span>
            </button>

            <div v-if="paymentGateways.length > 3" class="dropdown-group w-full custom-dropdown">
                <button
                    class="dropdown-btn w-full flex items-center gap-3 h-10 px-4 rounded-lg transition bg-white hover:text-primary hover:bg-primary/5">
                    <i class="fa-solid fa-circle-chevron-down text-sm"></i>
                    <span class="capitalize whitespace-nowrap text-[15px]"> {{ $t('label.more_gateway') }}</span>
                </button>
                <div
                    class="w-full dropdown-list absolute top-[42px] right-0 z-30 p-2 rounded-md bg-white shadow-lg transition-all duration-300 scale-y-0 origin-top">
                    <button @click="selectActive(index + 3)"
                        class="db-tab-sub-btn w-full flex items-center whitespace-nowrap justify-start my-0.5 gap-2.5 pl-3 pr-6 py-1.5 text-sm rounded-md capitalize transition text-gray-500 hover:text-primary hover:bg-primary/5"
                        :data-tab="'#' + paymentGateway.slug"
                        v-for="(paymentGateway, index) in paymentGateways.slice(3, paymentGateways.length)"
                        :key="paymentGateway" :class="index + 3 === selectIndex ? 'active' : ''">
                        {{ paymentGateway.name }}
                    </button>
                </div>
            </div>
        </div>
        <div :id="paymentGateway.slug" class="db-card db-tab-sub-div" v-for="(paymentGateway, index) in paymentGateways"
            :key="paymentGateway" :class="index === selectIndex ? 'active' : ''">
            <div class="db-card-header">
                <h3 class="db-card-title">{{ paymentGateway.name }}</h3>
            </div>
            <div class="db-card-body">
                <form @submit.prevent="save(index)" :id="'formElem' + index">
                    <div class="form-row">
                        <input type="hidden" :value="paymentGateway.slug" name="payment_type">

                        <div class="form-col-12 sm:form-col-6" v-for="paymentGatewayOption in paymentGateway.options"
                            :key="paymentGatewayOption">
                            <label :for="paymentGatewayOption.option" class="db-field-title">
                                {{ $t("label." + paymentGatewayOption.option) }}
                            </label>
                            <input v-if="paymentGatewayOption.type === enums.inputTypeEnum.TEXT" type="text"
                                :value="paymentGatewayOption.value"
                                v-bind:class="errors[paymentGatewayOption.option] ? 'invalid' : ''"
                                :name="paymentGatewayOption.option" :id="paymentGatewayOption.option"
                                class="db-field-control" />

                            <select v-else class="db-field-control" :id="paymentGatewayOption.option"
                                :name="paymentGatewayOption.option"
                                v-bind:class="errors[paymentGatewayOption.option] ? 'invalid' : ''">
                                <option :value="index" :selected="index === paymentGatewayOption.value"
                                    v-for="(activity, index) in paymentGatewayOption.activities">
                                    {{ $t("label." + activity) }}
                                </option>
                            </select>

                            <small class="db-field-alert" v-if="errors[paymentGatewayOption.option]">{{
                                errors[paymentGatewayOption.option][0]
                                }}</small>
                        </div>
                        <div class="form-col-12">
                            <button type="submit" :id="'formButton' + index" class="db-btn text-white bg-primary">
                                <i class="lab lab-save"></i>
                                <span>{{ $t("button.save") }}</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>

<script>
import LoadingComponent from "../../components/LoadingComponent";
import axios from "axios";
import alertService from "../../../../services/alertService";
import inputTypeEnum from "../../../../enums/modules/inputTypeEnum";

export default {
    name: "PaymentGatewayComponent",
    components: { LoadingComponent },
    props: { restaurantId: Number },
    data() {
        return {
            loading: {
                isActive: false,
            },
            paymentGateways: [],
            error: "",
            selectIndex: 0,
            enums: {
                inputTypeEnum: inputTypeEnum
            },
            errors: {},

        };
    },
    computed: {
        path() {
            return this.restaurantId
                ? `platform/restaurants/${this.restaurantId}/settings/payment-gateway`
                : "platform/settings/payment-gateway";
        },
    },
    watch: {
        path() {
            this.paymentGateways = [];
            this.selectIndex = 0;
            this.load();
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        async load() {
            const path = this.path;
            this.loading.isActive = true;
            this.error = "";
            try {
                const { data } = await axios.get(path);
                if (path === this.path) this.paymentGateways = data.data;
            } catch (err) {
                if (path === this.path) this.error = err.response?.data?.message || "Gateways could not be loaded.";
            } finally {
                if (path === this.path) this.loading.isActive = false;
            }
        },
        async save(index) {
            const path = this.path;
            const form = document.getElementById("formElem" + index);
            this.loading.isActive = true;
            this.errors = {};
            this.error = "";
            try {
                const { data } = await axios.put(path, Object.fromEntries(new FormData(form)));
                if (path !== this.path) return;
                this.paymentGateways[index] = data.data;
                alertService.successFlip(1, this.$t("menu.payment_gateway"));
            } catch (err) {
                if (path !== this.path) return;
                this.errors = err.response?.data?.errors || {};
                this.error = err.response?.data?.message || "The gateway could not be saved.";
            } finally {
                if (path === this.path) this.loading.isActive = false;
            }
        },
        selectActive: function (index) {
            this.selectIndex = index;
        }
    }
};
</script>
