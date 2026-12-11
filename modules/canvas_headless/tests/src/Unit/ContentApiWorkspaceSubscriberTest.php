<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_headless\Unit;

use Drupal\canvas_headless\CanvasContentApiRequestMatcher;
use Drupal\canvas_headless\CanvasContentProblemResponse;
use Drupal\canvas_headless\Controller\CanvasEntityController;
use Drupal\canvas_headless\Grant\PreviewAssertionGrant;
use Drupal\canvas_headless\StackMiddleware\CanvasContentApiRequest;
use Drupal\canvas_headless\Workspace\ContentApiWorkspaceSubscriber;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Drupal\simple_oauth\Entity\Oauth2TokenInterface;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\simple_oauth\Plugin\Field\FieldType\Oauth2ScopeReferenceItemListInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\workspaces\WorkspaceInterface;
use Drupal\workspaces\WorkspaceManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the content API preview workspace subscriber.
 */
#[CoversClass(ContentApiWorkspaceSubscriber::class)]
#[Group('canvas_headless')]
final class ContentApiWorkspaceSubscriberTest extends UnitTestCase {

  /**
   * A workspace ID the store maps the preview token to.
   */
  private const WORKSPACE_ID = 'campaign';

  /**
   * Tests that a preview token with a stored claim activates its workspace.
   *
   * On a content API request the middleware rewrote, and on the entity
   * endpoint the SDK's fetchEntity() calls, with or without a language prefix.
   */
  public function testActivatesClaimedWorkspace(): void {
    $workspace = $this->createMock(WorkspaceInterface::class);
    $workspace->method('access')->with('view')->willReturn(TRUE);
    $workspace_manager = $this->createMock(WorkspaceManagerInterface::class);
    $workspace_manager->expects($this->exactly(3))
      ->method('setActiveWorkspace')
      ->with($workspace, FALSE);
    $subscriber = $this->subscriber($workspace, $workspace_manager);
    $rewritten = self::request('/node/1');
    $rewritten->attributes->set(CanvasContentApiRequest::REQUESTED_URI_ATTRIBUTE, '/node/1');
    $subscriber->activatePreviewWorkspace($this->mainRequest($rewritten));
    $subscriber->activatePreviewWorkspace($this->mainRequest(self::request(CanvasEntityController::API_PATH)));
    $subscriber->activatePreviewWorkspace($this->mainRequest(self::request('/francais' . CanvasEntityController::API_PATH)));
  }

  /**
   * Tests that requests without a usable preview claim activate nothing.
   */
  public function testNoClaimActivatesNothing(): void {
    $workspace = $this->createMock(WorkspaceInterface::class);
    $workspace_manager = $this->createMock(WorkspaceManagerInterface::class);
    $workspace_manager->expects($this->never())->method('setActiveWorkspace');
    $subscriber = $this->subscriber($workspace, $workspace_manager);

    // A different path.
    $subscriber->activatePreviewWorkspace($this->mainRequest(self::request('/node/1')));
    $subscriber->activatePreviewWorkspace($this->mainRequest(self::request('/francais/node/1')));
    // A sub-request.
    $subscriber->activatePreviewWorkspace($this->subRequest(self::request(CanvasContentApiRequest::API_PATH)));
    // A non-GET request.
    $post = self::request(CanvasContentApiRequest::API_PATH);
    $post->setMethod('POST');
    $subscriber->activatePreviewWorkspace($this->mainRequest($post));

    // A request not authenticated by a token.
    $this->subscriber($workspace, $workspace_manager, account: $this->createMock(AccountInterface::class))
      ->activatePreviewWorkspace($this->mainRequest(self::request(CanvasContentApiRequest::API_PATH)));
    // A token with no stored workspace.
    $this->subscriber($workspace, $workspace_manager, account: $this->tokenAccount($this->previewToken('unknown-token')))
      ->activatePreviewWorkspace($this->mainRequest(self::request(CanvasContentApiRequest::API_PATH)));
  }

  /**
   * Tests that a token without the preview scope activates nothing.
   */
  public function testTokenWithoutPreviewScopeActivatesNothing(): void {
    $scopes = $this->createMock(Oauth2ScopeReferenceItemListInterface::class);
    $scopes->method('getScopes')->willReturn([]);
    $token = $this->createMock(Oauth2TokenInterface::class);
    $token->method('get')->willReturnMap([
      ['scopes', $scopes],
      ['value', (object) ['value' => 'token-value']],
    ]);
    $workspace_manager = $this->createMock(WorkspaceManagerInterface::class);
    $workspace_manager->expects($this->never())->method('setActiveWorkspace');
    $this->subscriber($this->createMock(WorkspaceInterface::class), $workspace_manager, account: $this->tokenAccount($token))
      ->activatePreviewWorkspace($this->mainRequest(self::request(CanvasContentApiRequest::API_PATH)));
  }

