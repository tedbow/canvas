import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import AppWrapper from '@tests/vitest/components/AppWrapper';

import { makeStore } from '@/app/store';
import PublishReview from '@/components/review/PublishReview';

import type React from 'react';
import type { UnpublishedChange } from '@/types/Review';

let conflictUxEnabled = true;

vi.mock('@/features/conflict/conflictUtils', () => ({
  isConflictUxEnabled: () => conflictUxEnabled,
}));

vi.mock('@/components/PermissionCheck', () => ({
  default: ({ children }: any) => <>{children}</>,
}));

const baseChange: UnpublishedChange = {
  pointer: 'canvas_page:1:en',
  label: 'Page 1',
  updated: 1_777_000_000,
  entity_type: 'canvas_page',
  data_hash: 'hash-1',
  entity_id: 1,
  langcode: 'en',
  owner: {
    name: 'Editor',
    avatar: null,
    id: 2,
    uri: '/user/2',
  },
};

const renderReview = (
  changes: UnpublishedChange[],
  overrides: Partial<React.ComponentProps<typeof PublishReview>> = {},
) => {
  const store = makeStore();
  const props = {
    changes,
    conflictCount: changes.filter((change) => change.hasConflict).length,
    errors: undefined,
    onOpenChangeCallback: vi.fn(),
    onPublishClick: vi.fn(),
    onDiscardClick: vi.fn(),
    onResolveConflict: vi.fn(),
    isViewChangeAvailable: (change: UnpublishedChange) =>
      change.entity_type === 'canvas_page' && !change.hasConflict,
    isPublishing: false,
    isDiscarding: false,
    isUpdating: false,
    ...overrides,
  };

  const result = render(
    <AppWrapper store={store} location="/" path="*">
      <PublishReview {...props} />
    </AppWrapper>,
  );

  return { ...result, props };
};

