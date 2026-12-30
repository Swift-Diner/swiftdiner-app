<template>
    <LoadingComponent :props="loading" />

    <div class="grid gap-5">
        <div id="company" class="db-card db-tab-div active">
            <div class="db-card-header">
                <h3 class="db-card-title">{{ $t("menu.theme") }}</h3>
            </div>
            <div class="db-card-body">
                <p v-if="error" class="mb-4 text-sm text-red-700" role="alert">{{ error }}</p>
                <button v-if="error && !ready" type="button" class="db-btn bg-primary text-white" @click="list">{{ $t("button.try_again", "Try again") }}</button>
                <form v-if="ready" @submit.prevent="save">
                    <div class="form-row">
                        <div class="form-col-12 sm:form-col-6">
                            <label for="theme_logo" class="db-field-title">
                                {{ $t(restaurant ? "label.public_logo" : "label.logo") }} (128px,43px)
                            </label>
                            <input @change="changeLogo" v-bind:class="errors.theme_logo ? 'invalid' : ''" id="theme_logo"
                                type="file" class="db-field-control" ref="themeLogoProperty"
                                accept="image/png, image/jpeg, image/jpg" />
                            <small class="db-field-alert" v-if="errors.theme_logo">{{
                                errors.theme_logo[0]
                            }}</small>
                            <img class="mt-2 h-auto w-32 max-w-full rounded-lg object-contain" alt="Logo preview" v-if="theme_logo_reader"
                                :src="theme_logo_reader" />
                        </div>

                        <div v-if="!restaurant" class="form-col-12 sm:form-col-6">
                            <label for="fav_icon" class="db-field-title">
                                {{ $t("label.fav_icon") }} (120px,120px)
                            </label>
                            <input @change="changeFavIcon" v-bind:class="errors.theme_favicon_logo ? 'invalid' : ''"
                                id="fav_icon" type="file" class="db-field-control" ref="themeFaviconLogoProperty"
                                accept="image/png, image/jpeg, image/jpg" />
                            <small class="db-field-alert" v-if="errors.theme_favicon_logo">{{
                                errors.theme_favicon_logo[0]
                            }}</small>

                            <img class="mt-2 h-[120px] w-[120px] rounded-lg object-contain" alt="Favicon preview"
                                v-if="theme_favicon_logo_reader" :src="theme_favicon_logo_reader" />
                        </div>
                        <div v-if="!restaurant" class="form-col-12 sm:form-col-6">
                            <label for="footer_logo" class="db-field-title">
                                {{ $t("label.footer_logo") }} (144px,48px)
                            </label>
                            <input @change="changeFooterLogo" v-bind:class="errors.theme_footer_logo ? 'invalid' : ''"
                                id="footer_logo" type="file" class="db-field-control" ref="themeFooterLogoProperty"
                                accept="image/png, image/jpeg, image/jpg" />
                            <small class="db-field-alert" v-if="errors.theme_footer_logo">{{
                                errors.theme_footer_logo[0]
                            }}</small>

                            <img class="mt-2 h-auto w-36 max-w-full rounded-lg object-contain" alt="Footer logo preview"
                                v-if="theme_footer_logo_reader" :src="theme_footer_logo_reader" />
                        </div>

                        <div class="form-col-12">
                            <button type="submit" :disabled="loading.isActive || savingColor" class="db-btn text-white bg-primary disabled:opacity-60">
                                <i class="lab lab-save" aria-hidden="true"></i>
                                <span>{{ $t("button.save") }}</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <section v-if="ready" class="db-card" aria-labelledby="primary-color-heading">
            <header class="db-card-header !items-start">
                <h3 id="primary-color-heading" class="db-card-title">{{ $t("label.primary_color") }}</h3>
            </header>
            <form class="db-card-body" :aria-busy="savingColor" @submit.prevent="saveColor">
                <div class="flex w-full max-w-[420px] items-center gap-3 rounded-lg border border-[#D9DBE9] p-2.5 focus-within:border-primary"
                    :class="{ invalid: colorError }">
                    <div class="relative h-11 w-11 shrink-0 rounded-lg shadow-sm focus-within:outline focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-heading"
                        :style="{ backgroundColor: pickerColor }">
                        <input type="color" class="absolute inset-0 h-full w-full cursor-pointer opacity-0"
                            :aria-label="$t('label.choose_primary_color')" :value="pickerColor"
                            @input="primaryColor = $event.target.value.toUpperCase()">
                    </div>
                    <input id="theme-primary-color" v-model.trim="primaryColor" required pattern="#[0-9a-fA-F]{6}" maxlength="7"
                        class="w-full min-w-0 bg-transparent text-sm font-medium uppercase tracking-wide text-heading caret-primary"
                        :aria-label="$t('label.primary_color')" autocapitalize="off" spellcheck="false"
                        :aria-invalid="Boolean(colorError)" :aria-describedby="colorError ? 'primary-color-error' : undefined">
                </div>
                <p v-if="colorError" id="primary-color-error" class="db-field-alert mt-2" role="alert">{{ colorError }}</p>
                <fieldset class="mt-4">
                    <legend class="db-field-title">{{ $t("label.color_presets") }}</legend>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="color in presets" :key="color" type="button"
                            class="color-preset h-7 w-7 shrink-0 rounded-full border border-black/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-heading"
                            :style="{ backgroundColor: color }" :aria-label="color" :aria-pressed="primaryColor.toUpperCase() === color"
                            @click="primaryColor = color">
                        </button>
                    </div>
                </fieldset>
                <button type="submit" :disabled="savingColor || loading.isActive" class="db-btn mt-4 bg-primary text-white disabled:opacity-60">
                    <i class="lab lab-save" aria-hidden="true"></i>
                    <span>{{ $t("button.save") }}</span>
                </button>
            </form>
        </section>
    </div>
