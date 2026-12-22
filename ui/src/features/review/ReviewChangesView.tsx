import {
  ArrowLeftIcon,
  ArrowRightIcon,
  CheckCircledIcon,
  Cross2Icon,
} from '@radix-ui/react-icons';
import {
  Badge,
  Button,
  Flex,
  IconButton,
  Spinner,
  Switch,
  Text,
} from '@radix-ui/themes';

import { useCanPublishSelection } from '@/components/workspaces/useCanPublishSelection';

import type { ReactNode } from 'react';
import type { PageVersionSelection } from '@/features/versionComparison/PageVersionComparisonView';

import styles from '@/features/versionComparison/VersionComparisonPage.module.css';

const REVIEW_COMPLETE_LABEL = 'All changes reviewed';

// Publishing sends the changes kept for publishing. A workspace that is
// reviewed as a whole is published as a whole.
const getPublishLabel = (selectionAllowed: boolean): string =>
  selectionAllowed ? 'Publish selected changes' : 'Publish all changes';

export interface ReviewChangesViewProps {
  label: string;
  comparison: ReactNode;
  onClose: () => void;
  onNavigateToCanvas: () => void;
  onNavigateToReview: () => void;
  reviewIndex: number;
  reviewTotal: number;
  selectedVersion: PageVersionSelection;
  isSelectedForPublishing: boolean;
  // The label of the moderation state that keeps the change from being
  // published. The change then cannot be selected for publishing.
  publishBlockedState?: string;
  isApplyingSelection: boolean;
  canPublish: boolean;
  canPrevious: boolean;
  onSelectedForPublishingChange: (checked: boolean) => void;
  onPrevious: () => void;
  onNext: () => void;
  onApplyVersionSelection: () => void;
}

export const ReviewChangesView = ({
  label,
  comparison,
  onClose,
  onNavigateToCanvas,
  onNavigateToReview,
  reviewIndex,
  reviewTotal,
  selectedVersion,
  isSelectedForPublishing,
  publishBlockedState,
  isApplyingSelection,
  canPublish,
  canPrevious,
  onSelectedForPublishingChange,
  onPrevious,
  onNext,
  onApplyVersionSelection,
}: ReviewChangesViewProps) => (
  <div className={styles.page} data-testid="review-changes-page">
    <ReviewHeader
      label={label}
      onClose={onClose}
      onNavigateToCanvas={onNavigateToCanvas}
      onNavigateToReview={onNavigateToReview}
    />
    <div className={styles.content}>{comparison}</div>
    <ReviewFooter
      reviewIndex={reviewIndex}
      reviewTotal={reviewTotal}
      selectedVersion={selectedVersion}
      isSelectedForPublishing={isSelectedForPublishing}
      publishBlockedState={publishBlockedState}
      isApplyingSelection={isApplyingSelection}
      canPublish={canPublish}
      onSelectedForPublishingChange={onSelectedForPublishingChange}
      onPrevious={onPrevious}
      onNext={onNext}
      onApplyVersionSelection={onApplyVersionSelection}
      canPrevious={canPrevious}
    />
  </div>
);

export const ReviewLoadingState = ({
  onClose,
  onNavigateToCanvas = onClose,
  onNavigateToReview = onClose,
}: {
  onClose: () => void;
  onNavigateToCanvas?: () => void;
  onNavigateToReview?: () => void;
}) => (
  <div className={styles.page} data-testid="review-changes-page">
    <ReviewHeader
      label="Loading"
      onClose={onClose}
      onNavigateToCanvas={onNavigateToCanvas}
      onNavigateToReview={onNavigateToReview}
    />
    <Flex align="center" justify="center" className={styles.emptyState}>
      <Spinner />
    </Flex>
  </div>
);

const ReviewHeader = ({
  label,
  onClose,
  onNavigateToCanvas,
  onNavigateToReview,
}: {
  label: string;
  onClose: () => void;
  onNavigateToCanvas: () => void;
  onNavigateToReview: () => void;
}) => (
  <div className={styles.header}>
    <Flex align="center" gap="1" minWidth="0">
      <button
        type="button"
        className={styles.breadcrumbLink}
        onClick={onNavigateToCanvas}
      >
        Canvas
      </button>
      <Text size="1" color="gray">
        /
      </Text>
      <button
        type="button"
        className={styles.breadcrumbLink}
        onClick={onNavigateToReview}
      >
        Review
      </button>
      <Text size="1" color="gray">
        /
      </Text>
      <Text size="1" className={styles.breadcrumbLabel}>
        {label}
      </Text>
      {label !== REVIEW_COMPLETE_LABEL && (
        <Badge color="gray" variant="soft" radius="small">
          Page
        </Badge>
      )}
    </Flex>
    <IconButton
      variant="ghost"
      color="gray"
      highContrast
      aria-label="Close"
      onClick={onClose}
    >
      <Cross2Icon />
    </IconButton>
  </div>
);

