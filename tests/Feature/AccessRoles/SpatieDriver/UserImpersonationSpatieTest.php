<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\UserImpersonationTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class UserImpersonationSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
