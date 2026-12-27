import axios from 'axios';

const LIFETIME = 60 * 60 * 1000;
const storageKey = scope => `order-submission-${scope}`;

function newKey() {
    // Unlike randomUUID, getRandomValues also works on pages served without HTTPS.
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
}

function keyFor(scope, body) {
    try {
        const saved = JSON.parse(sessionStorage.getItem(storageKey(scope)));
        if (saved?.body === body && Date.now() - saved.createdAt < LIFETIME) return saved.key;
    } catch {
        // An unreadable entry is replaced below.
    }
    const key = newKey();
    sessionStorage.setItem(storageKey(scope), JSON.stringify({ key, body, createdAt: Date.now() }));
    return key;
}

export default {
    /**
     * Sends an order with a key that stays the same until the order is saved. If the connection drops
     * and the order is sent again, the server returns the first order instead of creating another.
     */
    async submit(scope, url, payload) {
        const key = keyFor(scope, JSON.stringify(payload));
        try {
            const response = await axios.post(url, payload, { headers: { 'Idempotency-Key': key } });
            sessionStorage.removeItem(storageKey(scope));
            return response;
        } catch (error) {
            if (error.response?.status === 409) sessionStorage.removeItem(storageKey(scope));
            throw error;
        }
    },
};
