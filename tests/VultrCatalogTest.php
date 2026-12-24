<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyApiClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

final class VultrCatalogTest extends TestCase
{
    public function testOperatingSystemsUseCoolifysRoute(): void
    {
        $client = new CoolifyApiClient('https://coolify.example.test', 'token', transport: static fn (string $method, string $path): array => match ("{$method} {$path}") {
            'GET /vultr/os' => [['id' => 2284]],
            'GET /vultr/os?cloud_provider_token_uuid=vultr-token' => [['id' => 2285]],
            default => throw new \RuntimeException('Coolify API request failed (HTTP 404): '.$path),
        });
        $provider = new CoolifyProvider([], $client);

        self::assertSame([['id' => 2284]], $provider->cloudServerCatalog('vultr', 'operating-systems'));
        self::assertSame([['id' => 2285]], $provider->cloudServerCatalog('vultr', 'os', 'vultr-token'));
    }
}
