<?php

declare(strict_types=1);

namespace Drupal\canvas\AutoSave\Workspace;

use Drupal\canvas\Exception\Workspace\WorkspaceConflictException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\workspaces\WorkspaceManagerInterface;

/**
 * Identifies the default workspace backing Canvas auto-saves.
 *
 * The fallback when no workspace is active. Created at install, undeletable.
 */
final class AutoSaveWorkspace {

  public const string ID = 'canvas_default';

  /**
   * The label people see. Code and docs call this workspace "Main".
   */
  public const string LABEL = 'Canvas drafts';

  /**
   * The workspace staging reads and writes resolve against.
   *
   * The active workspace, or `canvas_default` (self::ID) when none is
   * negotiated.
   */
  public static function stagingId(WorkspaceManagerInterface $workspaceManager): string {
    $active = $workspaceManager->getActiveWorkspace();
    return $active === NULL ? self::ID : (string) $active->id();
  }

  /**
   * Checks that the workspace a request names is the staging workspace.
   *
   * @throws \Drupal\canvas\Exception\Workspace\WorkspaceConflictException
   *   When it isn't: the named workspace no longer exists, or isn't active.
   */
  public static function checkNamedWorkspace(string $named_id, string $staging_id, EntityStorageInterface $workspace_storage): void {
    if ($named_id !== $staging_id) {
      throw $workspace_storage->load($named_id) === NULL
        ? WorkspaceConflictException::noLongerExists($named_id)
        : WorkspaceConflictException::notActive($named_id, $staging_id);
    }
  }

}
