<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\DataAccess\UsersFilamentScopeTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class UsersFilamentScopeSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
