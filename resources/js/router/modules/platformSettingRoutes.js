import SiteComponent from "../../components/admin/settings/Site/SiteComponent";
import CurrencyComponent from "../../components/admin/settings/Currency/CurrencyComponent";
import CurrencyListComponent from "../../components/admin/settings/Currency/CurrencyListComponent";
import OtpComponent from "../../components/admin/settings/Otp/OtpComponent";
import LicenseComponent from "../../components/admin/settings/License/LicenseComponent";
import ThemeComponent from "../../components/admin/settings/Theme/ThemeComponent";
import LanguageComponent from "../../components/admin/settings/Language/LanguageComponent";
import LanguageListComponent from "../../components/admin/settings/Language/LanguageListComponent";
import LanguageShowComponent from "../../components/admin/settings/Language/LanguageShowComponent";
import PaymentGatewayComponent from "../../components/admin/settings/PaymentGateway/PaymentGatewayComponent";
import SmsGatewayComponent from "../../components/admin/settings/SmsGateway/SmsGatewayComponent";
import NotificationComponent from "../../components/admin/settings/Notification/NotificationComponent";

const settingsMeta = { title: 'Platform settings', permission: 'platform.settings.manage' };

export const platformSettingSections = [
    { path: 'site', label: 'Site', name: 'platform.settings.site', component: SiteComponent, meta: settingsMeta },
    { path: 'otp', label: 'OTP', name: 'platform.settings.otp', component: OtpComponent, meta: settingsMeta },
    { path: 'theme', label: 'Theme', name: 'platform.settings.theme', component: ThemeComponent, meta: settingsMeta },
    { path: 'currencies', label: 'Currencies', name: 'platform.settings.currency', component: CurrencyComponent,
        redirect: { name: 'platform.settings.currency.list' }, children: [
            { path: 'list', name: 'platform.settings.currency.list', component: CurrencyListComponent, meta: settingsMeta },
        ], meta: settingsMeta },
    { path: 'languages', label: 'Languages', name: 'platform.settings.language', component: LanguageComponent,
        redirect: { name: 'platform.settings.language.list' }, children: [
            { path: 'list', name: 'platform.settings.language.list', component: LanguageListComponent, meta: settingsMeta },
            { path: 'show/:id', name: 'platform.settings.language.show', component: LanguageShowComponent, meta: settingsMeta },
        ], meta: settingsMeta },
    { path: 'sms-gateway', label: 'SMS gateways', name: 'platform.settings.smsGateway', component: SmsGatewayComponent, meta: settingsMeta },
    { path: 'payment-gateway', label: 'Payment gateways', name: 'platform.settings.paymentGateway', component: PaymentGatewayComponent, meta: settingsMeta },
    { path: 'license', label: 'License', name: 'platform.settings.license', component: LicenseComponent, meta: settingsMeta },
    { path: 'notification', label: 'Notifications', name: 'platform.settings.notification', component: NotificationComponent, meta: settingsMeta },
];

export default {
    path: 'settings',
    name: 'platform.settings',
    component: () => import('../../components/platform/PlatformSettingsComponent.vue'),
    redirect: { name: 'platform.settings.theme' },
    meta: settingsMeta,
    children: platformSettingSections,
};