describe('PublishReview conflict UI', () => {
  beforeEach(() => {
    conflictUxEnabled = true;
  });

  it('flags conflicted rows and reports the conflict count', async () => {
    const user = userEvent.setup();
    renderReview([
      baseChange,
      {
        ...baseChange,
        pointer: 'canvas_page:2:en',
        label: 'Page 2',
        entity_id: 2,
        hasConflict: true,
      },
    ]);

    await user.click(screen.getByTestId('canvas-publish-review'));

    expect(screen.getByTestId('conflict-banner')).toHaveTextContent(
      '1 conflict to resolve',
    );
    expect(screen.getByTestId('change-conflict-icon')).toBeInTheDocument();
    expect(screen.getByText('0 of 2 changes selected')).toBeInTheDocument();
    // A conflicted change is not selectable, and "Select All" skips it.
    expect(screen.getByLabelText('Select change Page 2')).toBeDisabled();
    await user.click(screen.getByTestId('canvas-publish-review-select-all'));
    expect(screen.getByText('1 of 2 changes selected')).toBeInTheDocument();
    expect(
      screen.getByRole('button', { name: 'Publish 1 selected' }),
    ).toBeEnabled();
    // Publishing the whole workspace includes the conflicted change, so it is
    // blocked until the conflict is resolved.
    await user.click(
      screen.getByRole('button', { name: 'More publish options' }),
    );
    expect(
      await screen.findByRole('menuitem', { name: 'Publish all changes' }),
    ).toHaveAttribute('data-disabled');
  });

  it('auto-unselects a row that becomes conflicted', async () => {
    const user = userEvent.setup();
    const { props, rerender } = renderReview([baseChange]);

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(screen.getByLabelText('Select change Page 1'));
    expect(screen.getByText('1 of 1 changes selected')).toBeInTheDocument();

    const store = makeStore();
    rerender(
      <AppWrapper store={store} location="/" path="*">
        <PublishReview
          {...props}
          changes={[{ ...baseChange, hasConflict: true }]}
          conflictCount={1}
        />
      </AppWrapper>,
    );

    expect(screen.getByText('0 of 1 changes selected')).toBeInTheDocument();
    expect(screen.getByLabelText('Select change Page 1')).toBeDisabled();
    expect(
      screen.getByTestId('canvas-publish-review-select-all'),
    ).toBeDisabled();
    expect(
      screen.getByRole('button', { name: 'No items selected' }),
    ).toBeDisabled();
  });

  it('removes selected changes that disappear from the pending list', async () => {
    const user = userEvent.setup();
    const secondChange = {
      ...baseChange,
      pointer: 'canvas_page:2:en',
      label: 'Page 2',
      entity_id: 2,
    };
    const { props, rerender } = renderReview([baseChange, secondChange]);

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(screen.getByTestId('canvas-publish-review-select-all'));
    expect(screen.getByText('2 of 2 changes selected')).toBeInTheDocument();

    const store = makeStore();
    rerender(
      <AppWrapper store={store} location="/" path="*">
        <PublishReview {...props} changes={[baseChange]} conflictCount={0} />
      </AppWrapper>,
    );
    expect(screen.getByText('1 of 1 changes selected')).toBeInTheDocument();

    await user.click(
      screen.getByRole('button', { name: 'Publish 1 selected' }),
    );
    expect(props.onPublishClick).toHaveBeenCalledWith([baseChange]);
  });

  it('clears selected rows when the review is closed without publishing', async () => {
    const user = userEvent.setup();
    const { props } = renderReview([baseChange]);

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(screen.getByLabelText('Select change Page 1'));
    expect(screen.getByText('1 of 1 changes selected')).toBeInTheDocument();

    await user.click(screen.getByLabelText('Close'));
    await waitFor(() => {
      expect(
        screen.queryByTestId('canvas-publish-reviews-content'),
      ).not.toBeInTheDocument();
    });
    expect(props.onPublishClick).not.toHaveBeenCalled();

    await user.click(screen.getByTestId('canvas-publish-review'));
    expect(screen.getByText('0 of 1 changes selected')).toBeInTheDocument();
    expect(
      screen.getByRole('button', { name: 'No items selected' }),
    ).toBeDisabled();
  });

  it('publishes the latest pending change when a selected row updates', async () => {
    const user = userEvent.setup();
    const { props, rerender } = renderReview([baseChange]);

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(screen.getByLabelText('Select change Page 1'));

    const updatedChange = {
      ...baseChange,
      data_hash: 'hash-2',
      updated: 1_777_000_001,
    };
    const store = makeStore();
    rerender(
      <AppWrapper store={store} location="/" path="*">
        <PublishReview {...props} changes={[updatedChange]} />
      </AppWrapper>,
    );

    await user.click(
      screen.getByRole('button', { name: 'Publish 1 selected' }),
    );
    expect(props.onPublishClick).toHaveBeenCalledWith([updatedChange]);
  });

  it('publishes the whole workspace from the publish menu, whatever is selected', async () => {
    const user = userEvent.setup();
    const { props } = renderReview([
      baseChange,
      {
        ...baseChange,
        pointer: 'canvas_page:2:en',
        label: 'Page 2',
        entity_id: 2,
      },
    ]);

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(screen.getByLabelText('Select change Page 1'));
    await user.click(
      screen.getByRole('button', { name: 'More publish options' }),
    );
    await user.click(
      await screen.findByRole('menuitem', { name: 'Publish all changes' }),
    );

    // No selection: the request is for the whole workspace.
    expect(props.onPublishClick).toHaveBeenCalledTimes(1);
    expect(props.onPublishClick).toHaveBeenCalledWith();
  });

  it('resolves a conflicted row from its row menu', async () => {
    const user = userEvent.setup();
    const conflictedChange = {
      ...baseChange,
      pointer: 'canvas_page:2:en',
      label: 'Page 2',
      entity_id: 2,
      hasConflict: true,
    };
    const { props } = renderReview([baseChange, conflictedChange]);

    await user.click(screen.getByTestId('canvas-publish-review'));
    const [, conflictedRowMenu] = screen.getAllByRole('button', {
      name: 'More options',
    });
    await user.click(conflictedRowMenu);
    await user.click(
      await screen.findByRole('menuitem', { name: 'Resolve conflict' }),
    );

    expect(props.onResolveConflict).toHaveBeenCalledWith(conflictedChange);
    expect(props.onOpenChangeCallback).toHaveBeenLastCalledWith(false);
  });

  it('closes the review and resolves the first conflicted row from the banner', async () => {
    const user = userEvent.setup();
    const conflictedChange = {
      ...baseChange,
      pointer: 'canvas_page:2:en',
      label: 'Page 2',
      entity_id: 2,
      hasConflict: true,
    };
    const { props } = renderReview([baseChange, conflictedChange]);

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(
      screen.getByRole('button', { name: 'Resolve 1 conflict' }),
    );

    expect(props.onResolveConflict).toHaveBeenCalledWith(conflictedChange);
    expect(props.onOpenChangeCallback).toHaveBeenLastCalledWith(false);
    await waitFor(() => {
      expect(
        screen.queryByTestId('canvas-publish-reviews-content'),
      ).not.toBeInTheDocument();
    });
  });

  it('treats conflicted pending changes as normal rows when conflict UX is disabled', async () => {
    const user = userEvent.setup();
    conflictUxEnabled = false;
    renderReview([{ ...baseChange, hasConflict: true }]);

    await user.click(screen.getByTestId('canvas-publish-review'));

    expect(screen.queryByTestId('conflict-banner')).not.toBeInTheDocument();
    expect(
      screen.queryByTestId('change-conflict-icon'),
    ).not.toBeInTheDocument();
    expect(screen.getByText('0 of 1 changes selected')).toBeInTheDocument();
    await user.click(screen.getByLabelText('Select change Page 1'));
    expect(
      screen.getByRole('button', { name: 'Publish 1 selected' }),
    ).toBeEnabled();
  });

  it('reviews every reviewable change from the footer button', async () => {
    const user = userEvent.setup();
    const { props } = renderReview(
      [
        baseChange,
        {
          ...baseChange,
          pointer: 'canvas_page:2:en',
          label: 'Page 2',
          entity_id: 2,
        },
        {
          ...baseChange,
          pointer: 'canvas_page:3:en',
          label: 'Conflicted page',
          entity_id: 3,
          hasConflict: true,
        },
        {
          ...baseChange,
          pointer: 'js_component:hero:en',
          label: 'Hero',
          entity_type: 'js_component',
          entity_id: 'hero',
        },
      ],
      { onReviewAllChanges: vi.fn() },
    );

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(
      screen.getByRole('button', { name: 'Review all changes' }),
    );

    // Conflicted pages and non-page changes have no side-by-side review.
    expect(props.onReviewAllChanges).toHaveBeenCalledWith([
      baseChange,
      expect.objectContaining({ pointer: 'canvas_page:2:en' }),
    ]);
    expect(props.onOpenChangeCallback).toHaveBeenLastCalledWith(false);
  });

  it('disables the review button when no change can be reviewed', async () => {
    const user = userEvent.setup();
    renderReview([{ ...baseChange, hasConflict: true }], {
      onReviewAllChanges: vi.fn(),
    });

    await user.click(screen.getByTestId('canvas-publish-review'));

    expect(
      screen.getByRole('button', { name: 'Review all changes' }),
    ).toBeDisabled();
  });

  it('hides the side-by-side review action when conflict UX is disabled', async () => {
    const user = userEvent.setup();
    conflictUxEnabled = false;
    renderReview([baseChange], { onReviewAllChanges: vi.fn() });

    await user.click(screen.getByTestId('canvas-publish-review'));

    expect(
      screen.queryByRole('button', { name: 'Review all changes' }),
    ).not.toBeInTheDocument();
  });

  // A click on Publish snapshots the pointers being published, and the
  // "Published" flash shows once all of them have left the list. A refused publish (409)
  // drops the snapshot, so discarding the refused changes afterwards does not
  // read as a publish.
  it('does not flash "Published" after a refused publish once the changes are discarded', async () => {
    const user = userEvent.setup();
    const store = makeStore();
    const props = {
      errors: undefined as React.ComponentProps<typeof PublishReview>['errors'],
      onOpenChangeCallback: vi.fn(),
      onPublishClick: vi.fn(),
      onDiscardClick: vi.fn(),
      isPublishing: false,
      isDiscarding: false,
      isUpdating: false,
    };
    const tree = (
      changes: UnpublishedChange[],
      errors: React.ComponentProps<typeof PublishReview>['errors'],
    ) => (
      <AppWrapper store={store} location="/" path="*">
        <PublishReview {...props} changes={changes} errors={errors} />
      </AppWrapper>
    );
    const { rerender } = render(tree([baseChange], undefined));

    await user.click(screen.getByTestId('canvas-publish-review'));
    await user.click(screen.getByLabelText('Select change Page 1'));
    await user.click(
      screen.getByRole('button', { name: 'Publish 1 selected' }),
    );
    expect(props.onPublishClick).toHaveBeenCalledTimes(1);

    // The server refuses: the change stays pending and the error is shown.
    rerender(
      tree([baseChange], {
        errors: [
          {
            code: 11,
            detail: 'This change was edited after the review.',
            source: { pointer: baseChange.pointer },
            meta: { label: 'Page 1', entity_type: 'canvas_page', entity_id: 1 },
          },
        ],
      }),
    );
    expect(
      screen.queryByRole('button', { name: 'Published' }),
    ).not.toBeInTheDocument();

    // The editor discards the change: the list is empty and the errors clear.
    rerender(tree([], undefined));
    await waitFor(() => {
      expect(
        screen.getByRole('button', { name: 'No changes available' }),
      ).toBeInTheDocument();
    });
    expect(
      screen.queryByRole('button', { name: 'Published' }),
    ).not.toBeInTheDocument();
  });
});
