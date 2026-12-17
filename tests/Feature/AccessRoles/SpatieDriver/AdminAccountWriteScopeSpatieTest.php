<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\DataAccess\AdminAccountWriteScopeTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class AdminAccountWriteScopeSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
