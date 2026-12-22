<?php

declare(strict_types=1);

namespace Drupal\canvas\Workspace;

use Drupal\content_moderation\ContentModerationState;
use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\workspaces\WorkspaceTrackerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Finds the moderation state of the changes that are pending in a workspace.
 *
 * The content_moderation module refuses the publish of a workspace that tracks
 * a revision in a moderation state that does not create a default revision,
 * such as "Draft". It reports only how many there are. This reports which
 * entities they are, so that the others can be published without them.
 *
 * Does nothing when the content_moderation module is not installed.
 *
 * @internal
 *
 * @see \Drupal\content_moderation\EventSubscriber\WorkspaceSubscriber::onWorkspacePrePublish()
 * @see \Drupal\canvas\Workspace\CanvasWorkspacePublisher::publishReady()
 */
final class ModerationReadiness {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    // NULL while a 1.x site has not yet run canvas_update_11201().
    #[Autowire(service: 'workspaces.tracker')]
    private readonly ?WorkspaceTrackerInterface $workspaceTracker,
  ) {}

  /**
   * The moderation states of the moderated entities a workspace tracks.
   *
   * An entity blocks the publish when any translation of a revision the
   * workspace tracks is in a state that does not create a default revision,
   * as in the query of the content_moderation module.
   *
   * @param string $workspace_id
   *   The workspace that holds the pending changes.
   *
   * @return array<string, array<string, array{blocked: bool, states: array<string, array{id: string, label: string}>}>>
   *   Keyed by entity type ID, then by entity ID: whether the entity blocks
   *   the publish of the workspace, and its moderation state per langcode.
   *   Only has the entities that have a moderation state.
   */
  public function getStates(string $workspace_id): array {
    if ($this->workspaceTracker === NULL || !$this->moduleHandler->moduleExists('content_moderation')) {
      return [];
    }
    $tracked = $this->workspaceTracker->getTrackedEntities($workspace_id);
    $workflows = [];
    $moderated_entity_type_ids = [];
    foreach ($this->entityTypeManager->getStorage('workflow')->loadByProperties(['type' => 'content_moderation']) as $workflow) {
      /** @var \Drupal\workflows\WorkflowInterface $workflow */
      $type = $workflow->getTypePlugin();
      \assert($type instanceof ContentModerationInterface);
      $workflows[(string) $workflow->id()] = $type;
      $moderated_entity_type_ids += \array_flip($type->getEntityTypes());
    }
    $storage = $this->entityTypeManager->getStorage('content_moderation_state');
    \assert($storage instanceof RevisionableStorageInterface);

    $states = [];
    foreach (\array_intersect_key($tracked, $moderated_entity_type_ids) as $entity_type_id => $revision_ids) {
      $state_revision_ids = $storage->getQuery()
        ->allRevisions()
        ->accessCheck(FALSE)
        ->condition('content_entity_type_id', $entity_type_id)
        ->condition('content_entity_revision_id', \array_keys($revision_ids), 'IN')
        ->execute();
      // Oldest first, so the newest state of a langcode is the one kept.
      \ksort($state_revision_ids);
      foreach ($storage->loadMultipleRevisions(\array_keys($state_revision_ids)) as $state_revision) {
        \assert($state_revision instanceof ContentEntityInterface);
        $entity_id = (string) ($revision_ids[$state_revision->get('content_entity_revision_id')->value] ?? '');
        $type = $workflows[(string) $state_revision->get('workflow')->target_id] ?? NULL;
        if ($entity_id === '' || $type === NULL) {
          continue;
        }
        $states[$entity_type_id][$entity_id] ??= ['blocked' => FALSE, 'states' => []];
        foreach (\array_keys($state_revision->getTranslationLanguages()) as $langcode) {
          $state_id = (string) $state_revision->getTranslation($langcode)->get('moderation_state')->value;
          $state = $type->hasState($state_id) ? $type->getState($state_id) : NULL;
          if (!$state instanceof ContentModerationState) {
            continue;
          }
          $states[$entity_type_id][$entity_id]['states'][$langcode] = [
            'id' => $state_id,
            'label' => (string) $state->label(),
          ];
          if (!$state->isDefaultRevisionState()) {
            $states[$entity_type_id][$entity_id]['blocked'] = TRUE;
          }
        }
      }
    }
    return $states;
  }

  /**
   * The entities that block the publish of a workspace.
   *
   * @param string $workspace_id
   *   The workspace that holds the pending changes.
   *
   * @return array<string, array<string, string>>
   *   The entity IDs, keyed by entity type ID and then by entity ID.
   */
  public function getBlockedEntityIds(string $workspace_id): array {
    $blocked = [];
    foreach ($this->getStates($workspace_id) as $entity_type_id => $entities) {
      foreach ($entities as $entity_id => $entity) {
        if ($entity['blocked']) {
          $blocked[$entity_type_id][(string) $entity_id] = (string) $entity_id;
        }
      }
    }
    return $blocked;
  }

}
