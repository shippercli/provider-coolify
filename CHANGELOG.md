# Changelog

## Unreleased

- Add standalone Shipper provider plugin for Coolify.
- Add Git, Docker Image, and standalone Dockerfile application deployment.
- Add databases, Compose services, storage mounts, environment variables, scheduled tasks, worker applications, and daemon applications.
- Create preview-scoped variables before production ones, so a first apply that sets the same key in both scopes (such as `NIXPACKS_PHP_VERSION`) no longer fails with Coolify's HTTP 409.
- Add deployment status, logs, rollback, preview cleanup, and guarded Coolify server lifecycle operations.
- Return positive site IDs with one bare hostname from preview inventory so Shipper's orphaned-site cleanup accepts Coolify previews instead of aborting. Negative pull request IDs are still accepted for deletion.
- Expose Coolify MCP tool discovery/calls, resources, prompts, infrastructure health summaries, and paginated unhealthy-resource inventory.
- Honor Coolify `Retry-After` responses with bounded retries for safe REST and MCP reads; do not retry mutations.
- Add cloud-provider token renaming and private-key CRUD operations.
- Install the unpublished provider from its GitHub VCS repository until a stable Packagist release is available.
- Reconcile existing service tags through Coolify's dedicated tag endpoint instead of sending tags in the service update payload.
- Preserve Coolify's GitHub repository path on redeploy and keep deploy-key selection on application creation.
- Keep databases that are no longer declared. Set `reconcile_databases: true` to delete them on apply, as earlier versions always did.
- Keep a Compose or catalog service that is no longer declared. Set `reconcile_services: true` to delete it with its data, as earlier versions always did. Destroy keeps undeclared databases and services unless opted in.
- List kept databases and the owned resources that apply deletes because they are no longer declared in the `plan` output.
- Deploy each pull request as a separate application with its own databases, workers, scheduled tasks, volumes and Compose service, instead of changing the profile's application. A `preview` profile takes the number from `GITHUB_PR_NUMBER`.