const ReviewFooter = ({
  reviewIndex,
  reviewTotal,
  selectedVersion,
  isSelectedForPublishing,
  publishBlockedState,
  isApplyingSelection,
  canPublish,
  canPrevious,
  onSelectedForPublishingChange,
  onPrevious,
  onNext,
  onApplyVersionSelection,
}: {
  reviewIndex: number;
  reviewTotal: number;
  selectedVersion: PageVersionSelection;
  isSelectedForPublishing: boolean;
  publishBlockedState?: string;
  isApplyingSelection: boolean;
  canPublish: boolean;
  canPrevious: boolean;
  onSelectedForPublishingChange: (checked: boolean) => void;
  onPrevious: () => void;
  onNext: () => void;
  onApplyVersionSelection: () => void;
}) => {
  const selectionAllowed = useCanPublishSelection();
  const actionText =
    selectedVersion === 'published'
      ? 'Discard changes'
      : getPublishLabel(selectionAllowed);
  const isActionDisabled =
    isApplyingSelection ||
    !selectedVersion ||
    (selectedVersion === 'new' && !canPublish);

  return (
    <div className={styles.footer}>
      <Flex direction="column" gap="1">
        <Text size="2" color="gray">
          Review {reviewIndex + 1} of {reviewTotal}
        </Text>
        {selectionAllowed && publishBlockedState !== undefined ? (
          <Text size="2" color="gray" data-testid="review-publish-blocked">
            Cannot be published
            {publishBlockedState ? `: ${publishBlockedState}` : ''}
          </Text>
        ) : (
          <Text as="label" size="2">
            <Flex align="center" gap="2">
              <Switch
                size="1"
                checked={isSelectedForPublishing}
                onCheckedChange={onSelectedForPublishingChange}
              />
              {selectionAllowed
                ? 'Selected for publishing'
                : 'Keep new version'}
            </Flex>
          </Text>
        )}
      </Flex>
      <Flex align="center" gap="5">
        <Button
          variant="ghost"
          color="gray"
          disabled={!canPrevious || isApplyingSelection}
          onClick={onPrevious}
        >
          <ArrowLeftIcon />
          Previous
        </Button>
        <Button
          variant="ghost"
          color="blue"
          disabled={isApplyingSelection}
          onClick={onNext}
        >
          Next
          <ArrowRightIcon />
        </Button>
        <Button
          onClick={onApplyVersionSelection}
          disabled={isActionDisabled}
          color={selectedVersion === 'published' ? 'red' : undefined}
        >
          {selectedVersion ? actionText : 'Action'}
          <Spinner loading={isApplyingSelection} />
        </Button>
      </Flex>
    </div>
  );
};

export const ReviewCompleteState = ({
  selectedCount,
  isPublishing,
  onPublish,
  onClose,
  onPrevious,
  canPrevious = false,
  onNavigateToCanvas = onClose,
  onNavigateToReview = onPrevious ?? onClose,
}: {
  selectedCount: number;
  isPublishing: boolean;
  onPublish: () => void;
  onClose: () => void;
  onPrevious?: () => void;
  canPrevious?: boolean;
  onNavigateToCanvas?: () => void;
  onNavigateToReview?: () => void;
}) => {
  const selectionAllowed = useCanPublishSelection();
  return (
    <div className={styles.page} data-testid="review-complete-state">
      <ReviewHeader
        label={REVIEW_COMPLETE_LABEL}
        onClose={onClose}
        onNavigateToCanvas={onNavigateToCanvas}
        onNavigateToReview={onNavigateToReview}
      />
      <Flex
        direction="column"
        align="center"
        justify="center"
        className={styles.emptyState}
        gap="3"
      >
        <CheckCircledIcon className={styles.emptyIcon} />
        <Text size="4" weight="medium">
          {REVIEW_COMPLETE_LABEL}
        </Text>
        <Text size="2">
          You've reviewed all selected changes. You're now ready to publish.
        </Text>
        <Flex align="center" gap="3">
          {onPrevious && (
            <Button
              variant="ghost"
              color="gray"
              onClick={onPrevious}
              disabled={!canPrevious || isPublishing}
            >
              <ArrowLeftIcon />
              Previous
            </Button>
          )}
          <Button
            onClick={onPublish}
            disabled={isPublishing || selectedCount === 0}
          >
            {getPublishLabel(selectionAllowed)}
            <Spinner loading={isPublishing} />
          </Button>
          <Button variant="outline" onClick={onClose}>
            Close
          </Button>
        </Flex>
      </Flex>
    </div>
  );
};
