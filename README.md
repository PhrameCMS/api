<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Headless API (`phramecms/api`)

Plug-and-play headless REST / JSON:API and dynamic OpenAPI 3.1 module for **PhrameCMS**.

## Responsibilities

- **Zero-Boilerplate Content Endpoints**: Automatically exposes every configured Entity Type and Bundle under `/api/v1/content/{entity_type}/{bundle}` (`GET` list, `POST` create, `GET /{id}`, `PATCH /{id}`, `DELETE /{id}`, `GET /{id}/revisions`, `POST /{id}/transitions`).
- **Query Capabilities**: Standardized filtering (`?filter[status]=published`), sorting (`?sort=-created_at`), cursor/page pagination, sparse fieldsets (`?fields[article]=title,slug`), and relationship inclusion (`?include=author,tags`).
- **Config & Schema Introspection Endpoints**:
  - `/api/v1/schema` and `/api/v1/schema/entities/{type}/{bundle}` exposing live JSON Schemas.
  - `/api/v1/config/{name}` and `/api/v1/config/diff` (RBAC-protected, supporting `?dry_run=true`).
- **Dynamic OpenAPI 3.1 Specification**: Automatically generates `/api/v1/openapi.json` from active modules, entity bundles, field types, and registered Core Operations — staying permanently in sync with site configuration.
- **Thin Adapter Architecture**: Contains zero duplicated domain logic; every request translates into a Core `OperationBus` invocation with the authenticated actor context.

## Dependencies

- PHP `^8.5`
- `phramecms/core`
- `phramecms/routing`
- `phramecms/entity`
- `phramecms/config`
- `phramecms/user` (optional — enforces token auth & RBAC when installed)

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.
