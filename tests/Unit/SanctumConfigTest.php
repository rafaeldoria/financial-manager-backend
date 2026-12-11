<?php

namespace Tests\Unit;

use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SanctumConfigTest extends TestCase
{
    #[DataProvider('domains')]
    public function test_stateful_domains_always_include_the_current_host_and_the_env_extras(?string $env, array $extras): void
    {
        $this->setEnv($env);

        try {
            $stateful = (require __DIR__.'/../../config/sanctum.php')['stateful'];
        } finally {
            $this->setEnv(null);
        }

        $this->assertSame(Sanctum::$currentRequestHostPlaceholder, $stateful[0]);
        $this->assertSame($extras, array_slice($stateful, 1));
    }

    public static function domains(): array
    {
        return [
            'unset' => [null, []],
            'empty' => ['', []],
            'extras' => [' app.example.test , api.example.test:8443,', ['app.example.test', 'api.example.test:8443']],
        ];
    }

    private function setEnv(?string $value): void
    {
        if ($value === null) {
            unset($_ENV['SANCTUM_STATEFUL_DOMAINS'], $_SERVER['SANCTUM_STATEFUL_DOMAINS']);
            putenv('SANCTUM_STATEFUL_DOMAINS');

            return;
        }
        $_ENV['SANCTUM_STATEFUL_DOMAINS'] = $_SERVER['SANCTUM_STATEFUL_DOMAINS'] = $value;
        putenv('SANCTUM_STATEFUL_DOMAINS='.$value);
    }
}
