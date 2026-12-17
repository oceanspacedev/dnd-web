<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\AccessRoles\ShieldPermissionCatalogTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class ShieldPermissionCatalogSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
