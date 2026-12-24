<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyMcpClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

final class McpClientSettingsTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $messages = [];

    public function testMcpHonoursTheConfiguredTimeoutAndTlsVerification(): void
    {
        $provider = new CoolifyProvider([
            'url' => 'http://127.0.0.1:1', 'api_token' => 'token', 'mcp_enabled' => true, 'timeout' => 7, 'verify_ssl' => false,
        ]);
        try {
            $provider->applicationPreviews('app');
            self::fail('Nothing listens on the test port.');
        } catch (\RuntimeException) {
        }

        $settings = (new \ReflectionProperty($provider, 'mcpClient'))->getValue($provider)->__debugInfo();
        self::assertSame([7, false], [$settings['timeout'], $settings['verifySsl']]);

        $provider = new CoolifyProvider(['url' => 'http://127.0.0.1:1', 'api_token' => 'token', 'timeout' => 7, 'verify_ssl' => false]);
        $settings = (new \ReflectionMethod($provider, 'getMcpClient'))->invoke($provider)->__debugInfo();
        self::assertSame([7, false], [$settings['timeout'], $settings['verifySsl']]);
    }

    public function testCatalogsFollowTheNextCursor(): void
    {
        $client = $this->client(static fn (array $message): array => match ($message['method']) {
            'initialize' => ['protocolVersion' => '2025-11-25'],
            'tools/list' => isset($message['params']['cursor'])
                ? ['tools' => [['name' => 'list_application_previews']]]
                : ['tools' => [['name' => 'get_infrastructure_overview']], 'nextCursor' => 'page-2'],
            'resources/list' => isset($message['params']['cursor'])
                ? ['resources' => [['uri' => 'b']]]
                : ['resources' => [['uri' => 'a']], 'nextCursor' => 'page-2'],
            'tools/call' => ['structuredContent' => ['data' => ['previews' => [['pull_request_id' => 42]]]]],
            default => [],
        });

        self::assertSame([['pull_request_id' => 42]], $client->listApplicationPreviews('app'));
        self::assertSame([['uri' => 'a'], ['uri' => 'b']], $client->resources());
    }

    public function testRepeatedCursorFailsInsteadOfLooping(): void
    {
        $client = $this->client(static fn (array $message): array => $message['method'] === 'initialize'
            ? ['protocolVersion' => '2025-11-25']
            : ['prompts' => [], 'nextCursor' => 'same']);

        $this->expectExceptionMessage('pagination repeated a page');
        $client->prompts();
    }

    public function testLongRetryHintFailsImmediately(): void
    {
        $client = $this->client(static fn (array $message): ?array => $message['method'] === 'tools/list'
            ? null
            : ['protocolVersion' => '2025-11-25'], retryAfter: '6');

        $started = \microtime(true);
        try {
            $client->tools();
            self::fail('Expected the rate limit to be reported.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Retry after 6 seconds', $exception->getMessage());
        }
        self::assertLessThan(3, \microtime(true) - $started);
        self::assertCount(1, \array_filter($this->messages, static fn (array $message): bool => $message['method'] === 'tools/list'));
    }

    /** @param \Closure(array<string, mixed>): (array<string, mixed>|null) $result */
    private function client(\Closure $result, string $retryAfter = '0'): CoolifyMcpClient
    {
        return new CoolifyMcpClient('https://coolify.example.test', 'token', transport: function (array $message) use ($result, $retryAfter): array {
            $this->messages[] = $message;
            $payload = $result($message);

            return $payload === null
                ? ['status' => 429, 'headers' => ['Retry-After' => $retryAfter], 'body' => '']
                : ['status' => 200, 'headers' => [], 'body' => \json_encode(['jsonrpc' => '2.0', 'id' => $message['id'] ?? null, 'result' => $payload], JSON_THROW_ON_ERROR)];
        });
    }
}
