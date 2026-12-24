![Laravel Single Session: one active session per user. The last login wins, and the displaced device is told why.](https://raw.githubusercontent.com/scottimariano/laravel-single-session/main/art/banner.png)

# Laravel Single Session

One active session per user: when a user logs in on a new device, the previous device is logged out on its next request, and it is told why.

- **Last login wins**, automatically. No `logoutOtherDevices($password)` call, no password needed.
- **The displaced device knows why.** It gets a `SessionDisplacedException` instead of a plain `Unauthenticated.`, so your front end can show "you signed in somewhere else".
- **Remember me stays safe.** The active device keeps coming back through its remember-me cookie; a displaced one can't use it to take over again.
- **Works with any login flow** that fires Laravel's `Login` event: Fortify, Breeze, Jetstream, Socialite, your own controller.
- **Works with any session driver** (file, database, Redis...) and with Sanctum SPA authentication.

## Installation

```bash
composer require scottimariano/laravel-single-session
php artisan vendor:publish --tag=single-session-migrations
php artisan migrate
```

The migration adds a nullable `single_session_token` column to `users`.

## Usage

Add the `HasSingleSession` trait to your user model. Only models with it are affected, and it keeps the token out of the model's JSON:

```php
use ScottiMariano\SingleSession\HasSingleSession;

class User extends Authenticatable
{
    use HasSingleSession;
}
```

Then add the `single-session` middleware **after** your auth middleware:

```php
Route::middleware(['auth', 'single-session'])->group(function () {
    // ...
});

// Sanctum SPA
Route::middleware(['auth:sanctum', 'single-session'])->group(function () {
    // ...
});
```

Requests without a session are not affected: a mobile app using Sanctum API tokens keeps working while the same user logs in on the web.

Put it on the routes that need a logged-in user, **not on your login route**. If you add it to the whole `web` group, a displaced device that still has its old session would get the displaced response the first time it submits the login form, and log in on the second try.

## The displaced device

When a session is displaced, the middleware throws `SessionDisplacedException`. It extends Laravel's `AuthenticationException`, so your app handles it like any unauthenticated request, with nothing to set up:

- **JSON requests** (an SPA, `Accept: application/json`) get a `401` with the reason in `message`:

  ```json
  { "message": "Your session was ended because your account was signed in on another device." }
  ```

- **Other requests** are redirected to your `login` route. Laravel does not pass the message along on that redirect; see [Your own response](#your-own-response) to flash it.

### The message and its language

The message comes from the package's translation files, under the key `single-session::messages.displaced`. It follows your app's locale (`APP_LOCALE`, or `App::setLocale()`):

| Locale | Message |
|---|---|
| `en` | Your session was ended because your account was signed in on another device. |
| `es` | Se cerró tu sesión porque se inició sesión con tu cuenta en otro dispositivo. |

Any other locale falls back to your app's fallback locale (`APP_FALLBACK_LOCALE`).

### Changing the text or adding a language

Publish the translation files:

```bash
php artisan vendor:publish --tag=single-session-translations
```

They are copied to `lang/vendor/single-session/{locale}/messages.php`. Laravel reads them before the package's own files, so edit the text there:

```php
// lang/vendor/single-session/es/messages.php
return [
    'displaced' => 'Se ha iniciado sesión en otro dispositivo.',
];
```

To add a language, create its folder with the same file, e.g. `lang/vendor/single-session/pt/messages.php`. You only need to keep the languages you change: any file you delete falls back to the package's version.

### Your own response

To change the response itself, register a renderer for the exception in `bootstrap/app.php`. For example, a stable `reason` your front end can check instead of the text, and a flashed message for regular web requests:

```php
use Illuminate\Http\Request;
use ScottiMariano\SingleSession\SessionDisplacedException;

->withExceptions(function (Exceptions $exceptions) {
    $exceptions->render(function (SessionDisplacedException $e, Request $request) {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $e->getMessage(),
                'reason' => 'session_displaced',
            ], 401);
        }

        return redirect()->route('login')->with('status', $e->getMessage());
    });
})
```

`$e->getMessage()` is already translated.

## How it works

Every login of a user with `HasSingleSession` creates a random token and stores it in two places: in `users.single_session_token` and in an encrypted `single_session_token` cookie on that device. The middleware compares them on each request. If they differ, a later login replaced this device: its session is emptied, its remember-me cookies are removed and the exception is thrown.

The session is emptied rather than destroyed, and remembers for a minute that it was displaced. An SPA often sends several requests at once; the ones that arrive after the first was rejected find no user and would get a plain `Unauthenticated.` from the auth middleware. During that minute they get `SessionDisplacedException` too, so whichever response your front end handles first carries the reason. Logging in again clears the mark.

Why a cookie and not the session: Laravel gives all of a user's devices the same remember token, so the remember-me cookie alone cannot tell the active device from a displaced one. With the token in its own cookie, the active device keeps it when its session expires and it comes back through remember-me, and a login through remember-me never creates a new token, so a displaced device cannot take over that way. The cookie also survives the session id regeneration that most login flows do after logging in.

### Remember me

Remember me only skips the password on the device that is still the active one. Moving to another device always takes the password. Say Ana checks "remember me" on her laptop and on her phone:

1. She logs in on her **laptop**. The laptop is the active device.
2. She logs in on her **phone**. The phone is now the active device; the laptop is displaced.
3. Next day she opens her **laptop**. Its session has expired, so Laravel logs her in through the remember-me cookie. That login keeps the laptop's old token, so the laptop is told it was displaced and its remember-me cookie is removed. The phone stays logged in.
4. To use the laptop again, she logs in with her password. The laptop is the active device again, and the phone will be displaced on its next request, the same way.

On the active device, remember me works as usual: if Ana only uses her laptop, she comes back the next day without typing her password.

Otherwise two devices holding a remember-me cookie could keep displacing each other without anyone typing a password, and one session per user would no longer mean much.

## Good to know

- **Existing sessions** keep working after you install the package until the user's next login (the column starts as `null`). From then on, devices without the new token are displaced.
- **Cookies are the device.** Two browsers, or a private window, are two devices. Clearing cookies logs that device out, as it would anyway.
- **Logging in as someone else** (an admin impersonating a user) displaces that user if your impersonation fires the `Login` event. Most impersonation packages log in quietly, without it.
- **Your tests:** `actingAs()` fires no `Login` event, so it is not affected unless the user already has a token from an earlier login in the same test.
- **Guards:** what counts is the model, not the guard. A login on any guard displaces the other devices of a model with the trait; an `admin` guard whose model doesn't use it is ignored and needs no column. On displacement, the remember-me cookies of every session guard are removed, since `auth:sanctum` and friends authenticate through another guard.

## Testing

```bash
composer test
```

## License

MIT. See [LICENSE](LICENSE).
