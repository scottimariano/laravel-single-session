<?php

namespace ScottiMariano\SingleSession;

/**
 * Opts a user model in: its logins displace its other sessions.
 * Keeps the token out of the model's array and JSON output.
 */
trait HasSingleSession
{
    public function initializeHasSingleSession(): void
    {
        $this->makeHidden(EnforceSingleSession::TOKEN);
    }
}
