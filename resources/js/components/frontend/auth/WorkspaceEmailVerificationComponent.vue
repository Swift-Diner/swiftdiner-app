<template>
    <div class="verification-layout">
        <header class="verification-header">
            <router-link class="verification-brand" :to="{ name: 'admin.dashboard' }">SwiftDinner</router-link>
            <button v-if="signedIn" class="verification-link" type="button" :disabled="busy" @click="signOut">
                Sign out
            </button>
        </header>

        <main class="verification-main">
            <section class="verification-panel" aria-labelledby="verification-title">
                <span class="verification-icon" :class="{ 'verification-icon-complete': verified }" aria-hidden="true">
                    <i :class="verified ? 'fa-solid fa-check' : 'lab lab-mail'"></i>
                </span>
                <h1 id="verification-title" aria-live="polite">{{ heading }}</h1>

                <p v-if="!signedIn && !invalidLink">Use your SwiftDinner account to check your verification status.</p>
                <p v-else-if="pending === 'status' && !email" role="status">Checking your email verification…</p>
                <p v-else-if="verified">Your email address is confirmed. You can now create or join a restaurant.</p>
                <p v-else-if="sent">Open the verification link we sent to <strong>{{ email }}</strong> to continue.</p>
                <p v-else-if="email">Send a verification link to <strong>{{ email }}</strong> to continue.</p>

                <p v-if="invalidLink && !verified" class="verification-error" role="alert">
                    This verification link is invalid or expired. {{ signedIn ? 'Request a new email below.' : 'Sign in to request a new email.' }}
                </p>
                <p v-if="error" class="verification-error" role="alert">{{ error }}</p>
                <p v-if="notice" class="verification-note" role="status">{{ notice }}</p>

                <div class="verification-actions">
                    <router-link v-if="!signedIn" class="verification-primary" :to="signInRoute">Sign in</router-link>
                    <router-link v-else-if="verified" class="verification-primary" :to="continueRoute">{{ continueLabel }}</router-link>
                    <template v-else-if="sent">
                        <button class="verification-primary" type="button" :disabled="busy" @click="checkStatus(true)">
                            {{ pending === 'status' ? 'Checking…' : 'I’ve verified my email' }}
                        </button>
                        <button class="verification-link" type="button" :disabled="busy" @click="sendEmail">
                            {{ pending === 'send' ? 'Sending…' : 'Resend verification email' }}
                        </button>
                    </template>
                    <button v-else-if="email" class="verification-primary" type="button" :disabled="busy" @click="sendEmail">
                        {{ pending === 'send' ? 'Sending…' : invalidLink ? 'Send a new verification email' : 'Send verification email' }}
                    </button>
                    <button v-else-if="error" class="verification-primary" type="button" :disabled="busy" @click="checkStatus()">
                        Try again
                    </button>

                    <router-link v-if="signedIn && !verified && canReturnToDashboard" class="verification-link" :to="{ name: 'admin.dashboard' }">
                        Back to dashboard
                    </router-link>
                </div>
                <p v-if="sent && !verified" class="verification-hint">Check your spam folder if the email doesn’t arrive.</p>
            </section>
        </main>
    </div>
</template>

<script>
import axios from 'axios';

