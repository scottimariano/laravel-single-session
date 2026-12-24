<?php

namespace ScottiMariano\SingleSession\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Auth\Events\Login;
use Orchestra\Testbench\TestCase;
use ScottiMariano\SingleSession\SingleSessionServiceProvider;

use function Orchestra\Testbench\default_migration_path;

class EnforceSingleSessionTest extends TestCase
{
    use RefreshDatabase;

    private const DISPLACED_FOR_PLUS_ONE = \ScottiMariano\SingleSession\EnforceSingleSession::DISPLACED_FOR + 1;

    protected User $user;

    protected function getPackageProviders($app): array
    {
        return [\Laravel\Sanctum\SanctumServiceProvider::class, SingleSessionServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('session.driver', 'file');
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom([default_migration_path(), __DIR__.'/../database/migrations']);
    }

    protected function defineRoutes($router): void
    {
        // Like Fortify and Breeze: the session id is regenerated after the Login event.
        Route::middleware('web')->post('/login', function (Request $request) {
            Auth::login(User::first(), $request->boolean('remember'));
            $request->session()->regenerate();

            return 'ok';
        });

        Route::middleware('web')->post('/logout', function (Request $request) {
            Auth::logout();

            return 'ok';
        });

        Route::middleware(['web', 'auth', 'single-session'])->get('/protected', fn () => 'ok');
        Route::middleware(['web', 'auth:sanctum', 'single-session'])->get('/spa', fn () => 'ok');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'secret']);
    }

    /**
     * Logs in as a fresh device.
     *
     * @return array<string, string> the cookies the device keeps
     */
    private function loginDevice(bool $remember = false): array
    {
        return $this->keepCookies([], $this->fromDevice([])->post('/login', ['remember' => $remember]));
    }

    /**
     * The device's cookies after a response, like a browser keeps them.
     *
     * @param  array<string, string>  $cookies
     * @return array<string, string>
     */
    private function keepCookies(array $cookies, $response): array
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $response->getCookie($cookie->getName())->getValue();
        }

        return $cookies;
    }

    /** @param  array<string, string>  $cookies */
    private function fromDevice(array $cookies): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->defaultCookies = $cookies;

        return $this->withCredentials();
    }

    public function test_the_last_login_wins_and_the_displaced_device_is_told_why(): void
    {
        $deviceA = $this->loginDevice(remember: true);
        $this->fromDevice($deviceA)->getJson('/protected')->assertOk();

        $deviceB = $this->loginDevice();

        $this->fromDevice($deviceA)->getJson('/protected')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Your session was ended because your account was signed in on another device.'])
            ->assertCookieExpired(Auth::guard()->getRecallerName());

        $this->fromDevice($deviceB)->getJson('/protected')->assertOk();
    }

    public function test_sanctum_spa_a_displaced_device_cannot_take_over_with_its_remember_cookie(): void
    {
        $deviceA = $this->loginDevice(remember: true);
        $deviceB = $this->loginDevice();

        // Its session expired, or it was sent a forget for its cookies and kept them anyway.
        $this->fromDevice($this->withoutSession($deviceA))->getJson('/spa')
            ->assertUnauthorized()
            ->assertCookieExpired(Auth::guard('web')->getRecallerName());

        $this->fromDevice($deviceB)->getJson('/spa')->assertOk();
    }

    public function test_sanctum_spa_the_active_device_comes_back_with_its_remember_cookie(): void
    {
        $deviceA = $this->loginDevice(remember: true);

        $this->fromDevice($this->withoutSession($deviceA))->getJson('/spa')->assertOk();
        $this->assertSame($deviceA['single_session_token'], $this->user->fresh()->single_session_token);
    }

    /**
     * @param  array<string, string>  $cookies
     * @return array<string, string>
     */
    private function withoutSession(array $cookies): array
    {
        unset($cookies[config('session.cookie')]);

        return $cookies;
    }

    public function test_requests_already_on_their_way_also_get_the_reason_for_a_minute(): void
    {
        $deviceA = $this->loginDevice();
        $this->loginDevice();
        $this->fromDevice($deviceA)->getJson('/protected')->assertUnauthorized();

        // Sent alongside the first one: same cookies, the session already emptied.
        $this->fromDevice($deviceA)->getJson('/spa')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Your session was ended because your account was signed in on another device.']);

        $this->travel(self::DISPLACED_FOR_PLUS_ONE)->seconds();
        $this->fromDevice($deviceA)->getJson('/spa')->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_logging_in_again_clears_the_displaced_mark(): void
    {
        $deviceA = $this->loginDevice();
        $this->loginDevice();
        $this->fromDevice($deviceA)->getJson('/protected')->assertUnauthorized();

        $deviceA = $this->keepCookies($deviceA, $this->fromDevice($deviceA)->post('/login'));
        $deviceA = $this->keepCookies($deviceA, $this->fromDevice($deviceA)->post('/logout'));

        $this->fromDevice($deviceA)->getJson('/spa')->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_the_message_follows_the_app_locale(): void
    {
        $this->app->setLocale('es');
        $deviceA = $this->loginDevice();
        $this->loginDevice();

        $this->fromDevice($deviceA)->getJson('/protected')
            ->assertJson(['message' => 'Se cerró tu sesión porque se inició sesión con tu cuenta en otro dispositivo.']);
    }

    public function test_models_without_the_trait_are_ignored(): void
    {
        $this->app['request']->setLaravelSession($this->app['session']->driver());
        $admin = new class extends \Illuminate\Foundation\Auth\User
        {
            protected $table = 'users';
        };

        event(new Login('admin', $admin->newQuery()->first(), false));

        $this->assertNull($this->user->fresh()->single_session_token);
    }

    public function test_the_token_stays_out_of_the_user_json_and_updated_at_is_untouched(): void
    {
        $this->user->forceFill(['updated_at' => now()->subDay()])->save();
        $updatedAt = $this->user->fresh()->updated_at;

        $this->loginDevice();

        $user = $this->user->fresh();
        $this->assertNotNull($user->single_session_token);
        $this->assertArrayNotHasKey('single_session_token', $user->toArray());
        $this->assertEquals($updatedAt, $user->updated_at);
    }

    public function test_sessions_from_before_the_package_was_installed_are_left_alone(): void
    {
        $this->actingAs($this->user)->getJson('/protected')->assertOk();
    }
}
