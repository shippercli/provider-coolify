<?php

declare(strict_types=1);

namespace ShipperCli\ProviderCoolify;

trait CoolifyPreviewOperations
{
    /** @return list<array<string, mixed>> */
    public function applicationPreviews(string $applicationUuid): array
    {
        if (($this->config['mcp_enabled'] ?? false) !== true) {
            return [];
        }
        if (\trim($applicationUuid) === '') {
            throw new \InvalidArgumentException('Coolify application UUID is required to list previews.');
        }

        return $this->getMcpClient()->listApplicationPreviews($applicationUuid);
    }
}
