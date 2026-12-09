<?php

declare(strict_types=1);

namespace Drupal\canvas\Workspace;

use Drupal\canvas\AutoSave\Workspace\WorkspaceAutoSave;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\workspaces\Provider\WorkspaceProviderBase;
use Drupal\workspaces\WorkspaceInformationInterface;
use Drupal\workspaces\WorkspaceInterface;
use Drupal\workspaces\WorkspaceManagerInterface;
use Drupal\workspaces\WorkspaceTrackerInterface;

/**
 * The workspace provider of the temporary workspace of a selective publish.
 *
 * Core publishes a workspace whole. To publish a selection of a workspace's
 * drafts, Canvas moves them to a temporary workspace, publishes that
 * workspace and deletes it, all in one database transaction.
 *
 * The temporary workspace is bookkeeping, not a place to work in:
 * - Core lists only workspaces of its default provider on the workspace
 *   listing page, in the parent selector and in the switcher form, and the
 *   Canvas workspace API lists only the workspaces Canvas manages. The
 *   temporary workspace appears in none of them.
 * - `view` is allowed only during the publisher's own switch into it, so no
 *   request can negotiate or activate it.
 * - Every other operation is forbidden for every account. The publisher
 *   checks publish access on the workspace the selection comes from.
 *
 * Registered only when the Workspaces module is installed.
 *
 * @see \Drupal\canvas\Workspace\CanvasWorkspacePublisher::publishSelected()
 * @see \Drupal\canvas\AutoSave\Workspace\WorkspaceAutoSave::executeInWorkspaceUnchecked()
 * @see \Drupal\canvas\CanvasServiceProvider::register()
 * @see \Drupal\canvas\Controller\ApiWorkspaceController::isCanvasManaged()
 * @see \Drupal\workspaces\WorkspaceListBuilder::getEntityListQuery()
 */
final class CanvasTempWorkspaceProvider extends WorkspaceProviderBase {

  public const string ID = 'canvas_temp';

  /**
   * The prefix of every temporary workspace ID.
   */
  public const string WORKSPACE_ID_PREFIX = 'canvas_tmp_';

  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    WorkspaceManagerInterface $workspaceManager,
    WorkspaceTrackerInterface $workspaceTracker,
    WorkspaceInformationInterface $workspaceInfo,
    private readonly WorkspaceAutoSave $workspaceAutoSave,
  ) {
    parent::__construct($entityTypeManager, $workspaceManager, $workspaceTracker, $workspaceInfo);
  }

  /**
   * {@inheritdoc}
   */
  public static function getId(): string {
    return self::ID;
  }

  /**
   * {@inheritdoc}
   */
  public function checkAccess(WorkspaceInterface $workspace, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation === 'view' && $this->workspaceAutoSave->isUncheckedSwitchInto((string) $workspace->id())) {
      return AccessResult::allowed()->setCacheMaxAge(0);
    }
    return AccessResult::forbidden('A temporary workspace of a selective publish is not available to users.')->setCacheMaxAge(0);
  }

}
