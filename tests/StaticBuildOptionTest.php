<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderCoolify\CoolifyProvider;

final class StaticBuildOptionTest extends TestCase
{
    /** @param array<string, mixed> $application */
    #[DataProvider('options')]
    public function testStaticOutputOptionsMatchTheBuildPack(string $buildPack, array $application, ?string $rejected): void
    {
        $project = new class {
            public function name(): string { return 'storefront'; }
            public function repository(): array { return ['url' => 'https://github.com/example/storefront']; }
            public function nginxConfig(): string { return ''; }
        };
        $profile = new class($buildPack, $application) {
            /** @param array<string, mixed> $application */
            public function __construct(private readonly string $buildPack, private readonly array $application) {}
            public function name(): string { return 'production'; }
            public function config(): array { return ['coolify' => ['build_pack' => $this->buildPack, 'application' => $this->application]]; }
        };
        $errors = (new CoolifyProvider(['url' => 'https://coolify.example.test', 'api_token' => 'token', 'server_uuid' => 'server']))->validate($project, $profile);

        self::assertSame($rejected === null ? [] : [$rejected], \array_values(\array_filter(
            $errors,
            static fn (string $error): bool => \str_contains($error, 'Coolify application setting'),
        )));
    }

    public function testStaticOutputCannotBeCombinedWithWorkers(): void
    {
        $project = new class {
            public function name(): string { return 'storefront'; }
            public function repository(): array { return ['url' => 'https://github.com/example/storefront']; }
            public function queues(): array { return ['default' => new class {}]; }
        };
        foreach ([true, false] as $static) {
            $profile = new class($static) {
                public function __construct(private readonly bool $static) {}
                public function name(): string { return 'production'; }
                public function config(): array { return ['coolify' => ['build_pack' => 'nixpacks', 'application' => ['is_static' => $this->static]]]; }
            };
            $errors = \implode("\n", (new CoolifyProvider(['url' => 'https://coolify.example.test', 'api_token' => 'token', 'server_uuid' => 'server']))->validate($project, $profile));

            self::assertSame($static, \str_contains($errors, 'cannot run Shipper queue workers'), $errors);
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, string|null}> */
    public static function options(): iterable
    {
        $static = ['is_static' => true, 'is_spa' => true, 'publish_directory' => 'dist', 'static_image' => 'nginx:alpine'];
        yield 'nixpacks static' => ['nixpacks', $static, null];
        yield 'railpack static' => ['railpack', $static, null];
        yield 'nixpacks explicitly not static' => ['nixpacks', ['is_static' => false], null];
        yield 'static build pack' => ['static', ['publish_directory' => 'public'], null];
        yield 'nixpacks without is_static' => ['nixpacks', ['is_spa' => true], "Coolify application setting 'is_spa' requires the Git static build pack, or Nixpacks/Railpack with is_static enabled."];
        yield 'dockerfile build pack' => ['dockerfile', ['is_static' => true], "Coolify application setting 'is_static' requires the Git static build pack, or Nixpacks/Railpack with is_static enabled."];
    }
}
