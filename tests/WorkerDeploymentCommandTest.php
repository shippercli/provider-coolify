<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyApiClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

final class WorkerDeploymentCommandTest extends TestCase
{
    /** @param array<string, mixed> $settings */
    #[DataProvider('settings')]
    public function testDeploymentCommandsRunOnlyOnThePrimaryApplication(array $settings): void
    {
        $scope = 'shippercli-'.\substr(\hash('sha256', \json_encode(['storefront', 'production'], JSON_THROW_ON_ERROR)), 0, 16);
        $apps = [];
        $writes = [];
        $client = new CoolifyApiClient('https://coolify.example.test', 'token', transport: static function (string $method, string $path, ?array $body) use (&$apps, &$writes, $scope): array {
            if ($method === 'GET') {
                return $apps;
            }
            $writes[$body['name']] = $body;

            return ['uuid' => $body['name'], 'name' => $body['name'], 'tags' => [$scope, 'shippercli-managed']];
        });
        $project = new class {
            public function name(): string { return 'storefront'; }
            public function repository(): array { return ['url' => 'https://github.com/example/storefront']; }
        };
        $profile = new class($settings) {
            /** @param array<string, mixed> $settings */
            public function __construct(private readonly array $settings) {}
            public function name(): string { return 'production'; }
            public function config(): array { return ['coolify' => $this->settings]; }
        };
        $provider = new CoolifyProvider([], $client);
        $ensure = static function (string $name, ?string $command) use ($provider, $client, $project, $profile): void {
            (new \ReflectionMethod($provider, 'ensureApplication'))->invoke($provider, $client, $project, $profile, 'project', 'environment', 'production', 'server', $name, $command);
        };

        $ensure('storefront-production', null);
        self::assertSame('php artisan migrate --force', $writes['storefront-production']['post_deployment_command']);
        self::assertSame('php artisan down', $writes['storefront-production']['pre_deployment_command']);

        $ensure('worker', 'php artisan queue:work');
        self::assertArrayNotHasKey('post_deployment_command', $writes['worker']);
        self::assertArrayNotHasKey('pre_deployment_command', $writes['worker']);

        // Earlier releases stored the commands on workers, so an update clears them.
        $apps = [[
            'uuid' => 'worker', 'name' => 'worker', 'tags' => [$scope, 'shippercli-managed'], 'build_pack' => 'nixpacks',
            'git_repository' => 'example/storefront', 'post_deployment_command' => 'php artisan migrate --force',
        ]];
        $ensure('worker', 'php artisan queue:work');
        self::assertSame('', $writes['worker']['post_deployment_command']);
        self::assertArrayNotHasKey('pre_deployment_command', $writes['worker']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function settings(): iterable
    {
        $commands = ['post_deployment_command' => 'php artisan migrate --force', 'pre_deployment_command' => 'php artisan down'];
        yield 'application settings' => [['application' => $commands]];
        yield 'profile settings' => [$commands];
    }
}
