<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /** Creations require a client-generated `submission_id`; fixtures get a fresh one unless a test sends its own. */
    private const array SUBMITTED_CREATIONS = ['/api/income', '/api/transfers', '/api/recurrences'];

    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        if (in_array($uri, self::SUBMITTED_CREATIONS, true) && ! array_key_exists('submission_id', $data)) {
            $data['submission_id'] = (string) Str::uuid();
        }

        return parent::postJson($uri, $data, $headers, $options);
    }
}