export default {
    data() {
        return {
            email: '',
            verified: false,
            sent: false,
            invalidLink: this.$route.query.link === 'invalid',
            pending: '',
            error: '',
            notice: '',
        };
    },
    computed: {
        signedIn() {
            return this.$store.getters.authStatus;
        },
        busy() {
            return Boolean(this.pending);
        },
        heading() {
            if (!this.signedIn) return 'Sign in to continue';
            if (this.verified) return 'Email verified';
            return this.sent ? 'Check your inbox' : 'Verify your email';
        },
        invitationQuery() {
            const invitation = this.$route.query.invitation;
            return typeof invitation === 'string' ? { invitation } : {};
        },
        workspaceQuery() {
            const query = { ...this.invitationQuery };
            if (this.$route.query.createRestaurant === '1') query.createRestaurant = '1';
            if (this.$route.query.restaurantInvitations === '1') query.restaurantInvitations = '1';
            return query;
        },
        signInRoute() {
            return { name: 'auth.login', query: { ...this.workspaceQuery, verifyEmail: '1' } };
        },
        continueRoute() {
            if (this.workspaceQuery.createRestaurant) return { name: 'restaurants.create', query: this.invitationQuery };
            if (this.workspaceQuery.restaurantInvitations || this.workspaceQuery.invitation) {
                return { name: 'restaurants.invitations', query: this.invitationQuery };
            }
            return { name: 'admin.dashboard' };
        },
        continueLabel() {
            if (this.continueRoute.name === 'restaurants.create') return 'Continue creating a restaurant';
            if (this.continueRoute.name === 'restaurants.invitations') return 'View invitations';
            return 'Continue to dashboard';
        },
        canReturnToDashboard() {
            return !this.$store.getters.authNeedsRestaurantVerification;
        },
        sentKey() {
            return `workspace-verification-${this.$store.getters.authInfo.id}`;
        },
    },
    async mounted() {
        const sendOnArrival = this.$route.query.send === '1';
        if (sendOnArrival) {
            await this.$router.replace({ name: 'auth.workspaceEmailVerification', query: this.workspaceQuery });
        }
        if (!this.signedIn) return;

        await this.checkStatus();
        if (sendOnArrival && this.email && !this.verified && !this.sent) {
            await this.sendEmail();
        }
    },
    methods: {
        async run(action, work) {
            if (this.busy) return;
            this.pending = action;
            this.error = '';
            this.notice = '';
            try {
                await work();
            } catch (error) {
                if (error.response?.status === 401) {
                    this.$store.commit('authLogout');
                    this.email = '';
                    this.sent = false;
                } else if (error.response?.status === 429) {
                    this.error = 'Please wait a minute before requesting another email.';
                } else {
                    this.error = error.response?.data?.message || 'Something went wrong. Please try again.';
                }
            } finally {
                this.pending = '';
            }
        },
        applyStatus(verified) {
            this.verified = verified;
            this.$store.commit('restaurantEmailVerified', verified);
            if (verified) {
                sessionStorage.removeItem(this.sentKey);
                this.invalidLink = false;
            }
        },
        async checkStatus(explicit = false) {
            await this.run('status', async () => {
                const { data } = await axios.get('auth/email/verification');
                this.email = data.email;
                this.applyStatus(data.verified);
                const sentAt = Number(sessionStorage.getItem(this.sentKey));
                this.sent = !this.verified && !this.invalidLink && (this.sent || Date.now() - sentAt < 60 * 60 * 1000);
                if (explicit && !this.verified) {
                    this.notice = 'Your email is still awaiting verification. Open the link in your inbox, then check again.';
                }
            });
        },
        async sendEmail() {
            await this.run('send', async () => {
                const { data } = await axios.post('auth/email/verification');
                this.applyStatus(data.verified);
                if (!this.verified) {
                    if (this.sent) this.notice = 'A new verification email was sent.';
                    this.sent = true;
                    this.invalidLink = false;
                    sessionStorage.setItem(this.sentKey, String(Date.now()));
                }
            });
        },
        async signOut() {
            await this.run('logout', async () => {
                sessionStorage.removeItem(this.sentKey);
                await this.$store.dispatch('logout');
                await this.$router.replace(this.signInRoute);
            });
        },
    },
};
</script>

<style scoped>
.verification-layout {
    --verification-ink: #1f1f39;
    --verification-muted: #535975;
    --verification-blue: #145ac5;
    --verification-border: #dfe6f2;
    display: grid;
    grid-template-rows: auto 1fr;
    min-height: 100vh;
    min-height: 100dvh;
    background: #f4f7fc;
    color: var(--verification-ink);
    font-family: 'Public Sans', sans-serif;
}

.verification-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    min-height: 4.25rem;
    padding: .5rem clamp(1rem, 5vw, 4rem);
    border-bottom: 1px solid var(--verification-border);
    background: #fff;
}

.verification-brand {
    font-size: 1.125rem;
    font-weight: 750;
    color: var(--verification-ink);
}

.verification-main {
    display: grid;
    place-items: start center;
    padding: clamp(2.25rem, 10vh, 6rem) 1rem 2.5rem;
}

.verification-panel {
    width: min(100%, 31rem);
    padding: clamp(1.4rem, 5vw, 2.25rem);
    border: 1px solid var(--verification-border);
    border-radius: 1rem;
    background: #fff;
}

.verification-icon {
    display: grid;
    place-items: center;
    width: 3rem;
    height: 3rem;
    margin-bottom: 1.25rem;
    border-radius: .8rem;
    background: #eaf2ff;
    color: var(--verification-blue);
    font-size: 1.5rem;
}

.verification-icon-complete { background: #e6f4ec; color: #176245; }

.verification-panel h1 {
    margin-bottom: .65rem;
    color: var(--verification-ink);
    font-size: 2rem;
    font-weight: 750;
    line-height: 1.15;
    letter-spacing: -.03em;
}

.verification-panel p { color: var(--verification-muted); overflow-wrap: anywhere; }
.verification-panel strong { color: var(--verification-ink); font-weight: 700; }
.verification-panel .verification-error { margin-top: 1rem; color: #9c2429; }
.verification-panel .verification-note { margin-top: 1rem; color: var(--verification-blue); }
.verification-panel .verification-hint { margin-top: 1.1rem; font-size: .875rem; }
.verification-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .45rem 1rem; margin-top: 1.25rem; }

.verification-primary, .verification-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 2.75rem;
    font-size: .9rem;
    font-weight: 700;
    line-height: 1.25;
}

.verification-primary {
    padding: .6rem 1rem;
    border-radius: .6rem;
    background: var(--verification-blue);
    color: #fff;
    text-align: center;
}

.verification-primary:hover { background: #104a9f; }
.verification-link { color: var(--verification-blue); text-decoration: underline; text-underline-offset: .18em; }
.verification-layout :focus-visible { outline: 2px solid var(--verification-blue); outline-offset: 3px; }
.verification-layout button:disabled { cursor: wait; opacity: .65; }

@media (max-width: 32rem) {
    .verification-panel h1 { font-size: 1.75rem; }
    .verification-actions > .verification-primary { width: 100%; }
}
</style>
