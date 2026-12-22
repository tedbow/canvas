<?php

declare(strict_types=1);

namespace Drupal\canvas\Workspace;

use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\canvas\AutoSave\Workspace\WorkspaceAutoSave;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\workspaces\WorkspaceAccessException;
use Drupal\workspaces\WorkspaceInterface;
use Drupal\workspaces\WorkspaceManagerInterface;
use Drupal\workspaces\WorkspacePublishException;
use Drupal\workspaces\WorkspaceRepositoryInterface;
use Drupal\workspaces\WorkspaceTrackerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Publishes a workspace through core workspace publish, atomically.
 *
 * Either the whole workspace, a selection of its pending changes, or the
 * pending changes that are ready.
 *
 * Core's transaction only covers promoting revisions. This wraps the whole
 * publish, including the pre-publish subscribers that apply staged config,
 * so a failed promotion rolls everything back. The pre-publish subscriber
 * saves the config fallback drafts only while ::isActiveTransaction() is
 * TRUE, and refuses any other publish of a workspace that holds them.
 *
 * @internal
 *
 * @see \Drupal\canvas\EventSubscriber\AutoSave\AutoSaveWorkspacePublishSubscriber
 * @see \Drupal\workspaces\WorkspacePublisher::publish()
 */
final class CanvasWorkspacePublisher {

  use OptionalWorkspaceManagerTrait;

