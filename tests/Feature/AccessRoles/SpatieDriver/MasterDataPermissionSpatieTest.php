<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\AccessRoles\MasterDataPermissionTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class MasterDataPermissionSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
