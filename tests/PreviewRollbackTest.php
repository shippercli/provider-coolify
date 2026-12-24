<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyApiClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

final class PreviewRollbackTest extends TestCase
{
    public function testPullRequestProfileCannotRollBackTheProductionApplication(): void
    {
        $scope = 'shippercli-'.\substr(\hash('sha256', \json_encode(['storefront', 'preview'], JSON_THROW_ON_ERROR)), 0, 16);
        $writes = [];
        $client = new CoolifyApiClient('https://coolify.example.test', 'token', transport: static function (string $method, string $path) use (&$writes, $scope): array {
            if ($method !== 'GET') {
                $writes[] = [$method, $path];

                return ['deployment_uuid' => 'rollback-1'];
            }

            return match ($path) {
                '/applications/app' => ['uuid' => 'app', 'name' => 'storefront-preview', 'tags' => ['shippercli-managed', $scope]],
                '/applications/app/rollback-images' => ['current' => 'current', 'images' => [['tag' => 'previous']]],
                '/deployments/rollback-1' => ['deployment_uuid' => 'rollback-1', 'status' => 'finished'],
                default => [],
            };
        });
        $provider = new CoolifyProvider(['application_uuid' => 'app'], $client);
        $project = new class { public function name(): string { return 'storefront'; } };
        $profile = new class {
            public function name(): string { return 'preview'; }
            public function config(): array { return ['coolify' => ['pull_request_id' => 42]]; }
        };

        self::assertFalse($provider->rollback($project, $profile, 'previous'));
        self::assertStringContainsString('pull request', $provider->getLastError());
        self::assertSame([], $writes);
    }
}
