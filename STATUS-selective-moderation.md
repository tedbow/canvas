# Status: publish the ready changes, hold back moderated drafts

Written 2026-12-22. Branch `3592519-selective-moderation`. This is an experiment on top of the selective publishing MR (https://git.drupalcode.org/project/canvas/-/merge_requests/2282, work item https://git.drupalcode.org/project/canvas/-/work_items/3592519). It is not part of that MR.

## What the experiment does

`content_moderation` refuses to publish a workspace when any tracked revision is in a state that is not a default-revision state, such as Draft. This branch publishes the changes that are ready and leaves those drafts pending, through the temporary workspace of ADR 27.

- **Changes dialog:** each moderated change shows its moderation state. A change in a blocking state has no checkbox and cannot be selected.
- **"Publish ready now":** replaces "Publish all changes" in the "More publish options" menu while a change is blocked. It sends a selection of the unblocked changes.
- **Scheduled publish:** cron calls `CanvasWorkspacePublisher::publishReady()`. It publishes the ready changes, leaves the drafts pending and clears the schedule. When every change is blocked, the schedule is cancelled with an error.
- **Workflows without `allow_partial_publish`:** the publish stays all-or-nothing and fails on a draft. This applies to the button and to cron.
- **Pending list:** a moderated entity created in the workspace as a draft has one revision, which is also the Live revision. It was not listed, but it blocked the publish. It is now listed.

## Where the code is

- `src/Workspace/ModerationReadiness.php`: new service. Reports the moderation state per tracked entity and langcode, and whether it blocks the publish.
- `src/Workspace/CanvasWorkspacePublisher.php`: `publishReady()`.
- `src/Controller/ApiAutoSaveController.php` and `openapi.yml`: `publish_blocked` and `moderation_state` on a pending change.
- `src/AutoSave/Workspace/WorkspaceAutoSave.php`: the pending list change, in `appendWorkspaceTrackedEntities()`.
- `modules/canvas_workflows/src/WorkspaceScheduledPublish.php`: cron uses `publishReady()` and clears the schedule after a partial publish.
- `ui/src/components/review/` and `ui/src/features/review/`: the dialog, the rows and the review page.

## What was checked

The commit message of `480ea8983` says "not linted, not tested". That is out of date. These ran on 2026-12-18 on the same code, before it was committed:

- `composer run lint` and `composer run fix`: clean.
- `npm run fix`, then `npm run lint`: 0 errors.
- `tests/src/Kernel/AutoSave/WorkspaceAutoSaveStagingTest.php`, whole class, after the pending list change: 84 tests pass.
- `modules/canvas_workflows/tests/src/Kernel/WorkspaceReviewTest.php --filter testScheduledPublish`: pass.
- `tests/src/Kernel/ApiAutoSaveControllerTest.php --filter 'testPublishModeratedEntity|testGet|testPost'`: pass.
- UI unit tests in `ui/src/components/review` and `ui/src/features/review`: 79 tests pass.

Not checked:

- `ApiAutoSaveControllerTest` and `WorkspaceReviewTest` were not rerun after the pending list change.
- Nothing was verified in a browser. No Playwright or Cypress test covers it.
- The branch is based on the old MR head `2f2476a04`. It does not have the later merge of `1.x-workspaces` into the MR branch.

## Open points

- **Label placement:** "Publish ready now" is a menu item. The main button still says "Publish N selected". Undecided whether the label belongs on the main button.
- **Translations:** a blocked translation blocks the whole entity, as in core. A row shows the state of its own language, so a row can show "Published" and still have no checkbox.
- **Moderation change after scheduling:** any staged write cancels the schedule. Not confirmed: whether a Canvas save that changes only `moderation_state` counts as a staged write. Set aside for the experiment.
- **Unmoderated entities:** an unmoderated entity created unpublished in a workspace through a Drupal form is tracked but not listed. Left alone.
- **Review page:** the "Cannot be published: <state>" text has no test.
- **Cost:** the pending list runs one extra query per moderated entity type when `content_moderation` is installed.
- **Other publish surfaces:** Drush and core's Workspaces UI still publish the whole workspace and stay blocked by a draft. Accepted for the experiment.
- **Docs:** ADR 27 decisions 1 and 9 are affected. No ADR text was changed.

## To try it locally

1. Install `content_moderation` and add a workflow to a node type. States: Draft blocks, Published and Archived do not.
2. Build the UI (`npm run build`) and rebuild the Drupal cache.
3. In a workspace, create one node as Draft and one as Published, then open the changes dialog.
