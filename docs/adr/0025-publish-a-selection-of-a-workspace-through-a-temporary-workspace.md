# 25. Publish a selection of a workspace through a temporary workspace

Date: 2026-12-09

Issue: <https://git.drupalcode.org/project/canvas/-/work_items/3592187>

**Also see the [diagram](../diagrams/workspace-autosave.md).**

## Status

Proposed

## Context

[ADR 22](0022-stage-canvas-drafts-in-workspaces-the-workspace-is-the-unit-of-publish.md)
makes the workspace the unit of publish, which removed the per-item publish
Canvas had before: one unfinished or invalid item holds back every other
change in the workspace. Editors expect to publish the items they select.

Core Workspaces publishes a whole workspace. It has no API to publish a
subset, in 11.3, 11.4 or 11.x. Its publish events, its post-publish cleanup
and Canvas's own publish subscribers all act on "the workspace" of the event.
No contrib module publishes a subset either. `wse` offers "move to another
workspace", a form over core's
`WorkspaceTrackerInterface::moveTrackedEntities()`. `workspace_config` stages
config in a workspace and has no per-item operation.

## Decision

The workspace stays the unit of publish for core. Canvas publishes a selection
by moving it to a temporary workspace and publishing that one. It requires
neither `wse` nor `workspace_config`; it uses the core move API.

1. **The request.** `POST /canvas/api/v0/auto-saves/publish` takes an optional
   `selection`: a list of auto-save keys, each also present in
   `pendingChanges`. Without it, the whole workspace publishes, as before.
2. **The publish.** `CanvasWorkspacePublisher::publishSelected()` does this in
   one database transaction:
   - It creates a temporary top-level workspace.
   - `WorkspaceAutoSave::moveDrafts()` moves the selection into it: tracked
     revisions (every translation, and dependent entities such as path
     aliases), fallback rows of config drafts with their metadata and staged
     config translations, draft markers, and stored form violations.
   - It publishes the temporary workspace with core's publisher. Every publish
     subscriber sees a workspace that holds exactly the selection.
   - It deletes the temporary workspace.

   A failure at any step rolls back the transaction. The source workspace then
   holds every draft as before, and no temporary workspace remains.
3. **The temporary workspace is not available to anyone.** It has its own
   provider, `CanvasTempWorkspaceProvider` (`canvas_temp`). Core lists only
   workspaces of the default provider, and the Canvas API lists only the
   default and the Main provider. The provider allows `view` only during the
   publisher's own switch into the workspace, and forbids every other
   operation for every account.
4. **Validation covers the selection.** Entity validation, stored form
   violations, conflict detection and the staleness check apply to the
   selected items only. An invalid, conflicted or stale item outside the
   selection does not block the publish. Error responses name the keys of the
   source workspace, not of the temporary one.
5. **Dependencies are not added.** A selected code component is refused (HTTP
   424, error code 3) while the global asset library or the brand kit has a
   pending change outside the selection. The client must select it too.
6. **Access.** Publish access is checked on the source workspace. The
   temporary workspace is published without an access check.
7. **Canvas only.** The core Workspaces UI, Drush and cron publish whole
   workspaces.
8. **A module can refuse the selection for a workspace.** A publish gate on
   the publish event sees the temporary workspace, not the source workspace.
   `hook_canvas_workspace_publish_selection_access()` lets a module that
   gates a workspace as a whole forbid the selection. The publisher asks it
   before the move (HTTP 409 with the reason), and the workspace API reports
   the answer as `access.publishSelection`, which decides whether the UI
   offers checkboxes.
9. **Review workflows.** `canvas_workflows` implements the hook:
   - A workspace without a review workflow allows a selection.
   - A workspace with a review workflow allows it only when the workflow has
     "Allow publishing a selection of changes" set (off by default) and the
     workspace is in an approved state. The approval covers every change, so
     the remaining changes stay approved and a schedule stays in place. A
     later edit demotes the workspace as before.

## Consequences

1. Per-item publish is back in the Canvas UI: a checkbox per change, "Publish
   N selected", and "Publish all changes" in the menu beside it.
2. A selective publish dispatches core's publish events for the temporary
   workspace, not for the source workspace. A subscriber that keys on the
   workspace ID sees an ID with the `canvas_tmp_` prefix.
3. The whole-workspace publish still ships entries the pending list hides,
   such as changes to a non-default translation only. A selection ships the
   listed keys and what travels with them.
4. The source and the temporary workspace must be top-level without children,
   a requirement of core's move API. Canvas-managed workspaces already are.
5. A module with a pre-publish gate on a workspace must implement
   `hook_canvas_workspace_publish_selection_access()`, or a selection passes
   its gate unseen.
6. `WorkspaceAutoSave::moveDrafts()` moves pending changes between two
   workspaces. A "move to another workspace" feature can build on it.
