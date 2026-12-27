export const states = {
    unmanaged: 'Not set up', none: 'No plan', trialing: 'Free trial', active: 'Active', grace: 'Payment failed', expired: 'Ended',
};

export const sources = { paystack: 'Paid', trial: 'Free trial', platform: 'Assigned without payment' };

export const plans = [{ value: 'starter', label: 'Starter' }, { value: 'growth', label: 'Growth' }, { value: 'pro', label: 'Pro' }];

export const stateLabel = ({ state, suspended }) => (suspended ? `Suspended (${states[state].toLowerCase()})` : states[state]);

/** Turns a stored word such as `plan_change` into readable text. */
export const words = value => {
    const text = String(value ?? '').replace(/[._]/g, ' ');
    return text.charAt(0).toUpperCase() + text.slice(1);
};