  /**
   * Tests that a stored workspace that cannot be activated refuses the request.
   *
   * @param bool $exists
   *   Whether the stored workspace still exists.
   */
  #[TestWith([FALSE], 'deleted workspace')]
  #[TestWith([TRUE], 'workspace the token account cannot view')]
  public function testUnusableWorkspaceIsRefused(bool $exists): void {
    $workspace = NULL;
    if ($exists) {
      $workspace = $this->createMock(WorkspaceInterface::class);
      $workspace->method('access')->with('view')->willReturn(FALSE);
    }
    $workspace_manager = $this->createMock(WorkspaceManagerInterface::class);
    $workspace_manager->expects($this->never())->method('setActiveWorkspace');
    $event = $this->mainRequest(self::request(CanvasContentApiRequest::API_PATH));
    $this->subscriber($workspace, $workspace_manager)->activatePreviewWorkspace($event);

    $response = $event->getResponse();
    self::assertInstanceOf(CanvasContentProblemResponse::class, $response);
    self::assertSame(403, $response->getStatusCode());
    self::assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
    self::assertSame([
      'type' => 'about:blank',
      'title' => 'Forbidden',
      'status' => 403,
      'detail' => 'The preview workspace is unknown or not viewable.',
    ], \json_decode((string) $response->getContent(), TRUE));
  }

  /**
   * Builds the subscriber.
   *
   * @param \Drupal\workspaces\WorkspaceInterface|null $workspace
   *   The workspace storage returns for any ID, or NULL for none.
   * @param \Drupal\workspaces\WorkspaceManagerInterface $workspace_manager
   *   The workspace manager.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The authenticated account, or NULL for the account of a preview token
   *   whose workspace the store maps to self::WORKSPACE_ID.
   */
  private function subscriber(
    ?WorkspaceInterface $workspace,
    WorkspaceManagerInterface $workspace_manager,
    ?AccountInterface $account = NULL,
  ): ContentApiWorkspaceSubscriber {
    $current_user = $this->createMock(AccountProxyInterface::class);
    $current_user->method('getAccount')->willReturn($account ?? $this->tokenAccount($this->previewToken('token-value')));
    // Strips the "francais" language prefix, as the language module does.
    $language_path_processor = $this->createMock(InboundPathProcessorInterface::class);
    $language_path_processor->method('processInbound')->willReturnCallback(
      static fn (string $path): string => (string) preg_replace('#^/francais(?=/)#', '', $path),
    );
    return new ContentApiWorkspaceSubscriber(
      $this->entityTypeManager($workspace),
      $this->keyValueFactory(['token:token-value' => self::WORKSPACE_ID]),
      $current_user,
      new CanvasContentApiRequestMatcher($language_path_processor),
      $workspace_manager,
    );
  }

  /**
   * Builds a main-request event for the request.
   */
  private function mainRequest(Request $request): RequestEvent {
    return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
  }

  /**
   * Builds a sub-request event for the request.
   */
  private function subRequest(Request $request): RequestEvent {
    return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST);
  }

  /**
   * Builds a GET request to a path.
   */
  private static function request(string $path): Request {
    return Request::create($path, 'GET', ['requestUri' => '/node/1']);
  }

  /**
   * Builds the account simple_oauth authenticates for a token.
   */
  private function tokenAccount(Oauth2TokenInterface $token): TokenAuthUserInterface {
    $account = $this->createMock(TokenAuthUserInterface::class);
    $account->method('getToken')->willReturn($token);
    return $account;
  }

  /**
   * Builds a token entity carrying the preview scope and the given value.
   */
  private function previewToken(string $token_value): Oauth2TokenInterface {
    $preview_scope = $this->createMock(Oauth2ScopeInterface::class);
    $preview_scope->method('getName')->willReturn(PreviewAssertionGrant::SCOPE);
    $scopes = $this->createMock(Oauth2ScopeReferenceItemListInterface::class);
    $scopes->method('getScopes')->willReturn([$preview_scope]);
    $token = $this->createMock(Oauth2TokenInterface::class);
    $token->method('get')->willReturnMap([
      ['scopes', $scopes],
      ['value', (object) ['value' => $token_value]],
    ]);
    return $token;
  }

  /**
   * Builds an entity type manager whose workspace storage returns $workspace.
   */
  private function entityTypeManager(?WorkspaceInterface $workspace): EntityTypeManagerInterface {
    $workspace_storage = $this->createMock(EntityStorageInterface::class);
    $workspace_storage->method('load')->willReturn($workspace);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('workspace')->willReturn($workspace_storage);
    return $entity_type_manager;
  }

  /**
   * Builds a key-value factory whose preview workspace store holds the map.
   *
   * @param array<string, string> $map
   *   The store's contents.
   */
  private function keyValueFactory(array $map): KeyValueExpirableFactoryInterface {
    $store = $this->createMock(KeyValueStoreExpirableInterface::class);
    $store->method('get')->willReturnCallback(
      static fn (string $key): mixed => $map[$key] ?? NULL,
    );
    $factory = $this->createMock(KeyValueExpirableFactoryInterface::class);
    $factory->method('get')->with(ContentApiWorkspaceSubscriber::COLLECTION)->willReturn($store);
    return $factory;
  }

}
