<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyApiClient;
use ShipperCli\ProviderCoolify\CoolifyMcpClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

/**
 * Shipper's orphan cleanup rejects the whole inventory unless every site has a
 * positive ID with one domain, and it only matches bare hostnames.
 */
final class PreviewSiteIdentityTest extends TestCase
{
    private const DOMAIN = 'https://pr-${GITHUB_PR_NUMBER}.example.test';

    /** @var list<array{string, string}> */
    private array $calls = [];

    public function testMcpInventoryIsAcceptedByOrphanCleanupAndRoundTripsToThePullRequest(): void
    {
        $provider = $this->provider(true, 'https://app.example.test', [
            ['pull_request_id' => 42, 'fqdn' => 'https://admin-42.example.test, https://PR-42.example.test:8443/path'],
            ['pull_request_id' => '43', 'fqdn' => 'https://pr-43.example.test'],
        ]);

        $sites = $this->acceptedByShipper($provider->listSites($this->project(), $this->profile()));

        self::assertSame(['pr-42.example.test', 'pr-43.example.test'], \array_values($sites));
        self::assertTrue($provider->deleteSiteWithDatabases($this->project(), $this->profile(), \array_key_first($sites)), $provider->getLastError());
        self::assertSame([['DELETE', '/applications/app-uuid/previews/42']], $this->deletes());
    }

    public function testApplicationWithAliasesAndRecoveredPreviewsAreAcceptedWithoutMcp(): void
    {
        $provider = $this->provider(false, 'https://app.example.test,https://www.example.test', [], [[
            'uuid' => 'worker-42',
            'name' => 'storefront-preview-pr-42-queue-default-1',
            'tags' => ['shippercli-managed', $this->tag().'-pr-42'],
        ]]);

        $sites = $this->acceptedByShipper($provider->listSites($this->project(), $this->profile()));

        self::assertSame(['app.example.test', 'pr-42.example.test'], \array_values($sites));
        [$applicationId, $previewId] = \array_keys($sites);
        self::assertFalse($provider->deleteSiteWithDatabases($this->project(), $this->profile(), $applicationId));
        self::assertSame([], $this->deletes());
        self::assertTrue($provider->deleteSiteWithDatabases($this->project(), $this->profile(), $previewId), $provider->getLastError());
        self::assertSame([['DELETE', '/applications/app-uuid/previews/42'], ['DELETE', '/applications/worker-42']], $this->deletes());
    }

    /**
     * Mirrors the checks in Shipper's CleanupOrphanedSitesFlow and FindOrphanedSitesAction.
     *
     * @param array<int, array{site_id: int, domain: string}> $sites
     * @return array<int, string>
     */
    private function acceptedByShipper(array $sites): array
    {
        $accepted = [];
        foreach ($sites as $site) {
            self::assertGreaterThan(0, $site['site_id']);
            self::assertNotFalse(\filter_var($site['domain'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME), $site['domain']);
            self::assertArrayNotHasKey($site['site_id'], $accepted, 'One site ID must not have conflicting domains.');
            $accepted[$site['site_id']] = $site['domain'];
        }

        return $accepted;
    }

    /** @return list<array{string, string}> */
    private function deletes(): array
    {
        return \array_values(\array_filter($this->calls, static fn (array $call): bool => $call[0] === 'DELETE'));
    }

    /**
     * @param list<array<string, mixed>> $previews
     * @param list<array<string, mixed>> $workers
     */
    private function provider(bool $mcpEnabled, string $domains, array $previews, array $workers = []): CoolifyProvider
    {
        $app = ['uuid' => 'app-uuid', 'name' => 'storefront-preview', 'fqdn' => $domains, 'tags' => ['shippercli-managed', $this->tag()]];
        $api = new CoolifyApiClient('https://coolify.example.test', 'token', transport: function (string $method, string $path) use ($app, $workers): array {
            $this->calls[] = [$method, $path];

            return match (true) {
                $method === 'DELETE' => [],
                $path === '/applications/app-uuid' => $app,
                $path === '/applications?tag='.$this->tag() => [$app],
                $path === '/applications' => [$app, ...$workers],
                $path === '/applications?tag='.$this->tag().'-pr-42' => $workers,
                default => [],
            };
        });
        $mcp = new CoolifyMcpClient('https://coolify.example.test', 'token', transport: static fn (array $message): array => [
            'status' => 200,
            'headers' => [],
            'body' => \json_encode(['jsonrpc' => '2.0', 'id' => $message['id'] ?? null, 'result' => match ($message['method']) {
                'initialize' => ['protocolVersion' => '2025-11-25'],
                'tools/list' => ['tools' => [['name' => 'list_application_previews']]],
                'tools/call' => ['structuredContent' => ['data' => ['previews' => $previews]]],
                default => [],
            }], JSON_THROW_ON_ERROR),
        ]);

        return new CoolifyProvider(['mcp_enabled' => $mcpEnabled], $api, $mcp);
    }

    private function tag(): string
    {
        return 'shippercli-'.\substr(\hash('sha256', \json_encode(['storefront', 'preview'], JSON_THROW_ON_ERROR)), 0, 16);
    }

    private function project(): object
    {
        return new class {
            public function name(): string { return 'storefront'; }
        };
    }

    private function profile(): object
    {
        return new class(self::DOMAIN) {
            public function __construct(private readonly string $domain) {}
            public function name(): string { return 'preview'; }
            public function config(): array { return []; }
            public function get(string $key, mixed $default = null): mixed { return $key === 'domain' ? $this->domain : $default; }
        };
    }
}
