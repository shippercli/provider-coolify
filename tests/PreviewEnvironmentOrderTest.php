<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyApiClient;
use ShipperCli\ProviderCoolify\CoolifyProvider;

final class PreviewEnvironmentOrderTest extends TestCase
{
    /**
     * Coolify copies each newly created production variable into the preview scope
     * unless that key already exists there, and answers 409 to a duplicate create.
     */
    public function testFirstApplyDoesNotRecreateThePreviewVariablesCoolifyCopies(): void
    {
        $stored = [];
        $client = new CoolifyApiClient('https://coolify.example.test', 'token', transport: static function (string $method, string $path, ?array $body) use (&$stored): array {
            if ($method === 'GET') {
                return \array_values($stored);
            }
            $scope = $body['is_preview'] ? 'preview:' : 'production:';
            $id = $scope.$body['key'];
            if ($method === 'POST' && isset($stored[$id])) {
                throw new \RuntimeException('Coolify API request failed (HTTP 409): Environment variable already exists. Use PATCH request to update it.');
            }
            $stored[$id] = $body + ['uuid' => $id];
            if ($method === 'POST' && ! $body['is_preview'] && ! isset($stored['preview:'.$body['key']])) {
                $stored['preview:'.$body['key']] = ['uuid' => 'copy-'.$body['key'], 'is_preview' => true] + $body;
            }

            return [];
        });
        $project = new class {
            public function name(): string { return 'storefront'; }
            public function phpVersion(): string { return '8.3'; }
            public function environment(): object
            {
                return new class {
                    public function variables(): array { return ['APP_ENV' => 'production']; }
                };
            }
        };
        $profile = new class {
            public function name(): string { return 'production'; }
            public function config(): array
            {
                return ['coolify' => ['build_pack' => 'nixpacks', 'preview_environment_variables' => ['APP_ENV' => 'preview']]];
            }
        };
        $provider = new CoolifyProvider([], $client);
        $apply = new \ReflectionMethod($provider, 'applyEnvironment');

        for ($run = 0; $run < 2; $run++) {
            $apply->invoke($provider, $client, 'app', $project, $profile);

            self::assertSame('production', $stored['production:APP_ENV']['value']);
            self::assertSame('preview', $stored['preview:APP_ENV']['value']);
            self::assertSame('8.3', $stored['production:NIXPACKS_PHP_VERSION']['value']);
            self::assertSame('8.3', $stored['preview:NIXPACKS_PHP_VERSION']['value']);
        }
    }
}
