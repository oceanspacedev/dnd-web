<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\AccessRoles\SpecialAccessPermissionTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class SpecialAccessPermissionSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
