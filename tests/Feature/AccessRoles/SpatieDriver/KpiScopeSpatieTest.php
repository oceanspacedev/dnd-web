<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\DataAccess\KpiScopeTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class KpiScopeSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
