<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\ObservabilityAccessTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class ObservabilityAccessSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
