# 25. Headless draft previews follow the editor's workspace

Date: 2026-12-10

Issue: <https://git.drupalcode.org/project/canvas/-/work_items/3592506>

## Status

Proposed

## Context

[ADR 22](0022-stage-canvas-drafts-in-workspaces-the-workspace-is-the-unit-of-publish.md)
stages Canvas drafts in workspaces. A content draft is a pending revision
tracked by a workspace, and a config draft is a fallback row of a workspace.
Main (`canvas_default`) is active only in editor requests, and the headless
content API is not one, so it runs in Live. Pending revisions are visible only
inside the workspace that tracks them. When no workspace is active, Canvas reads
drafts from Main.

A headless preview reaches Drupal with a user-bound bearer token
([ADR 14](0014-headless-draft-preview-user-bound-tokens-via-jwt-assertion-grant.md)),
renewed through the editor's Drupal session
([ADR 15](0015-headless-draft-preview-session-renewal-re-anchored-in-drupal-session.md)).
The frontend app calls the content API from its server, so the editor's session,
and the workspace it holds, never reach it. Without a workspace of its own,
every preview shows Main drafts over Live content, whatever workspace the editor
works in.

Core Workspaces checks the current account's `view` access when it activates a
workspace, and again on every switch back into it, for example after code that
ran outside the workspace. Core negotiates the workspace once per request, the
first time something asks for it. On the content API that happens while the
bearer token is being authenticated, while the account is still anonymous.

## Decision

A preview renders the workspace the editor previews in. The workspace travels
from the editor's session to the content API through the assertion and the
token.

1. **The assertion names the workspace.** An assertion minted in a named
   workspace carries its ID in the signed `workspace` claim. Main and Live get
   no claim. The mint route requires the `X-Canvas-Workspace` header
   (`canvas_requires_workspace`), and the Canvas UI sends the workspace its page
   was loaded with, as for every other Canvas request (ADR 22, decision 1). The
   embedded preview on an entity's own routes sends the workspace that page
   rendered in, which Drupal passes in its `drupalSettings`.
   Without the header the mint answers `400 (Bad Request)`. A header naming a
   workspace the session has left gets `409 (Conflict)`. Standalone renewal is a
   top-level navigation, which can't send headers, so the signed `renewUrl`
   names the workspace, Main included, in a `staging_workspace` query parameter.
   Core's `workspace` and `token` query parameters already switch workspaces on
   any request, so the name differs. Renewal answers `400 (Bad Request)` without
   it, and `409 (Conflict)` when the session is in another workspace or the
   workspace was deleted, reported as in ADR 22, decision 6.

2. **The grant binds the workspace to the token.** Before it issues a token, the
   grant loads the claimed workspace and re-checks the subject's `view` access,
   as it re-checks the user and the preview permission. A workspace that doesn't
   exist or can't be viewed refuses the grant, and no token is issued. The grant
   stores the token's workspace in an expirable key-value store that expires
   with the token. The access token itself carries no workspace.

3. **The content API activates the workspace per request.** For a `GET` request
   to the content API or the entity endpoint authenticated by a preview token, a
   request subscriber running after authentication looks up the token's
   workspace. It checks `view` access as the token account and activates the
   workspace for that request only. Persisting it would start a session on a
   bearer API. A negotiator can't do this, because negotiation runs while the
   account is still anonymous. Access is checked as the token account because
   core checks that account again on every later switch into the workspace, so
   activation and every later switch agree. A deleted workspace, or one the
   token account can't view, is refused with `403 (Forbidden)`, as the grant
   refuses it. Rendering with no workspace active would show Main drafts over
   Live content in a preview of the workspace.

4. **Preview tokens may view workspaces.** The preview-safe ceiling includes
   `view own workspace` and `view any workspace`. It leaves out
   `administer workspaces`, which also grants update, delete and publish. A
   token whose user holds `administer workspaces` through a role gets
   `view any workspace` instead, so the token views the workspaces its user can.

5. **Responses report and vary by workspace.** The content API reports the named
   workspace it rendered in `context.workspace`, and `null` for Live or Main.
   The SDK compares that with the claimed workspace and flags a mismatch, for
   a token whose workspace Drupal no longer has on record. The
   content API and the entity endpoint vary by the `workspace` cache context, so
   Dynamic Page Cache keeps Live and workspace responses apart.

## Consequences

1. A preview shows what the editor stages: a named workspace's content and
   drafts, or Main drafts over Live content.
2. Previewing a named workspace needs `view own workspace`, `view any workspace`
   or `administer workspaces` on one of the editor's roles. Without one, the
   content API and the entity endpoint answer `403 (Forbidden)`, and the
   preview shows no content. The same happens when the workspace is deleted
   or view access is revoked while a token is valid. Workspace access a module
   grants only through `hook_workspace_access()` applies only if the hook
   grants it to the token account too. Entity access that comes only from
   `bypass entity access own workspace` does not apply to a preview token
   either. The ceiling leaves that permission out, because it allows every
   operation on the entities in the workspace. Its holder views such an entity
   in the Canvas editor, and the content API and the entity endpoint refuse it.
3. Any client that mints assertions must name its workspace. A Canvas tab or
   standalone preview whose session has moved to another workspace can't renew:
   mint and renewal answer `409 (Conflict)`, and the preview ends when its token
   expires. The editor opens it again from a Canvas tab loaded in the session's
   workspace.
4. Outside a workspace, an entity's latest-version route renders the default
   revision, since pending revisions are visible only inside the workspace that
   tracks them.
