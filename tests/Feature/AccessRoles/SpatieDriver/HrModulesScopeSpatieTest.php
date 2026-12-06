<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\DataAccess\HrModulesScopeTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class HrModulesScopeSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