</template>

<script>
import LoadingComponent from "../../components/LoadingComponent";
import alertService from "../../../../services/alertService";

const presets = ["#1772FF", "#FF006B", "#FF6B00", "#F6A609", "#16A34A", "#0D9488", "#7C3AED", "#1F1F39"];

export default {
    name: "ThemeComponent",
    components: { LoadingComponent },
    props: { restaurant: Boolean },
    data() {
        return {
            loading: {
                isActive: false,
            },
            theme_logo: "",
            theme_logo_reader: "",
            theme_favicon_logo: "",
            theme_favicon_logo_reader: "",
            theme_footer_logo: "",
            theme_footer_logo_reader: "",
            primaryColor: "",
            savedColor: "",
            presets,
            savingColor: false,
            colorError: "",
            ready: false,
            error: "",
            errors: {},
        };
    },
    computed: {
        pickerColor() {
            return /^#[0-9a-f]{6}$/i.test(this.primaryColor) ? this.primaryColor : this.savedColor;
        },
    },
    mounted() {
        this.list();
    },
    methods: {
        changeLogo: function (e) {
            this.theme_logo = e.target.files[0];
        },
        changeFavIcon: function (e) {
            this.theme_favicon_logo = e.target.files[0];
        },
        changeFooterLogo: function (e) {
            this.theme_footer_logo = e.target.files[0];
        },
        applyTheme(theme) {
            this.theme_logo_reader = theme.theme_logo;
            this.theme_favicon_logo_reader = theme.theme_favicon_logo;
            this.theme_footer_logo_reader = theme.theme_footer_logo;
        },
        async list() {
            this.loading.isActive = true;
            this.error = "";
            try {
                const { data } = await this.$store.dispatch("theme/lists", this.restaurant);
                this.applyTheme(data.data);
                this.primaryColor = this.savedColor = data.data.theme_primary_color;
                this.ready = true;
            } catch (error) {
                this.error = error.response?.data?.message || "Theme settings could not be loaded.";
            } finally {
                this.loading.isActive = false;
            }
        },
        async save() {
            if (this.loading.isActive || this.savingColor) return;
            const form = new FormData();
            for (const field of ["theme_logo", "theme_favicon_logo", "theme_footer_logo"]) {
                if (this[field]) form.append(field, this[field]);
            }

            this.loading.isActive = true;
            this.error = "";
            this.errors = {};
            try {
                const { data } = await this.$store.dispatch("theme/save", { form, restaurant: this.restaurant });
                this.applyTheme(data.data);
                this.theme_logo = this.theme_favicon_logo = this.theme_footer_logo = "";
                this.$refs.themeLogoProperty.value = "";
                if (!this.restaurant) {
                    this.$refs.themeFaviconLogoProperty.value = "";
                    this.$refs.themeFooterLogoProperty.value = "";
                }
                alertService.successFlip(1, this.$t("menu.theme"));
            } catch (error) {
                this.errors = error.response?.data?.errors || {};
                this.error = error.response?.data?.message || "Theme settings could not be saved.";
            } finally {
                this.loading.isActive = false;
            }
        },
        async saveColor() {
            if (this.savingColor || this.loading.isActive) return;
            this.savingColor = true;
            this.colorError = "";
            const form = new FormData();
            form.append("theme_primary_color", this.primaryColor);
            try {
                const { data } = await this.$store.dispatch("theme/save", { form, restaurant: this.restaurant });
                this.primaryColor = this.savedColor = data.data.theme_primary_color;
                alertService.successFlip(1, this.$t("label.primary_color"));
            } catch (error) {
                this.colorError = error.response?.data?.errors?.theme_primary_color?.[0]
                    || error.response?.data?.message || "Primary color could not be saved.";
            } finally {
                this.savingColor = false;
            }
        },
    },
};
</script>

<style scoped>
.color-preset[aria-pressed="true"] {
    box-shadow: inset 0 0 0 2px white, inset 0 0 0 4px #1f1f39;
}
</style>
