# Changelog

## Unreleased

- Add standalone Shipper provider plugin for Coolify.
- Add Git, Docker Image, and standalone Dockerfile application deployment.
- Add databases, Compose services, storage mounts, environment variables, scheduled tasks, worker applications, and daemon applications.
- Add deployment status, logs, rollback, preview cleanup, and guarded Coolify server lifecycle operations.
- Expose Coolify MCP tool discovery/calls, resources, prompts, infrastructure health summaries, and paginated unhealthy-resource inventory.
- Honor Coolify `Retry-After` responses with bounded retries for safe REST and MCP reads; do not retry mutations.
- Apply the configured `timeout` and `verify_ssl` to MCP requests, cap MCP `Retry-After` waits at five seconds like REST, and read every page of MCP tool, resource and prompt catalogs.
- Add cloud-provider token renaming and private-key CRUD operations.
- Install the unpublished provider from its GitHub VCS repository until a stable Packagist release is available.
- Reconcile existing service tags through Coolify's dedicated tag endpoint instead of sending tags in the service update payload.
- Preserve Coolify's GitHub repository path on redeploy and keep deploy-key selection on application creation.
