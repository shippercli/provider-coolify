<?php

declare(strict_types=1);

namespace ShipperCli\ProviderCoolify\Tests;

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyApiClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

/** Runs complete deployments against an in-memory Coolify, so shared-resource writes cannot go unnoticed. */
final class SeparatePreviewApplicationTest extends TestCase
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $resources = [];

    /** @var list<array{string, string, array<string, mixed>|null}> */
    private array $writes = [];

    protected function tearDown(): void
    {
        \putenv('GITHUB_PR_NUMBER=');
        \putenv('GITHUB_HEAD_REF=');
    }

    public function testEachPullRequestGetsItsOwnResourcesAndLeavesTheParentUntouched(): void
    {
        $provider = $this->provider();
        self::assertTrue($provider->apply($this->project(), $this->profile('production', 'main', 'shop.example.test')), $provider->getLastError());
        $parent = $this->resources;
        self::assertSame(['shop-production', 'shop-production-queue-default-'.\substr(\hash('sha256', 'queue-default'), 0, 8).'-1'], $this->names('applications'));

        foreach ([42, 43] as $number) {
            $this->writes = [];
            $settings = ['pull_request_id' => $number, 'preview_environment_variables' => ['APP_ENV' => 'preview']];
            $profile = $this->profile('production', 'feature-'.$number, "pr-{$number}.example.test", $settings);
            self::assertTrue($provider->apply($this->project(), $profile), $provider->getLastError());

            $application = $this->named('applications', 'shop-production-pr-'.$number);
            self::assertSame('feature-'.$number, $application['git_branch']);
            self::assertSame("https://pr-{$number}.example.test", $application['domains']);
            self::assertFalse($application['is_preview_deployments_enabled']);
            self::assertSame(['APP_ENV' => 'preview'], \array_intersect_key($application['envs'], ['APP_ENV' => 1, 'SECRET' => 1]));
            self::assertCount(1, $application['tasks']);
            self::assertSame('uploads-pr-'.$number, $application['storages'][0]['name']);
            self::assertNotSame([], $this->named('databases', 'main-pr-'.$number));
            self::assertNotSame([], $this->named('services', 'shop-production-stack-pr-'.$number));
        }

        foreach ($parent as $kind => $resources) {
            foreach ($resources as $uuid => $resource) {
                self::assertSame($resource, $this->resources[$kind][$uuid], "The preview changed the parent's {$kind}/{$uuid}.");
            }
        }

        $profile = $this->profile('production', 'feature-42', 'pr-42.example.test', ['pull_request_id' => 42]);
        self::assertTrue($provider->destroy($this->project(), $profile), $provider->getLastError());
        foreach (['applications', 'databases', 'services'] as $kind) {
            $names = \implode(' ', $this->names($kind));
            self::assertStringNotContainsString('pr-42', $names);
            self::assertStringContainsString('pr-43', $names);
            foreach (\array_keys($parent[$kind]) as $uuid) {
                self::assertArrayHasKey($uuid, $this->resources[$kind]);
            }
        }
    }

    public function testPreviewProfileUsesThePullRequestNumberFromTheEnvironment(): void
    {
        $provider = $this->provider();
        $project = $this->project();
        foreach ([42, 43] as $number) {
            \putenv('GITHUB_PR_NUMBER='.$number);
            \putenv('GITHUB_HEAD_REF=feature-'.$number);
            self::assertTrue($provider->apply($project, $this->profile('preview', 'feature-'.$number, "pr-{$number}.example.test")), $provider->getLastError());
            // A preview profile declares its own environment, as with other providers.
            self::assertSame('from-profile', $this->named('applications', 'shop-preview-pr-'.$number)['envs']['SECRET']);
        }

        // Orphan cleanup runs outside a pull request, with the placeholder still in the domain.
        \putenv('GITHUB_PR_NUMBER=');
        $profile = $this->profile('preview', 'main', 'pr-${GITHUB_PR_NUMBER}.example.test');
        $sites = $provider->listSites($project, $profile);
        self::assertSame(['pr-42.example.test', 'pr-43.example.test'], \array_column($sites, 'domain'));
        self::assertTrue($provider->deleteSiteWithDatabases($project, $profile, $sites[0]['site_id']), $provider->getLastError());
        self::assertSame(['pr-43.example.test'], \array_column($provider->listSites($project, $profile), 'domain'));
        self::assertStringNotContainsString('pr-42', \implode(' ', [...$this->names('applications'), ...$this->names('databases'), ...$this->names('services')]));
    }

    public function testRollbackTargetsThePreviewApplication(): void
    {
        $provider = $this->provider();
        self::assertTrue($provider->apply($this->project(false), $this->profile('production', 'main', 'shop.example.test')), $provider->getLastError());
        $profile = $this->profile('production', 'feature', 'pr-42.example.test', ['pull_request_id' => 42]);
        self::assertTrue($provider->apply($this->project(false), $profile), $provider->getLastError());
        $uuid = $this->named('applications', 'shop-production-pr-42')['uuid'];

        $this->writes = [];
        self::assertTrue($provider->rollback($this->project(false), $profile, 'previous'), $provider->getLastError());
        self::assertSame([['POST', "/applications/{$uuid}/rollback", ['commit' => 'previous']]], $this->writes);
    }

    public function testPreviewOfAnotherBranchIsRefusedBeforeAnyChange(): void
    {
        \putenv('GITHUB_HEAD_REF=feature');
        $provider = $this->provider();

        self::assertFalse($provider->apply($this->project(), $this->profile('production', 'main', 'pr-42.example.test', ['pull_request_id' => 42])));
        self::assertStringContainsString("branch 'main' instead of the pull request branch 'feature'", $provider->getLastError());
        self::assertSame([], $this->writes);
    }

    public function testExplicitPreviewDomainsReplaceTheProfileDomains(): void
    {
        $provider = $this->provider();
        $profile = $this->profile('production', 'feature', 'shop.example.test', ['pull_request_id' => 42, 'preview_domains' => [
            'domains' => 'a-${GITHUB_PR_NUMBER}.example.test, https://b.example.test',
            'docker_compose_domains' => [['name' => 'web', 'domains' => 'web-${GITHUB_PR_NUMBER}.example.test']],
        ]]);
        self::assertTrue($provider->apply($this->project(), $profile), $provider->getLastError());

        $application = $this->named('applications', 'shop-production-pr-42');
        self::assertSame('https://a-42.example.test,https://b.example.test', $application['domains']);
        self::assertSame([['name' => 'web', 'domain' => 'https://web-42.example.test']], $application['docker_compose_domains']);
    }

    private function provider(): CoolifyProvider
    {
        $config = [
            'url' => 'https://coolify.example.test', 'api_token' => 'token', 'server_uuid' => 'server',
            'project_uuid' => 'project', 'environment_uuid' => 'environment',
            'storages' => [['type' => 'persistent', 'name' => 'uploads', 'mount_path' => '/uploads']],
            'docker_compose' => "services:\n  cache:\n    image: redis\n",
        ];

        return new CoolifyProvider($config, new CoolifyApiClient($config['url'], 'token', transport: $this->respond(...)));
    }

    /** @param array<string, mixed>|null $body */
    private function respond(string $method, string $path, ?array $body): array
    {
        if ($method !== 'GET') {
            $this->writes[] = [$method, $path, $body];
        }
        \parse_str((string) \parse_url($path, PHP_URL_QUERY), $query);
        $segments = \explode('/', \trim((string) \parse_url($path, PHP_URL_PATH), '/'));
        [$kind, $id, $section] = $segments + [null, null, null];
        if ($kind === 'deploy') {
            return ['deployments' => [['deployment_uuid' => 'deployment', 'resource_uuid' => $query['uuid']]]];
        }
        if (! \in_array($kind, ['applications', 'databases', 'services'], true)) {
            return $kind === 'deployments' && $id !== null ? ['deployment_uuid' => $id, 'status' => 'finished'] : [];
        }
        if ($id === null && $method === 'GET') {
            return \array_values(\array_filter(
                $this->resources[$kind] ?? [],
                static fn (array $resource): bool => ! isset($query['tag']) || \in_array($query['tag'], $resource['tags'], true),
            ));
        }
        if ($method === 'POST' && ($id === null || (! isset($this->resources[$kind][$id]) && $section === null))) {
            $uuid = $kind.'-'.(\count($this->writes) + \count($this->resources, COUNT_RECURSIVE));
            $this->resources[$kind][$uuid] = ['uuid' => $uuid, ...($body ?? []), 'envs' => [], 'storages' => [], 'tasks' => []];

            return $kind === 'databases'
                ? [...$this->resources[$kind][$uuid], 'internal_db_url' => "mysql://user:password@{$uuid}:3306/main"]
                : ['uuid' => $uuid];
        }
        if ($section === 'previews') {
            throw new \RuntimeException('Coolify API request failed (HTTP 404).');
        }
        self::assertArrayHasKey((string) $id, $this->resources[$kind] ?? [], "{$method} {$path}");
        $resource = &$this->resources[$kind][$id];
        if ($section === null) {
            if ($method === 'DELETE') {
                unset($resource, $this->resources[$kind][$id]);

                return [];
            }
            $resource = [...$resource, ...($body ?? [])];

            return $resource;
        }
        if ($method === 'POST') {
            match ($section) {
                'envs' => $resource['envs'][$body['key']] = $body['value'],
                'storages' => $resource['storages'][] = ['uuid' => 'storage', ...$body],
                'scheduled-tasks' => $resource['tasks'][] = $body,
                default => null,
            };
        }

        return match ($section) {
            'start' => ['deployment_uuid' => 'deployment'],
            'rollback-images' => ['current' => 'latest', 'images' => [['tag' => 'latest', 'is_current' => true], ['tag' => 'previous']]],
            'rollback' => ['deployment_uuid' => 'deployment'],
            'storages' => ['persistent_storages' => $resource['storages'], 'file_storages' => []],
            default => [],
        };
    }

    /** @return list<string> */
    private function names(string $kind): array
    {
        return \array_values(\array_column($this->resources[$kind] ?? [], 'name'));
    }

    /** @return array<string, mixed> */
    private function named(string $kind, string $name): array
    {
        foreach ($this->resources[$kind] ?? [] as $resource) {
            if ($resource['name'] === $name) {
                return $resource;
            }
        }
        self::fail("Missing {$kind} {$name}; found: ".\implode(', ', $this->names($kind)));
    }

    private function project(bool $workloads = true): object
    {
        return new class($workloads) {
            public function __construct(private bool $workloads) {}
            public function name(): string { return 'shop'; }
            public function repository(): array { return ['url' => 'https://github.com/example/shop']; }
            public function databases(): array
            {
                return $this->workloads ? [new class {
                    public function name(): string { return 'main'; }
                    public function user(): string { return 'shop'; }
                    public function type(): string { return 'mysql'; }
                }] : [];
            }
            public function queues(): array
            {
                return $this->workloads ? ['default' => new class {
                    public function processes(): int { return 1; }
                    public function user(): string { return ''; }
                }] : [];
            }
            public function cron(): array
            {
                return $this->workloads ? ['schedule' => new class {
                    public function command(): string { return 'php artisan schedule:run'; }
                    public function frequency(): string { return '* * * * *'; }
                    public function user(): string { return ''; }
                }] : [];
            }
        };
    }

    /** @param array<string, mixed> $settings */
    private function profile(string $name, string $branch, string $domain, array $settings = []): object
    {
        return new class($name, $branch, $domain, $settings) {
            public function __construct(private string $name, private string $branch, private string $domain, private array $settings) {}
            public function name(): string { return $this->name; }
            public function branch(): string { return $this->branch; }
            public function get(string $key, mixed $default = null): mixed { return $key === 'domain' ? $this->domain : $default; }
            public function config(): array { return ['coolify' => $this->settings]; }
            public function environment(): object
            {
                return new class {
                    public function variables(): array { return ['SECRET' => 'from-profile']; }
                };
            }
        };
    }
}
