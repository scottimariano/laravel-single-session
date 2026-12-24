<?php

namespace ScottiMariano\SingleSession;

use Closure;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every login of a HasSingleSession user stamps a random token in a cookie of the device and
 * in the user's single_session_token column. A device whose token is no longer the user's
 * was displaced by a later login.
 *
 * Why a cookie and not the session: the active device keeps its token when its session expires
 * and it comes back through remember-me, while a displaced device cannot get a new one that way.
 * Laravel shares one remember token among all the devices of a user, so the remember-me cookie
 * alone cannot tell them apart. The cookie is encrypted by the app like any other.
 */
class EnforceSingleSession
{
    /** The cookie and the users column that hold the token. */
    public const TOKEN = 'single_session_token';

    /** Session key with the time a session was displaced. */
    public const DISPLACED_AT = 'single_session_displaced_at';

    /** Seconds the displaced session keeps answering with the reason, for requests already on their way. */
    public const DISPLACED_FOR = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $request->hasSession() || ! $user || $user->{self::TOKEN} === null) {
            return $next($request);
        }

        if ($request->cookie(self::TOKEN) !== $user->{self::TOKEN}) {
            $this->forgetCookies();

            // Emptied, not destroyed: requests sent alongside this one still find the session,
            // and get the reason instead of a plain "Unauthenticated." (see wasDisplaced).
            $request->session()->flush();
            $request->session()->put(self::DISPLACED_AT, now()->getTimestamp());
            $request->session()->regenerateToken();

            throw new SessionDisplacedException(__('single-session::messages.displaced'));
        }

        return $next($request);
    }

    public function stamp(Login $event): void
    {
        if (request()->hasSession()) {
            request()->session()->forget(self::DISPLACED_AT);
        }

        if (! in_array(HasSingleSession::class, class_uses_recursive($event->user)) || $this->viaRemember($event->guard)) {
            return;
        }

        $token = Str::random(40);

        Cookie::queue(Cookie::forever(self::TOKEN, $token));

        // A plain update: no updated_at, and no other pending change of the model saved behind the app's back.
        $event->user->newQuery()->whereKey($event->user->getKey())->toBase()->update([self::TOKEN => $token]);
        $event->user->forceFill([self::TOKEN => $token])->syncOriginalAttribute(self::TOKEN);
    }

    /** Whether the request's session was displaced moments ago. */
    public static function wasDisplaced(Request $request): bool
    {
        return $request->hasSession()
            && now()->getTimestamp() - (int) $request->session()->get(self::DISPLACED_AT) < self::DISPLACED_FOR;
    }

    /** A login through the remember-me cookie keeps the device's token, whatever it is. */
    private function viaRemember(string $guard): bool
    {
        $guard = Auth::guard($guard);

        return method_exists($guard, 'viaRemember') && $guard->viaRemember();
    }

    /**
     * Every session guard's remember-me cookie, because the guard in use is not always the default:
     * auth:sanctum switches the default to sanctum, which authenticates through web.
     */
    private function forgetCookies(): void
    {
        Cookie::queue(Cookie::forget(self::TOKEN));

        foreach (config('auth.guards') as $name => $guard) {
            if (($guard['driver'] ?? null) === 'session') {
                Cookie::queue(Cookie::forget(Auth::guard($name)->getRecallerName()));
            }
        }
    }
}
