<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\FilamentQueryCountTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class FilamentQueryCountSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
