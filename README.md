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

- **Zero-Boilerplate Content Endpoints**: Automatically exposes every configured Entity Type and Bundle under `/api/v1/content/{entity_type}/{bundle}`:
  - `GET /api/v1/content/{entity_type}/{bundle}` (collection list; supports opt-in anonymous published reads)
  - `POST /api/v1/content/{entity_type}/{bundle}` (create; supports `?dry_run=true` and `Idempotency-Key`)
  - `GET /api/v1/content/{entity_type}/{bundle}/{id}` (single resource; supports opt-in anonymous published reads)
  - `PATCH /api/v1/content/{entity_type}/{bundle}/{id}` (update; supports `?dry_run=true` and `Idempotency-Key`)
  - `DELETE /api/v1/content/{entity_type}/{bundle}/{id}` (delete; supports `?dry_run=true`, `Idempotency-Key`, and `409 Conflict` referential-integrity protection)
  - `GET /api/v1/content/{entity_type}/{bundle}/{id}/revisions` (immutable revision history)
  - `POST /api/v1/content/{entity_type}/{bundle}/{id}/transitions` (workflow transitions; supports `?dry_run=true` and `Idempotency-Key`)
- **Query Capabilities**: Standardized filtering (`?filter[state]=published`), bounded multi-field OR filtering (`?filter[any_of][0][title][contains]=oak&filter[any_of][1][body][contains]=oak`, 1–10 branches, 1 level deep), sorting (`?sort=-created_at,title`, max 10 clauses by default), offset pagination (`?page[limit]=50&page[offset]=0`, max limit 100), sparse fieldsets (`?fields[node--article]=title,slug` or `?fields[article]=title,slug`), and relationship inclusion (`?include=author,tags`, restricted to visible `entity_reference` fields with configurable caps). Unrecognized query parameters return actionable HTTP `422` RFC 9457 Problem Details.
- **Config & Schema Introspection Endpoints**:
  - `GET /api/v1/schema`, `GET /api/v1/schema/entities/{entity_type}`, and `GET /api/v1/schema/entities/{entity_type}/{bundle}` exposing live compiled JSON Schemas.
  - `GET /api/v1/config` (optional `?prefix=...`), `GET /api/v1/config/diff` (optional `?prefix=...`, `?snapshot_id=...`), `GET /api/v1/config/{name}`, `PUT /api/v1/config/{name}` (`?dry_run=true`, `Idempotency-Key`), and `DELETE /api/v1/config/{name}` (`?dry_run=true`, `?reason=...`, `Idempotency-Key`).
- **Dynamic OpenAPI 3.1 Specification**: Automatically generates `GET /api/v1/openapi.json` from registered entity bundles & field types (`BundleSchemaCompilerInterface`), static API routes, and PSR-14 `OpenApiAlterEvent` listeners while omitting `api_visible: false` fields.
- **Opt-In Public Reads, ETag Caching & CORS**:
  - Anonymous published-content reads (`optional_auth`) when `entity.<entity_type>.<bundle>.read_published` is granted to `role_anonymous`, automatically redacting `created_by`/`updated_by` and `api_visible: false` fields and emitting SHA-256 `ETag`, `If-None-Match` (`304 Not Modified`), `Cache-Control: public, max-age=60` (vs. `private, no-store` for authenticated responses), and `Vary`.
  - Dynamic CORS middleware (`CorsMiddleware`, configured via `api.cors` and disabled by default) enforcing RFC 6454 origin validation, disallowing `*` with `allow_credentials: true`, and merging `Vary: Origin`.
- **Thin Adapter & RFC 9457 Errors**: Contains zero duplicated domain logic; every content, config, and schema request invokes Core's `OperationBus`, and all errors are formatted as RFC 9457 Problem Details (`application/problem+json`) via `phramecms/routing`.

## Usage

Register `ApiModule` in your PhrameCMS `Kernel` (with optional OpenAPI metadata and visibility controls):

```php
use PhrameCms\Api\ApiModule;

$api = new ApiModule(
    title: 'My Site API',
    version: '1.0.0',
    servers: [['url' => 'https://api.example.com']],
    publicOpenApi: true, // set false to require Bearer auth (fails closed with 401)
);
```

Mutating endpoints accept both `application/vnd.api+json` and `application/json` request bodies. Subscribe to `PhrameCms\Api\Event\OpenApiAlterEvent` via PSR-14 to extend the generated OpenAPI document.

## Dependencies

- PHP `^8.5`
- `phramecms/core` (`^0.3.3`)
- `phramecms/routing` (`^0.3.3`)
- `phramecms/entity` (`^0.3.4`)
- `phramecms/config` (`^0.3`)
- `phramecms/user` (`^0.3`, optional — enables Bearer token auth & RBAC/ABAC policy enforcement; endpoints fail closed with `401` when omitted)

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.
