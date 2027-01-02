<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\User;
use App\Services\WorkspaceAccountService;
use Database\Seeders\CurrencyTableSeeder;
use Database\Seeders\MenuTableSeeder;
use Database\Seeders\PermissionTableSeeder;
use Database\Seeders\RolePermissionTableSeeder;
use Database\Seeders\RoleTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'example-password';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.client_api_key' => 'test-client', 'services.google.client_id' => 'client', 'services.google.client_secret' => 'secret']);
        $this->withHeader('x-api-key', 'test-client');
        $this->seed([CurrencyTableSeeder::class, MenuTableSeeder::class, PermissionTableSeeder::class, RoleTableSeeder::class, RolePermissionTableSeeder::class]);
    }

    public function test_a_new_person_gets_a_confirmed_account_and_one_token(): void
    {
        $this->google('new.owner@gmail.com')->assertRedirect('/login?google=done');

        $session = $this->postJson('/auth/google/complete')->assertCreated()->assertJsonPath('account_created', true)
            ->assertJsonPath('password_removed', false)->assertJsonPath('restaurant_email_verified', true)
            ->assertJsonPath('user.email', 'new.owner@gmail.com')->assertJsonMissing(['google_id' => 'google-1']);
        $this->withToken($session->json('token'))->getJson('/api/restaurants')->assertOk();

        // What the server noted is spent once it has been collected.
        $this->postJson('/auth/google/complete')->assertStatus(410);
        $this->assertSame(1, User::count());
        $this->assertSame('google-1', User::sole()->google_id);
    }

    public function test_an_address_google_does_not_run_still_has_to_be_confirmed(): void
    {
        $this->google('owner@example.test')->assertRedirect('/login?google=done');

        $this->postJson('/auth/google/complete')->assertCreated()->assertJsonPath('restaurant_email_verified', false);
    }

    public function test_a_confirmed_account_is_connected_and_keeps_its_password(): void
    {
        $user = $this->account('Owner@gmail.com', verified: true);

        $this->google('owner@GMAIL.com')->assertRedirect('/login?google=done');
        $this->postJson('/auth/google/complete')->assertCreated()->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('account_created', false)->assertJsonPath('password_removed', false);
        $this->passwordSignIn('owner@gmail.com')->assertCreated();

        // From now on the Google account is recognised by its ID, whatever address it reports.
        $this->google('renamed@gmail.com')->assertRedirect('/login?google=done');
        $this->postJson('/auth/google/complete')->assertJsonPath('user.id', $user->id);
        $this->assertSame(1, User::count());
    }

    public function test_connecting_an_unconfirmed_account_removes_whatever_password_was_set_on_it(): void
    {
        $user = $this->account('victim@gmail.com', verified: false);
        $user->createToken('squatter');

        $this->google('victim@gmail.com')->assertRedirect('/login?google=done');
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/auth/google/complete')->assertCreated()->assertJsonPath('password_removed', true)
            ->assertJsonPath('restaurant_email_verified', true);
        $this->passwordSignIn('victim@gmail.com')->assertStatus(400);
    }

    public function test_an_existing_account_is_not_opened_on_an_address_google_does_not_run(): void
    {
        $user = $this->account('owner@example.test', verified: true);

        $this->google('owner@example.test')->assertRedirect('/login?googleError=password');
        $this->assertNull($user->fresh()->google_id);
        $this->postJson('/auth/google/complete')->assertStatus(410);

        // A Workspace address is run by Google, so the same account opens.
        $this->google('owner@example.test', hd: 'example.test')->assertRedirect('/login?google=done');
        $this->assertSame('google-1', $user->fresh()->google_id);
    }

    public function test_a_second_google_account_cannot_take_over_a_connected_one(): void
    {
        $user = $this->account('owner@gmail.com', verified: true, googleId: 'google-original');

        $this->google('owner@gmail.com')->assertRedirect('/login?googleError=password');
        $this->assertSame('google-original', $user->fresh()->google_id);
    }

    #[DataProvider('unusable')]
    public function test_accounts_that_cannot_sign_in_are_refused(array $changes, ?string $googleId): void
    {
        $user = $this->account('closed@gmail.com', verified: true, googleId: $googleId);
        DB::table('users')->where('id', $user->id)->update($changes);

        $this->google('closed@gmail.com')->assertRedirect('/login?googleError=unavailable');
        $this->assertSame(1, User::withTrashed()->count());
    }

    public static function unusable(): array
    {
        $states = [
            'deleted' => ['deleted_at' => '2026-01-01 00:00:00'],
            'inactive' => ['status' => Status::INACTIVE],
            'guest' => ['is_guest' => Ask::YES],
        ];
        $cases = [];
        foreach ($states as $name => $changes) {
            $cases["{$name}, found by email"] = [$changes, null];
            $cases["{$name}, already connected"] = [$changes, 'google-1'];
        }

        return $cases;
    }

    public function test_an_account_closed_before_the_page_collects_its_token_stays_closed(): void
    {
        $user = $this->account('owner@gmail.com', verified: true);
        $this->google('owner@gmail.com');
        DB::table('users')->where('id', $user->id)->update(['status' => Status::INACTIVE]);

        $this->postJson('/auth/google/complete')->assertStatus(410);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_the_token_has_to_be_collected_within_five_minutes(): void
    {
        $this->google('owner@gmail.com');
        $this->travel(6)->minutes();

        $this->postJson('/auth/google/complete')->assertStatus(410);
    }

    public function test_an_unconfirmed_google_address_is_refused(): void
    {
        $this->google('owner@gmail.com', confirmed: false)->assertRedirect('/login?googleError=unconfirmed');
        $this->assertSame(0, User::count());
    }

    public function test_cancelling_and_forged_returns_open_nothing(): void
    {
        $this->get('/auth/google/callback?error=access_denied')->assertRedirect('/login?googleError=cancelled');
        // The real provider, with no sign-in started from this browser.
        $this->get('/auth/google/callback?code=stolen&state=forged')->assertRedirect('/login?googleError=expired');
        $this->postJson('/auth/google/complete')->assertStatus(410);
        $this->assertSame(0, User::count());
    }

    public function test_the_way_back_keeps_only_known_fields(): void
    {
        $start = $this->get('/auth/google/redirect?invitation=abc&next=/billing&evil=1&createRestaurant[]=1');
        $target = $start->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $target);
        parse_str(parse_url($target, PHP_URL_QUERY), $query);
        $this->assertSame('select_account', $query['prompt']);
        $this->assertSame(url('/auth/google/callback'), $query['redirect_uri']);

        $this->google('owner@gmail.com')->assertRedirect('/login?invitation=abc&next=%2Fbilling&google=done');
    }

    public function test_resetting_the_password_or_changing_the_address_disconnects_google(): void
    {
        $user = $this->account('owner@gmail.com', verified: true, googleId: 'google-1');
        DB::table('password_resets')->insert(['email' => 'owner@gmail.com', 'token' => Hash::make($proof = str_repeat('a', 64)), 'created_at' => now(), 'verified_at' => now()]);
        $this->postJson('/api/auth/forgot-password/reset-password', [
            'email' => 'owner@gmail.com', 'reset_token' => $proof, 'password' => 'another-password', 'password_confirmation' => 'another-password',
        ])->assertOk();
        $this->assertNull($user->fresh()->google_id);

        $user = $user->fresh();
        $user->forceFill(['google_id' => 'google-1'])->save();
        $user->update(['email' => 'someone.else@gmail.com']);
        $this->assertNull($user->fresh()->google_id);
    }

    public function test_it_is_off_until_google_is_set_up(): void
    {
        $this->get('/login')->assertOk()->assertSee('data-google-sign-in="1"', false);

        config(['services.google.client_secret' => '']);
        $this->get('/login')->assertOk()->assertSee('data-google-sign-in="0"', false);
        $this->get('/auth/google/redirect')->assertNotFound();
        $this->get('/auth/google/callback?code=x')->assertNotFound();
    }

    private function google(string $email, bool $confirmed = true, ?string $hd = null, string $id = 'google-1'): TestResponse
    {
        $profile = array_filter(['sub' => $id, 'email' => $email, 'name' => 'Ada Owner', 'email_verified' => $confirmed, 'hd' => $hd], fn ($value) => $value !== null);
        Socialite::fake('google', (new GoogleUser)->setRaw($profile)->map(['id' => $id, 'name' => 'Ada Owner', 'email' => $email]));

        return $this->get('/auth/google/callback?code=code&state=state');
    }

    private function account(string $email, bool $verified, ?string $googleId = null): User
    {
        $user = app(WorkspaceAccountService::class)->create('Existing Owner', $email, self::PASSWORD, $verified);
        $user->forceFill(['google_id' => $googleId])->save();

        return $user;
    }

    private function passwordSignIn(string $email): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD]);
    }
}
