<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\AccessRoles\FoundationCommandsTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class FoundationCommandsSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
