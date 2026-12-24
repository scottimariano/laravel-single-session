<?php

namespace ScottiMariano\SingleSession\Tests;

use Illuminate\Foundation\Auth\User as Authenticatable;
use ScottiMariano\SingleSession\HasSingleSession;

class User extends Authenticatable
{
    use HasSingleSession;

    protected $table = 'users';

    protected $guarded = [];
}