  /**
   * Whether a publish is running, with its transaction open.
   */
  private bool $transactionActive = FALSE;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AutoSaveManager $autoSaveManager,
    private readonly AccountInterface $currentUser,
    private readonly WorkspaceAutoSave $workspaceAutoSave,
    // NULL while a 1.x site has not yet run canvas_update_11201().
    #[Autowire(service: 'workspaces.manager')]
    private readonly ?WorkspaceManagerInterface $workspaceManager,
    // NULL while a 1.x site has not yet run canvas_update_11201().
    #[Autowire(service: 'workspaces.tracker')]
    private readonly ?WorkspaceTrackerInterface $workspaceTracker,
    #[Autowire(service: 'entity.memory_cache')]
    private readonly MemoryCacheInterface $entityMemoryCache,
    private readonly ModuleHandlerInterface $moduleHandler,
    // NULL while a 1.x site has not yet run canvas_update_11201().
    #[Autowire(service: 'workspaces.repository')]
    private readonly ?WorkspaceRepositoryInterface $workspaceRepository,
    private readonly ModerationReadiness $moderationReadiness,
  ) {}

  /**
   * Publishes a workspace.
   *
   * Checks the current user's `publish` access to the workspace, the one
   * access rule for every publish surface. Its contents are validated by the
   * pre-publish subscriber. To publish as another account, such as from
   * Drush, switch to it first with
   * \Drupal\Core\Session\AccountSwitcherInterface.
   *
   * @param string $workspace_id
   *   The workspace to publish.
   *
   * @return int
   *   The number of pending changes published.
   *
   * @throws \Drupal\workspaces\WorkspaceAccessException
   *   When the current user may not publish the workspace.
   * @throws \Drupal\canvas\Exception\Workspace\WorkspacePublishValidationException
   *   When a tracked item fails validation.
   * @throws \Drupal\workspaces\WorkspacePublishException
   *   When core or a pre-publish subscriber refuses the publish.
   * @throws \Exception
   *   Anything thrown by the entity saves and hooks publishing runs.
   *
   * @see \Drupal\canvas\EventSubscriber\AutoSave\AutoSaveWorkspacePublishSubscriber::onPrePublish()
   * @see \Drupal\canvas\EventSubscriber\AutoSave\AutoSaveWorkspacePublishSubscriber::validateStagedConfigTranslations()
   */
  public function publish(string $workspace_id): int {
    $workspace = $this->loadPublishableWorkspace($workspace_id);
    // Publish access is checked above, not by view access to the workspace: a
    // publisher need not be in Main.
    return $this->runInTransaction($workspace_id, fn (): int => $this->workspaceAutoSave->executeInWorkspaceUnchecked($workspace_id, function () use ($workspace): int {
      // @todo Workspaces MR 22: count what the pending list shows once it decides how translations are listed; this counts every row, including non-default translations the list hides. https://git.drupalcode.org/project/canvas/-/work_items/3592309
      $count = \count($this->autoSaveManager->getAllAutoSaveList(with_entities: FALSE, with_conflicts: FALSE));
      $workspace->publish();
      return $count;
    }));
  }

  /**
   * Publishes a selection of the pending changes of a workspace.
   *
   * Core publishes a workspace whole. The selection is moved to a temporary
   * workspace, which is published as a whole and deleted, in one database
   * transaction. Every publish subscriber then sees a workspace that holds
   * exactly the selection: only the selected changes are validated, promoted
   * and cleaned up, and the other pending changes stay in their workspace. A
   * failure rolls everything back, the move included. A selection of
   * everything that is pending publishes the workspace itself.
   *
   * Core commits open transactions when PHP shuts down, also after a fatal
   * error or an exit, so a process that stops midway can leave the selection
   * in the temporary workspace. The `temporary_workspaces` health check
   * reports that.
   *
   * Access is checked as in ::publish(), on the workspace the selection is
   * in. No user has access to the temporary workspace. Publish subscribers
   * that gate a publish see the temporary workspace, not the one the
   * selection is in, so a module that gates a workspace as a whole refuses
   * the selection through ::publishSelectionAccess().
   *
   * @param string $workspace_id
   *   The workspace that holds the pending changes.
   * @param list<string> $auto_save_keys
   *   The auto-save keys of the pending changes to publish, as the pending
   *   list of the workspace keys them. A content entity publishes with every
   *   translation, and a config entity with its staged translations.
   *
   * @return int
   *   The number of selected pending changes published.
   *
   * @throws \Drupal\workspaces\WorkspaceAccessException
   *   When the current user may not publish the workspace.
   * @throws \InvalidArgumentException
   *   When a key is not a pending change of the workspace.
   * @throws \Drupal\canvas\Exception\Workspace\WorkspacePublishValidationException
   *   When a selected item fails validation. Its violations name the item by
   *   the auto-save key it has in the temporary workspace.
   * @throws \Drupal\workspaces\WorkspacePublishException
   *   When a module refuses the publish of a selection of this workspace, or
   *   core or a pre-publish subscriber refuses the publish.
   * @throws \Exception
   *   Anything thrown by the entity saves and hooks publishing runs.
   *
   * @see ::publishSelectionAccess()
   * @see \Drupal\canvas\Workspace\CanvasTempWorkspaceProvider
   * @see \Drupal\Core\Database\Database::commitAllOnShutdown()
   * @see \Drupal\canvas\Health\HealthCheck::TemporaryWorkspaces
   * @see \Drupal\canvas\AutoSave\Workspace\WorkspaceAutoSave::moveDrafts()
   * @see ::toSourceAutoSaveKey()
   */
  public function publishSelected(string $workspace_id, array $auto_save_keys): int {
    $workspace = $this->loadPublishableWorkspace($workspace_id);
    $selection_access = $this->publishSelectionAccess($workspace);
    if (!$selection_access->isAllowed()) {
      $reason = $selection_access instanceof AccessResultReasonInterface ? $selection_access->getReason() : '';
      throw new WorkspacePublishException($reason !== '' ? $reason : \sprintf('A selection of the pending changes of the "%s" workspace cannot be published.', (string) $workspace->label()));
    }
    // Nothing would stay behind: publish the workspace itself, so subscribers
    // to the publish events treat it as published.
    if ($this->workspaceAutoSave->isWholeWorkspace($workspace_id, $auto_save_keys)) {
      $this->publish($workspace_id);
      return \count($auto_save_keys);
    }
    $storage = $this->entityTypeManager->getStorage('workspace');
    $temporary_id = CanvasTempWorkspaceProvider::WORKSPACE_ID_PREFIX . \bin2hex(\random_bytes(8));
    try {
      return $this->runInTransaction($workspace_id, function () use ($workspace, $storage, $temporary_id, $auto_save_keys): int {
        $temporary = $storage->create([
          'id' => $temporary_id,
          'label' => \sprintf('Selection of %s', $workspace->label()),
          'provider' => CanvasTempWorkspaceProvider::ID,
        ]);
        \assert($temporary instanceof WorkspaceInterface);
        $temporary->save();
        $this->workspaceAutoSave->moveDrafts((string) $workspace->id(), $temporary_id, $auto_save_keys);
        $this->workspaceAutoSave->executeInWorkspaceUnchecked($temporary_id, static fn () => $temporary->publish());
        $storage->delete([$temporary]);
        return \count($auto_save_keys);
      });
    }
    catch (\Throwable $e) {
      // The rollback removed the temporary workspace and undid the move in
      // the database. Nothing in memory may still name it.
      $this->entityMemoryCache->deleteAll();
      $this->workspaceRepository?->resetCache();
      // Core's tracker keeps what each workspace tracks for the rest of the
      // process; deleting resets that, and the workspace tracks nothing now.
      $this->workspaceTracker?->deleteTrackedEntities($temporary_id);
      throw $e;
    }
  }

  /**
   * Publishes the pending changes of a workspace that are ready.
   *
   * A pending change is not ready when its moderation state does not create
   * a default revision, such as "Draft": the content_moderation module then
   * refuses the publish of the whole workspace. The changes that are ready
   * publish as a selection, and the others stay pending in the workspace.
   *
   * Publishes the workspace as a whole when every change is ready. Does the
   * same when a selection of the workspace may not be published, so the
   * publish is then refused while a change is not ready.
   *
   * @param string $workspace_id
   *   The workspace to publish.
   *
   * @return int
   *   The number of pending changes published.
   *
   * @throws \Drupal\workspaces\WorkspaceAccessException
   *   When the current user may not publish the workspace.
   * @throws \Drupal\canvas\Exception\Workspace\WorkspacePublishValidationException
   *   When a published item fails validation.
   * @throws \Drupal\workspaces\WorkspacePublishException
   *   When no pending change is ready, or core or a pre-publish subscriber
   *   refuses the publish.
   * @throws \Exception
   *   Anything thrown by the entity saves and hooks publishing runs.
   *
   * @see \Drupal\canvas\Workspace\ModerationReadiness
   * @see ::publish()
   * @see ::publishSelected()
   */
  public function publishReady(string $workspace_id): int {
    $workspace = $this->loadPublishableWorkspace($workspace_id);
    $blocked = $this->moderationReadiness->getBlockedEntityIds($workspace_id);
    if ($blocked === [] || !$this->publishSelectionAccess($workspace)->isAllowed()) {
      return $this->publish($workspace_id);
    }
    // The list is of the active workspace, and a publisher need not be in it.
    $list = $this->workspaceAutoSave->executeInWorkspaceUnchecked($workspace_id, fn (): array => $this->autoSaveManager->getAllAutoSaveList(with_entities: FALSE, with_conflicts: FALSE));
    $ready_keys = \array_keys(\array_filter($list, static fn (array $entry): bool => !isset($blocked[$entry['entity_type']][(string) $entry['entity_id']])));
    if ($ready_keys === []) {
      throw new WorkspacePublishException(\sprintf('The "%s" workspace cannot be published because every pending change is in an unpublished moderation state.', (string) $workspace->label()));
    }
    return $this->publishSelected($workspace_id, $ready_keys);
  }

  /**
   * Whether a selection of a workspace's pending changes may be published.
   *
   * Allowed when the current user may publish the workspace, it has no parent
   * or child workspace, and no module forbids it. Core moves changes only
   * between top-level workspaces without children. A module forbids it for a
   * workspace it gates as a whole, such as one under review.
   *
   * @param \Drupal\workspaces\WorkspaceInterface $workspace
   *   The workspace that holds the pending changes.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result. A forbidden result carries its reason.
   *
   * @see hook_canvas_workspace_publish_selection_access()
   * @see \Drupal\workspaces\WorkspaceTrackerInterface::moveTrackedEntities()
   */
  public function publishSelectionAccess(WorkspaceInterface $workspace): AccessResultInterface {
    $access = $workspace->access('publish', $this->currentUser, TRUE);
    if (!$access->isAllowed()) {
      return $access;
    }
    $tree_item = $this->workspaceRepository?->loadTree()[$workspace->id()] ?? ['depth' => 0, 'descendants' => []];
    $access = $access->orIf(AccessResult::forbiddenIf(
      $tree_item['depth'] !== 0 || $tree_item['descendants'] !== [],
      \sprintf('The "%s" workspace has a parent or child workspace, so its changes can only be published as a whole.', (string) $workspace->label()),
    )->addCacheTags($workspace->getEntityType()->getListCacheTags()));
    $module_accesses = $this->moduleHandler->invokeAll('canvas_workspace_publish_selection_access', [
      $workspace,
      $this->currentUser,
    ]);
    foreach ($module_accesses as $module_access) {
      \assert($module_access instanceof AccessResultInterface);
      $access = $access->orIf($module_access);
    }
    return $access;
  }

  /**
   * The auto-save key a pending change had before a selective publish.
   *
   * A selective publish validates the selection in a temporary workspace, so
   * a violation it reports names that workspace in its property path.
   *
   * @param string $auto_save_key
   *   An auto-save key, or any string that starts with one.
   * @param string $workspace_id
   *   The workspace the selection was in.
   *
   * @return string
   *   The key in that workspace, or the unchanged string when it does not
   *   name a temporary workspace.
   *
   * @see ::publishSelected()
   */
  public static function toSourceAutoSaveKey(string $auto_save_key, string $workspace_id): string {
    return (string) \preg_replace('/\b' . \preg_quote(CanvasTempWorkspaceProvider::WORKSPACE_ID_PREFIX, '/') . '[0-9a-f]+:/', $workspace_id . ':', $auto_save_key);
  }

  /**
   * Loads a workspace the current user may publish.
   *
   * @throws \Drupal\workspaces\WorkspaceAccessException
   */
  private function loadPublishableWorkspace(string $workspace_id): WorkspaceInterface {
    $workspace = $this->entityTypeManager->getStorage('workspace')->load($workspace_id);
    \assert($workspace instanceof WorkspaceInterface);
    if (!$workspace->access('publish', $this->currentUser)) {
      throw new WorkspaceAccessException(\sprintf('You do not have permission to publish the "%s" workspace.', $workspace_id));
    }
    return $workspace;
  }

  /**
   * Runs a publish in one database transaction.
   *
   * @param string $workspace_id
   *   The workspace the publish is for.
   * @param callable(): int $publish
   *   Publishes and returns the number of pending changes published.
   */
  private function runInTransaction(string $workspace_id, callable $publish): int {
    $wm = $this->workspaceManager();
    $previous_workspace = $wm->getActiveWorkspace();
    $transaction = $this->database->startTransaction();
    $this->transactionActive = TRUE;
    try {
      $published_count = $publish();
      $transaction->commitOrRelease();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      // Core only switches back after the callback returns, so a refused
      // publish from Live or another workspace would leave the published
      // workspace active.
      // @see \Drupal\workspaces\WorkspaceManager::executeInWorkspace()
      if ($wm->getActiveWorkspace()?->id() !== $previous_workspace?->id()) {
        $previous_workspace === NULL ? $wm->switchToLive() : $wm->setActiveWorkspace($previous_workspace);
      }
      throw $e;
    }
    finally {
      $this->transactionActive = FALSE;
    }
    return $published_count;
  }

  /**
   * Whether a publish is running inside this publisher's transaction.
   *
   * Core dispatches WorkspacePrePublishEvent before it opens its own
   * transaction, so a subscriber that writes there is rolled back only when
   * this is TRUE.
   *
   * @see \Drupal\canvas\EventSubscriber\AutoSave\AutoSaveWorkspacePublishSubscriber::onPrePublish()
   */
  public function isActiveTransaction(): bool {
    return $this->transactionActive;
  }

}
