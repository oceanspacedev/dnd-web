<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\DataAccess\NonAdminBehaviourTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class NonAdminBehaviourSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
