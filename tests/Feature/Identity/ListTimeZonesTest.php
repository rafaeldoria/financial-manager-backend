<?php

namespace Tests\Feature\Identity;

use DateTimeZone;
use Tests\TestCase;

final class ListTimeZonesTest extends TestCase
{
    public function test_a_guest_can_list_time_zones_for_profile_selection(): void
    {
        $this->getJson('/api/time-zones')
            ->assertOk()
            ->assertExactJson(['data' => DateTimeZone::listIdentifiers()]);
    }
}
