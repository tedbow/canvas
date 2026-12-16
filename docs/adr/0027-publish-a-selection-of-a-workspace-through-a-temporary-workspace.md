# 27. Publish a selection of a workspace through a temporary workspace

Date: 2026-12-09

Issue: <https://git.drupalcode.org/project/canvas/-/work_items/3592519>

**Also see the [diagram](../diagrams/workspace-autosave.md).**

## Status

Proposed

## Context

[ADR 22](0022-stage-canvas-drafts-in-workspaces-the-workspace-is-the-unit-of-publish.md)
makes the workspace the unit of publish, which removed the per-item publish
Canvas had before. One unfinished or invalid change holds back every other
change in the workspace. Editors expect to publish the changes they select.

Core Workspaces publishes a whole workspace and has no API to publish a part of
one. Its publish events, its cleanup after a publish, and every subscriber to
those events act on one workspace ID. Core can move the entities a workspace
tracks to another workspace (`WorkspaceTrackerInterface::moveTrackedEntities()`),
but only between top-level workspaces without children.

Terms used below:
- The **selection**: the pending changes an editor chose to publish.
- The **source workspace**: the workspace those changes are pending in.
- The **temporary workspace**: a workspace that exists only to publish one
  selection.

## Decision

### 1. The publish request can name a selection

A publish request without a selection publishes the whole source workspace, as
ADR 22 describes. A request with a selection publishes only those changes, and
the others stay pending in the source workspace. The request still names the
reviewed version of each selected change, so a change edited after the review is
refused.

Only the Canvas UI and its API offer this. Core's Workspaces UI, Drush and a
scheduled publish keep publishing whole workspaces.

### 2. A selection is published as a whole temporary workspace

The selection moves to a new temporary workspace, core publishes that
workspace, and it is deleted. All of this is one database transaction, so a
refused or failed publish leaves every change in the source workspace.

A selection of everything that is pending publishes the source workspace
itself, because nothing would stay behind.

For core the workspace stays the unit of publish. Every subscriber to the publish
events sees a workspace that holds exactly the selection, so validation, gates
and cleanup need no notion of a partial publish.

### 3. A selected change takes along what cannot be published apart from it

- A content entity publishes with all its translations, because one revision
  holds them all, and with the entities staged implicitly with it, such as its
  URL alias.
- A config entity publishes with its staged translations.

The stored form violations move with each change, so a selected change with an
invalid form value is refused.

### 4. Nobody can use the temporary workspace

The temporary workspace has its own workspace provider, so neither core nor
Canvas lists it. The provider refuses every operation to every account,
including one with "administer workspaces". Canvas itself can enter it, only
while it publishes. Publish access is checked on the source workspace.

### 5. Only the selection is validated

An invalid, conflicted or outdated change outside the selection does not block
the publish. Errors name changes as the source workspace does, so a client never
sees the temporary workspace.

### 6. A missing dependency refuses the selection

A code component is built against the global asset library and the brand kit. A
selection with a code component is refused while one of them has a pending
change outside the selection, and the error names that change. No other
dependency between pending changes is checked.

This decision is expected to be revisited when Canvas can tell which pending
changes depend on each other. It could then offer to add what is missing.

### 7. A workspace with a parent or children publishes only as a whole

Core moves entities only between top-level workspaces without children. Canvas
creates no child workspaces, but core can.

### 8. A module can refuse a selection

A module that gates a publish through core's publish events sees the temporary
workspace, not the source workspace. Canvas therefore asks modules first,
through `hook_canvas_workspace_publish_selection_access()`, and any module can
refuse. The workspace API reports the answer, and the Canvas UI offers a
selection only where it is allowed.

### 9. A reviewed workspace allows a selection only when its workflow says so

[ADR 23](0023-workspace-review-and-scheduled-publishing-as-an-optional-sub-module.md)
reviews a workspace as a whole. A review workflow has a setting that allows a
selection, `allow_partial_publish`, which is off by default:

| Review workflow | Setting | Workspace state | Selection |
|---|---|---|---|
| None | - | - | Allowed |
| Set | Off | Any | Refused |
| Set | On | Not approved | Refused |
| Set | On | Approved | Allowed |

An approval covers every change in the workspace. The changes left behind are
still the ones that were reviewed, so the workspace stays approved and a
schedule stays in place. A later edit resets both, as ADR 23 describes. A
selection of everything that is pending is a publish of the workspace
(decision 2), so it uses up the approval and clears the schedule.

### 10. Rejected alternatives

1. Saving each selected change to Live without core's publisher. Core's publish
   events would not be dispatched, so the gates of other modules would be
   skipped.
2. Stopping core from publishing the changes that are not selected, from a
   subscriber to its publish events. Core decides which revisions it publishes
   before it dispatches the first event, and after a publish it stops tracking
   everything in the workspace.
3. Depending on the contrib modules `wse` or `workspace_config`. `wse` can move
   changes to another workspace, with the same core API, and `workspace_config`
   stages config for a whole workspace. Neither publishes a selection.

## Consequences

In order of importance, with the following markers:
- positives (`+`) vs negatives (`-`) vs status quo (`≃`)
- impact types: technical (`T`) vs operational (`O`) vs business (`B`)

1. `+B` One unfinished change no longer holds back the others (decisions 1
   and 5).
2. `-TO` When a PHP process stops halfway through a publish, part of it can be
   committed: core commits open transactions when PHP shuts down, also after a
   fatal error such as a memory or time limit. The selection can then be left in
   a temporary workspace that nobody can open (decisions 2 and 4). The
   `temporary_workspaces` data health check reports this
   ([ADR 17](0017-data-health-validation-check-based-coverage-with-environment-fingerprinted-incremental-results.md)).
3. `-T` A module that gates a publish must also implement the hook, or a
   selection passes its gate unseen (decision 8).
4. `-T` A subscriber that depends on the workspace ID sees the ID of a temporary
   workspace, which starts with `canvas_tmp_` (decision 2).
5. `-B` An editor can publish a change without another one it refers to, such as
   a page without the page it links to (decision 6).
6. `≃B` Publishing the whole workspace still publishes changes that the pending
   list does not show, such as one to a translation only. So does a selection,
   for the translations of a selected entity (decision 3).
7. `+T` Pending changes can be moved between two workspaces, which a later
   feature can build on (decision 2).
