<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\LogViewerAccessTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class LogViewerAccessSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
