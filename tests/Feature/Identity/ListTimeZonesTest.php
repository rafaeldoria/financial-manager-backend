<?php

namespace Tests\Feature\Identity;

use DateTimeZone;
use Tests\TestCase;

final class ListTimeZonesTest extends TestCase
{
    public function test_a_guest_can_list_time_zones_for_profile_selection(): void
    {
        $response = $this->getJson('/api/time-zones')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json');

        $this->assertSame(
            ['data' => DateTimeZone::listIdentifiers()],
            (array) json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR),
        );
    }
}
