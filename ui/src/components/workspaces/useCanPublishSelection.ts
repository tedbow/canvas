import { canPublishSelection } from '@/components/workspaces/utils';
import { useGetWorkspacesQuery } from '@/services/workspacesApi';

// Whether a selection of the active workspace's pending changes can be
// published.
// @see canPublishSelection()
export const useCanPublishSelection = (): boolean => {
  const { data } = useGetWorkspacesQuery();
  return canPublishSelection(
    data?.data.find((workspace) => workspace.isActive),
  );
};
