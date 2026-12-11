<?php

declare(strict_types=1);

namespace Drupal\canvas_headless\Workspace;

use Drupal\canvas_headless\CanvasContentApiRequestMatcher;
use Drupal\canvas_headless\CanvasContentProblemResponse;
use Drupal\canvas_headless\Grant\PreviewAssertionGrant;
use Drupal\canvas_headless\PreviewTokenInspector;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Drupal\workspaces\WorkspaceInterface;
use Drupal\workspaces\WorkspaceManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Activates the workspace a headless preview assertion was issued in.
 *
 * The content API runs outside the editor, so the editor's session workspace
 * does not reach it; the workspace travels with the token instead. A request
 * subscriber rather than a negotiator: the workspace is negotiated once per
 * request and cached, and the first negotiation runs before the token's
 * account is set. SimpleOauthAuthenticationProvider::applies() resolves the
 * route through the path validator, and the inbound alias lookup calls
 * WorkspaceManager::hasActiveWorkspace() while the current user is still
 * anonymous. Anonymous cannot view the workspace, so Live is cached and a
 * negotiator reading the token would never be asked again. This subscriber
 * runs after authentication and replaces that result.
 *
 * A token whose workspace was deleted, or whose account can no longer view
 * it, gets 403 (Forbidden), as the grant refuses such a workspace.
 *
 * @see \Drupal\simple_oauth\Authentication\Provider\SimpleOauthAuthenticationProvider::applies()
 * @see \Drupal\workspaces\WorkspacesAliasRepository::getBaseQuery()
 * @see \Drupal\workspaces\WorkspaceManager::getActiveWorkspace()
 * @see \Drupal\canvas_headless\Grant\PreviewAssertionGrant
 */
final class ContentApiWorkspaceSubscriber implements EventSubscriberInterface {

  /**
   * The key-value collection mapping access token IDs to workspace IDs.
   */
  public const COLLECTION = 'canvas_headless_preview_workspace';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly KeyValueExpirableFactoryInterface $keyValueFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly CanvasContentApiRequestMatcher $requestMatcher,
    // NULL while a 1.x site has not yet run canvas_update_11201().
    #[Autowire(service: 'workspaces.manager')]
    private readonly ?WorkspaceManagerInterface $workspaceManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Run just after OAuth authentication (priority 300) so the current
    // account is the token's user, and before routing resolves content.
    $events[KernelEvents::REQUEST][] = ['activatePreviewWorkspace', 250];
    return $events;
  }

  /**
   * Activates the workspace the request's preview token was issued in.
   *
   * Sets a 403 (Forbidden) response when that workspace can't be activated.
   */
  public function activatePreviewWorkspace(RequestEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    // The account simple_oauth authenticated, holding the token whose
    // signature it verified. Checked first: most requests carry no preview
    // token, so they skip the path matching below.
    $account = $this->currentUser->getAccount();
    if (!$account instanceof TokenAuthUserInterface || !PreviewTokenInspector::hasPreviewScope($account)) {
      return;
    }
    $request = $event->getRequest();
    if ($request->getMethod() !== 'GET' || !$this->requestMatcher->isContentApiRequest($request)) {
      return;
    }
    $workspace_id = $this->keyValueFactory->get(self::COLLECTION)->get(PreviewAssertionGrant::workspaceStoreKey((string) $account->getToken()->get('value')->value));
    if (!\is_string($workspace_id) || $workspace_id === '') {
      return;
    }
    $workspace = $this->entityTypeManager->getStorage('workspace')->load($workspace_id);
    // Check view access as the token account, which core checks again on every
    // later switch into the workspace, such as the one that ends
    // executeOutsideWorkspace().
    // @see \Drupal\workspaces\WorkspaceManager::doSwitchWorkspace()
    if (!$workspace instanceof WorkspaceInterface || !$workspace->access('view')) {
      // Rendering with no workspace active would show Main drafts over Live
      // content in a preview of the workspace, so the request is refused.
      $response = new CanvasContentProblemResponse(Response::HTTP_FORBIDDEN, 'The preview workspace is unknown or not viewable.');
      $response->getCacheableMetadata()->setCacheMaxAge(0);
      $event->setResponse($response);
      return;
    }
    // A workspace was loaded, so canvas_update_11201() has run.
    \assert($this->workspaceManager !== NULL);
    // Only for this request: the token selects the workspace again on the next
    // one, and persisting would start a session on this bearer API.
    // The interface declares $persist in a comment for BC; core passes it.
    // @see \Drupal\workspaces\Hook\FormOperations::formAlter()
    // @phpstan-ignore arguments.count
    $this->workspaceManager->setActiveWorkspace($workspace, FALSE);
  }

}
