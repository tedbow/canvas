import { format } from 'date-fns';

import { getCanvasSettings } from '@/utils/drupal-globals';

import type { Workspace } from '@/types/Workspaces';

// Whether canvas_workflows is installed, which adds review state and
// scheduled publishing to workspaces.
export const isWorkspaceWorkflowsEnabled = (): boolean =>
  getCanvasSettings()?.workflowsExtensionAvailable === true;

// Whether a selection of the workspace's pending changes can be published,
// not only the whole workspace. The server decides per workspace: one under
// review publishes as a whole unless its workflow allows a selection and it
// is approved. Without workspace data, only a site with the workflows module
// can have a review to protect.
export const canPublishSelection = (workspace?: Workspace | null): boolean =>
  workspace?.access?.publishSelection ?? !isWorkspaceWorkflowsEnabled();

// Formats a Unix timestamp (seconds) for scheduled publish labels.
export const formatScheduledDate = (timestamp: number) =>
  format(new Date(timestamp * 1000), 'MMM d, yyyy h:mm a');
