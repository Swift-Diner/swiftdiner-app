<template>
    <main class="auth-page">
        <section class="auth-card text-center text-sm" aria-labelledby="verification-title">
            <span class="mx-auto mb-3 grid h-11 w-11 place-items-center rounded-xl text-xl"
                :class="verified ? 'bg-green-50 text-green-700' : 'bg-primary/5 text-primary'" aria-hidden="true">
                <i :class="verified ? 'fa-solid fa-check' : 'lab lab-mail'"></i>
            </span>
            <h1 id="verification-title" class="auth-title !mb-3" aria-live="polite">{{ heading }}</h1>

            <p v-if="!signedIn && !invalidLink">Use your SwiftDinner account to check your verification status.</p>
            <p v-else-if="pending === 'status' && !email" role="status">Checking your email verification…</p>
            <p v-else-if="verified">Your email address is confirmed. You can now create or join a restaurant.</p>
            <p v-else-if="sent">Open the verification link we sent to <strong class="break-all text-heading">{{ email }}</strong> to continue.</p>
            <p v-else-if="email">Send a verification link to <strong class="break-all text-heading">{{ email }}</strong> to continue.</p>

            <p v-if="invalidLink && !verified" class="mt-3 text-red-700" role="alert">
                This verification link is invalid or expired. {{ signedIn ? 'Request a new email below.' : 'Sign in to request a new email.' }}
            </p>
            <p v-if="error" class="mt-3 text-red-700" role="alert">{{ error }}</p>
            <p v-if="notice" class="mt-3 text-heading" role="status">{{ notice }}</p>

            <div class="mt-5 grid justify-items-center gap-3">
                <router-link v-if="!signedIn" class="auth-primary" :to="signInRoute">Sign in</router-link>
                <router-link v-else-if="verified" class="auth-primary" :to="continueRoute">{{ continueLabel }}</router-link>
                <template v-else-if="sent">
                    <button class="auth-primary" type="button" :disabled="busy" @click="checkStatus(true)">
                        {{ pending === 'status' ? 'Checking…' : 'I’ve verified my email' }}
                    </button>
                    <button class="auth-link disabled:opacity-60" type="button" :disabled="busy" @click="sendEmail">
                        {{ pending === 'send' ? 'Sending…' : 'Resend verification email' }}
                    </button>
                </template>
                <button v-else-if="email" class="auth-primary" type="button" :disabled="busy" @click="sendEmail">
                    {{ pending === 'send' ? 'Sending…' : invalidLink ? 'Send a new verification email' : 'Send verification email' }}
                </button>
                <button v-else-if="error" class="auth-primary" type="button" :disabled="busy" @click="checkStatus()">
                    Try again
                </button>

                <router-link v-if="signedIn && !verified && canReturnToDashboard" class="auth-link disabled:opacity-60" :to="{ name: 'admin.dashboard' }">
                    Back to dashboard
                </router-link>
            </div>
            <p v-if="sent && !verified" class="mt-4 text-xs">Check your spam folder if the email doesn’t arrive.</p>
            <button v-if="signedIn" type="button" class="auth-link mt-4 disabled:opacity-60" :disabled="busy" @click="signOut">
                Sign out
            </button>
        </section>
    </main>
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
