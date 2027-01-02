<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\GoogleSignInRefused;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GoogleAccountService;
use App\Services\SignInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as GoogleRedirect;
use Throwable;

/**
 * Google returns people to the callback, which has no way to hand the page a token without putting it in a link.
 * It notes who signed in on the server instead, and the page then collects its token from complete().
 */
class GoogleSignInController extends Controller
{
    private const RETURN_KEY = 'google_sign_in.return';
    private const ACCOUNT_KEY = 'google_sign_in.account';

    /** What the sign-in page was asked to do next. It checks these itself when they come back. */
    private const RETURN_FIELDS = ['invitation', 'createRestaurant', 'restaurantInvitations', 'verifyEmail', 'next', 'register'];

    public static function isAvailable(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function redirect(Request $request): GoogleRedirect
    {
        abort_unless(self::isAvailable(), 404);
        $return = array_filter($request->only(self::RETURN_FIELDS), fn ($value) => is_string($value) && strlen($value) <= 500);
        $request->session()->put(self::RETURN_KEY, $return);

        // Restaurants share devices, so always ask which Google account to use.
        return Socialite::driver('google')->with(['prompt' => 'select_account'])->redirect();
    }

    public function callback(Request $request, GoogleAccountService $accounts): RedirectResponse
    {
        abort_unless(self::isAvailable(), 404);
        $return = $request->session()->pull(self::RETURN_KEY, []);
        if ($request->filled('error')) {
            return $this->signInPage($return, ['googleError' => $request->input('error') === 'access_denied' ? 'cancelled' : 'failed']);
        }

        try {
            ['user' => $user, 'created' => $created, 'password_removed' => $passwordRemoved]
                = $accounts->resolve(Socialite::driver('google')->user());
        } catch (GoogleSignInRefused $refusal) {
            return $this->signInPage($return, ['googleError' => $refusal->reason]);
        } catch (InvalidStateException) {
            return $this->signInPage($return, ['googleError' => 'expired']);
        } catch (Throwable $exception) {
            report($exception);

            return $this->signInPage($return, ['googleError' => 'failed']);
        }

        $request->session()->regenerate();
        $request->session()->put(self::ACCOUNT_KEY, [
            'id' => $user->id, 'created' => $created, 'password_removed' => $passwordRemoved,
            'expires' => now()->addMinutes(5)->getTimestamp(),
        ]);

        return $this->signInPage($return, ['google' => 'done']);
    }

    public function complete(Request $request, SignInService $signIn): JsonResponse
    {
        $account = $request->session()->pull(self::ACCOUNT_KEY);
        $user = $account && $account['expires'] >= now()->getTimestamp() ? User::find($account['id']) : null;
        if (!$user || !SignInService::allows($user)) {
            return response()->json(['message' => 'This Google sign-in expired. Please try again.'], 410);
        }

        return response()->json($signIn->open($user) + [
            'account_created' => $account['created'],
            'password_removed' => $account['password_removed'],
        ], 201);
    }

    private function signInPage(array $return, array $outcome): RedirectResponse
    {
        return redirect('/login?'.http_build_query($return + $outcome));
    }
}
