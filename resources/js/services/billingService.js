const DATE = { dateStyle: 'medium' };

export default {
    /** Amounts arrive in hundredths of the currency, which is how Paystack counts every currency. */
    money(amount, currency) {
        return new Intl.NumberFormat(undefined, { style: 'currency', currency, currencyDisplay: 'narrowSymbol' }).format(amount / 100);
    },
    price(price) {
        return `${this.money(price.amount, price.currency)} per ${price.interval === 'annually' ? 'year' : 'month'}`;
    },
    number(value) {
        return new Intl.NumberFormat().format(value);
    },
    date(value) {
        return value ? new Date(value).toLocaleDateString(undefined, DATE) : '';
    },
    dateTime(value) {
        return value ? new Date(value).toLocaleString(undefined, { ...DATE, timeStyle: 'short' }) : '';
    },
    /** Order limits reset by UTC month, so the date must not shift with the reader's timezone. */
    utcDate(value) {
        return value ? `${new Date(value).toLocaleDateString(undefined, { ...DATE, timeZone: 'UTC' })} UTC` : '';
    },
    errors(error, fallback = 'Something went wrong. Please try again.') {
        const data = error.response?.data;
        return data?.errors ? Object.values(data.errors).flat() : [data?.message || fallback];
    },
};
