<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\DataAccess\LegacyAndMastersScopeTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class LegacyAndMastersScopeSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
