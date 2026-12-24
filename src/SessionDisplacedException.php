<?php

namespace ScottiMariano\SingleSession;

use Illuminate\Auth\AuthenticationException;

/**
 * Thrown when the session was ended because the same user logged in on another device.
 * Being an AuthenticationException, Laravel renders it as usual (401 JSON or redirect to login);
 * render it yourself to tell the front end apart from a plain "Unauthenticated.".
 */
class SessionDisplacedException extends AuthenticationException {}
