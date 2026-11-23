# AGENTS.md — `phramecms/api`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/api` is a **thin headless API adapter** exposing JSON:API-style REST endpoints (`/api/v1/content/*`, `/api/v1/config/*`, `/api/v1/schema`) and a live auto-generated OpenAPI 3.1 specification (`/api/v1/openapi.json`).

## Strict Boundaries (Non-Goals)
- ZERO duplicated domain logic — every read/write endpoint MUST invoke Core's `OperationBus`
- Never bypass RBAC, validation, or audit logging by touching database tables directly

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/core`, `phramecms/routing`, `phramecms/entity`, `phramecms/config` (optional `phramecms/user`) via `https://git.itsup.dk/PhrameCMS/*.git`

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Api\` -> `src/`, tests: `PhrameCms\Api\Tests\` -> `tests/`.
- Errors MUST follow RFC 9457 Problem Details via `phramecms/routing`.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
