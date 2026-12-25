<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyApiClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

final class PlanDeletionTest extends TestCase
{
    /** @return iterable<string, array{array<string, bool>, string}> */
    public static function databaseReconciliation(): iterable
    {
        $kept = 'Keep database, no longer declared: reports (set reconcile_databases: true to delete it)';
        yield 'default' => [[], $kept];
        yield 'disabled' => [['reconcile_databases' => false], $kept];
        yield 'enabled' => [['reconcile_databases' => true], 'Delete database and its data, no longer declared: reports'];
    }

    /** @param array<string, bool> $config */
    #[\PHPUnit\Framework\Attributes\DataProvider('databaseReconciliation')]
    public function testPlanDisclosesWhatApplyDoesWithUndeclaredResources(array $config, string $databaseAction): void
    {
        $scope = 'shippercli-'.\substr(\hash('sha256', \json_encode(['storefront', 'production'], JSON_THROW_ON_ERROR)), 0, 16);
        $databaseTag = static fn (string $name): string => $scope.'-db-'.\substr(\hash('sha256', $name), 0, 10);
        $worker = static fn (string $name, int $replica): string => 'storefront-production-'.$name.'-'.\substr(\hash('sha256', $name), 0, 8).'-'.$replica;
        $databases = [
            ['uuid' => 'db-kept', 'name' => 'main', 'tags' => ['shippercli-managed', $databaseTag('main')]],
            ['uuid' => 'db-stale', 'name' => 'reports', 'tags' => ['shippercli-managed', $databaseTag('reports')]],
            ['uuid' => 'db-other', 'name' => 'other', 'tags' => ['shippercli-managed', 'shippercli-0000000000000000-db-0123456789']],
            ['uuid' => 'db-manual', 'name' => 'manual', 'tags' => []],
        ];
        $applications = \array_map(static fn (string $name): array => ['uuid' => $name, 'name' => $name, 'tags' => ['shippercli-managed', $scope]], [
            'storefront-production', $worker('queue-default', 1), $worker('queue-default', 2), $worker('daemon-horizon', 1),
        ]);
        $services = [['uuid' => 'stack', 'name' => 'storefront-production-stack', 'tags' => ['shippercli-managed', $scope]]];
        $deleted = [];
        $client = new CoolifyApiClient('https://coolify.example.test', 'token', transport: static function (string $method, string $path) use ($databases, $applications, $services, &$deleted): array {
            if ($method === 'DELETE') {
                $deleted[] = \explode('?', $path)[0];

                return [];
            }

            return match (\explode('?', $path)[0]) {
                '/databases' => $databases,
                '/applications' => $applications,
                '/services' => $services,
                default => throw new \RuntimeException("Unexpected Coolify request: {$method} {$path}"),
            };
        });
        $project = new class {
            public function name(): string { return 'storefront'; }
            public function databases(): array
            {
                return [new class {
                    public function name(): string { return 'main'; }
                    public function type(): string { return 'mysql'; }
                }];
            }
            public function queues(): array
            {
                return ['default' => new class {
                    public function processes(): int { return 1; }
                }];
            }
        };
        $profile = new class {
            public function name(): string { return 'production'; }
        };
        $provider = new CoolifyProvider($config, $client);

        $plan = $provider->plan($project, $profile);

        self::assertFalse($plan['blocked'], \implode("\n", $plan['actions']));
        self::assertSame([
            $databaseAction,
            'Delete the owned worker application, no longer declared: '.$worker('queue-default', 2),
            'Delete the owned worker application, no longer declared: '.$worker('daemon-horizon', 1),
            'Delete the owned Coolify service and its data, no longer declared: storefront-production-stack',
        ], \array_values(\array_filter($plan['actions'], static fn (string $action): bool => \str_contains($action, 'no longer declared'))));
        self::assertSame([], $deleted);

        (new \ReflectionMethod($provider, 'applyCustomService'))->invoke($provider, $client, $project, $profile, 'project', '', 'production', 'server');
        self::assertSame(['/services/stack'], $deleted);
    }

    public function testUnreadableWorkerInventoryBlocksThePlan(): void
    {
        $requests = 0;
        $client = new CoolifyApiClient('https://coolify.example.test', 'token', transport: static function (string $method, string $path) use (&$requests): array {
            if (\str_starts_with($path, '/applications?tag=') && ++$requests === 2) {
                throw new \RuntimeException('sensitive API detail');
            }

            return [];
        });
        $plan = (new CoolifyProvider([], $client))->plan(
            new class { public function name(): string { return 'storefront'; } },
            new class { public function name(): string { return 'production'; } },
        );

        self::assertTrue($plan['blocked']);
        self::assertCount(1, $plan['actions']);
        self::assertStringNotContainsString('sensitive', $plan['actions'][0]);
    }
}
