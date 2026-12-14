<?php

declare(strict_types=1);

namespace Drupal\canvas_e2e_support\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\workspaces\Entity\Workspace;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Creates a workspace with a parent, which the Canvas workspace API cannot.
 *
 * Canvas workspaces are always top-level; a child workspace stands in for one
 * made through core's workspace API, to test how Canvas treats a workspace
 * that has children.
 */
class ChildWorkspaceController extends ControllerBase {

  /**
   * Creates a child workspace and returns its ID.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, with `id`, `label` and `parent` in its JSON body.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The new workspace's ID.
   */
  public static function createChildWorkspace(Request $request): JsonResponse {
    $values = \json_decode($request->getContent(), TRUE);
    \assert(\is_array($values));
    $workspace = Workspace::create([
      'id' => $values['id'],
      'label' => $values['label'],
      'parent' => $values['parent'],
    ]);
    $workspace->save();
    return new JsonResponse(['id' => $workspace->id()]);
  }

}
