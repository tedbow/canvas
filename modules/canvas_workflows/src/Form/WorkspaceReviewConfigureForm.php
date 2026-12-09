<?php

declare(strict_types=1);

namespace Drupal\canvas_workflows\Form;

use Drupal\canvas_workflows\Plugin\WorkflowType\WorkspaceReviewWorkflowType;
use Drupal\Core\Form\FormStateInterface;
use Drupal\workflows\Plugin\WorkflowTypeConfigureFormBase;

/**
 * Workflow-wide settings for the Canvas workspace review workflow type.
 *
 * @see \Drupal\canvas_workflows\Plugin\WorkflowType\WorkspaceReviewWorkflowType
 */
final class WorkspaceReviewConfigureForm extends WorkflowTypeConfigureFormBase {

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    \assert($this->workflowType instanceof WorkspaceReviewWorkflowType);
    $form['allow_partial_publish'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow publishing a selection of changes'),
      '#description' => $this->t('An approved workspace can then publish some of its changes in Canvas and keep the others, which stay approved. Without this, a workspace is always published as a whole.'),
      '#default_value' => $this->workflowType->allowsPartialPublish(),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    \assert($this->workflowType instanceof WorkspaceReviewWorkflowType);
    $configuration = $this->workflowType->getConfiguration();
    $configuration['allow_partial_publish'] = (bool) $form_state->getValue('allow_partial_publish');
    $this->workflowType->setConfiguration($configuration);
  }

}
