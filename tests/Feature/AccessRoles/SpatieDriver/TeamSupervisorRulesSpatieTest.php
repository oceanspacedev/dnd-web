<?php

namespace Tests\Feature\AccessRoles\SpatieDriver;

use Tests\Concerns\UsesSpatieAccessDriver;
use Tests\Feature\DataAccess\TeamSupervisorRulesTest as LegacyDriverTest;

/** Tes yang sama dengan induknya, dijalankan dengan ACCESS_DRIVER=spatie. */
class TeamSupervisorRulesSpatieTest extends LegacyDriverTest
{
    use UsesSpatieAccessDriver;
}
