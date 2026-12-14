<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_headless\Kernel;

use Drupal\canvas\AutoSave\Workspace\AutoSaveWorkspace;
use Drupal\canvas\Controller\ErrorCodesEnum;
use Drupal\canvas\Entity\PageVariant;
use Drupal\canvas\Entity\Pattern;
use Drupal\canvas\EventSubscriber\WorkspaceRequestSubscriber;
use Drupal\canvas\Exception\Workspace\WorkspaceConflictException;
use Drupal\canvas_headless\PreviewAssertionFactory;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\canvas\Kernel\CanvasKernelTestBase;
use Drupal\Tests\canvas\Kernel\Traits\RequestTrait;
use Drupal\Tests\canvas\Traits\WorkspacesSchemaTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Drupal\workspaces\Entity\Workspace;
use Drupal\workspaces\WorkspaceInterface;
use Drupal\workspaces\WorkspaceManagerInterface;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests the assertion minting and standalone renewal endpoints.
 *
 * Note this cannot use CanvasKernelTestBase because the endpoints under
 * test are independent of the canvas module: booting the full Canvas stack
 * would only add overhead without exercising anything these routes touch.
 * The canvas module itself must still be installed: the container cannot
 * compile without it because canvas_headless's ExternalComponentSync
 * service references canvas services.
 */
#[RunTestsInSeparateProcesses]
#[Group('canvas_headless')]
class AssertionControllerTest extends KernelTestBase {

  use RequestTrait;
  use UserCreationTrait;
  use WorkspacesSchemaTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    ...CanvasKernelTestBase::CANVAS_KERNEL_TEST_MINIMAL_MODULES,
    'field',
    'node',
    'serialization',
    'consumers',
    'simple_oauth',
    'custom_elements',
    'canvas_headless',
    'language',
  ];

  /**
   * A user holding the preview permission.
   */
  protected UserInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The mint route requires the editor to name its workspace.
    $this->defaultWorkspaceHeader = WorkspaceRequestSubscriber::LIVE;
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    // The consumers module queries for the default consumer on every
    // request.
    $this->installEntitySchema('consumer');
    $this->installSchema('node', ['node_access']);

    // Generate a signing keypair for Simple OAuth: the minting endpoints
    // sign assertions with it.
    $dir = $this->siteDirectory . '/keys';
    mkdir($dir, 0777, TRUE);
    $resource = openssl_pkey_new([
      'private_key_bits' => 2048,
      'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    $this->assertNotFalse($resource);
    openssl_pkey_export($resource, $private_key);
    $details = openssl_pkey_get_details($resource);
    $this->assertNotFalse($details);
    file_put_contents($dir . '/private.key', $private_key);
    file_put_contents($dir . '/public.key', $details['key']);
    $this->config('simple_oauth.settings')
      ->set('private_key', $dir . '/private.key')
      ->set('public_key', $dir . '/public.key')
      ->save();

    $this->config('canvas_headless.settings')
      ->set('frontends', [['url' => 'http://localhost:3000']])
      ->set('assertion_expiration', 60)
      ->save();
    $this->config('system.site')
      ->set('uuid', 'c7f2e9a4-3b1d-4e8f-9a6c-5d0b2f8e1a37')
      ->save();

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    // Burn uid 1, which bypasses all permission checks.
    $this->createUser();
    $editor = $this->createUser([
      'access canvas headless preview',
      'access content',
      PageVariant::ADMIN_PERMISSION,
    ]);
    $this->editor = $editor;
  }

  /**
   * Tests that anonymous users cannot mint assertions.
   */
  public function testMintIsDeniedForAnonymous(): void {
    $this->expectException(AccessDeniedHttpException::class);
    $this->request(self::mintRequest(['path' => '/some-path']));
  }

  /**
   * Tests that the preview permission gates minting.
   */
  public function testMintIsDeniedWithoutPermission(): void {
    $no_permission_user = $this->createUser(['access content']);
    $this->setCurrentUser($no_permission_user);
    $this->expectException(AccessDeniedHttpException::class);
    $this->request(self::mintRequest(['path' => '/some-path']));
  }

  /**
   * Tests minting for an explicit entry path (the renewal shape).
   */
  public function testMintForPath(): void {
    $this->setCurrentUser($this->editor);
    // Request-specific rendering options travel in the entry path, not the
    // session's preview context.
    foreach (self::providerPreviewPaths() as [$query, $expected_path]) {
      $response = $this->request(self::mintRequest($query));

      self::assertSame(200, $response->getStatusCode());
      $claims = self::decodeAssertion($response->getContent());
      self::assertSame($expected_path, $claims->claims()->get('path'));
      self::assertSame((string) $this->editor->id(), $claims->claims()->get('sub'));
      self::assertSame(PreviewAssertionFactory::TYP_HEADER, $claims->headers()->get('typ'));
      self::assertFalse($claims->claims()->has('previewContext'));
    }
  }

  /**
   * Paths and explicit context for minting and standalone renewal.
   *
   * @return array<string, array{array<string, string>, string}>
   *   Request query parameters and the expected signed entry path.
   */
  public static function providerPreviewPaths(): array {
    $path = '/some-path?_canvas_excludeAutoSave=true&_canvas_language=fr&_canvas_viewMode=teaser&_canvas_pageVariant=alternate&tag=a&tag=b#details';
    return [
      'plain path' => [['path' => '/some-path'], '/some-path'],
      'context in path' => [['path' => $path], $path],
      'exclude auto-saves' => [['path' => '/some-path', 'exclude_auto_save' => '1'], '/some-path?_canvas_excludeAutoSave=true'],
      'include auto-saves' => [['path' => '/some-path', 'exclude_auto_save' => '0'], '/some-path?_canvas_excludeAutoSave=false'],
      'explicit context overrides path' => [
        ['path' => $path, 'exclude_auto_save' => 'false', 'language' => 'en', 'view_mode' => 'full'],
        '/some-path?_canvas_pageVariant=alternate&tag=a&tag=b&_canvas_language=en&_canvas_viewMode=full&_canvas_excludeAutoSave=false#details',
      ],
    ];
  }

  /**
   * Tests the renewal marking of minted assertions.
   *
   * The host's in-place renewal lane mints with renewal=1; those assertions
   * are relayed through the app's script context and the grant demands PKCE
   * session proof to redeem them. Everything else — activation and the
   * recovery lane included — mints activation assertions.
   */
  public function testMintRenewalMarking(): void {
    $this->setCurrentUser($this->editor);

    $response = $this->request(self::mintRequest(['path' => '/some-path']));
    self::assertSame('activation', self::decodeAssertion($response->getContent())->claims()->get('use'));

    $response = $this->request(self::mintRequest(['path' => '/some-path', 'renewal' => '1']));
    self::assertSame('renewal', self::decodeAssertion($response->getContent())->claims()->get('use'));
  }

  /**
   * Tests minting for an entity (the activation shape).
   *
   * The Canvas editor only knows what entity it is editing; the endpoint
   * resolves — and access-checks — the entity's canonical path server-side.
   */
  public function testMintForEntity(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'Published article',
      'uid' => $this->editor->id(),
      'status' => TRUE,
    ]);
    $node->save();

    $this->setCurrentUser($this->editor);
    $response = $this->request(self::mintRequest([
      'entity_type' => 'node',
      'entity' => (string) $node->id(),
      'view_mode' => 'teaser',
    ]));

    self::assertSame(200, $response->getStatusCode());
    $claims = self::decodeAssertion($response->getContent());
    self::assertSame('/node/' . $node->id() . '?_canvas_viewMode=teaser', $claims->claims()->get('path'));
    self::assertFalse($claims->claims()->has('previewContext'));
  }

  /**
   * Tests minting for a page variant without a canonical URL.
   */
  public function testMintForPageVariant(): void {
    PageVariant::create([
      'id' => 'alternate',
      'label' => 'Alternate',
      'component_tree' => [],
    ])->save();

    $this->setCurrentUser($this->editor);
    $response = $this->request(self::mintRequest([
      'entity_type' => PageVariant::ENTITY_TYPE_ID,
      'entity' => 'alternate',
    ]));

    self::assertSame(200, $response->getStatusCode());
    $claims = self::decodeAssertion($response->getContent());
    self::assertSame('/?_canvas_pageVariant=alternate', $claims->claims()->get('path'));
    self::assertFalse($claims->claims()->has('previewContext'));
  }

  /**
   * Tests minting for a pattern without a canonical URL.
   */
  public function testMintForPattern(): void {
    Pattern::create([
      'id' => 'cards',
      'label' => 'Cards',
      'component_tree' => [],
    ])->save();

    $this->setCurrentUser($this->editor);
    $response = $this->request(self::mintRequest([
      'entity_type' => Pattern::ENTITY_TYPE_ID,
      'entity' => 'cards',
    ]));

    self::assertSame(200, $response->getStatusCode());
    $claims = self::decodeAssertion($response->getContent());
    self::assertSame('/?_canvas_pattern=cards', $claims->claims()->get('path'));
    self::assertFalse($claims->claims()->has('previewContext'));
  }

  /**
   * Tests signed rendering context for activation, renewal, and recovery.
   */
  public function testMintPreviewLanguage(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->setCurrentUser($this->editor);
    foreach ([[], ['renewal' => '1']] as $lane) {
      $response = $this->request(self::mintRequest($lane + ['path' => '/some-path', 'language' => 'fr']));
      $claims = self::decodeAssertion($response->getContent())->claims();
      self::assertSame('/some-path?_canvas_language=fr', $claims->get('path'));
      self::assertFalse($claims->has('previewContext'));
    }
  }

  public function testMintRejectsUnknownLanguage(): void {
    $this->setCurrentUser($this->editor);
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('The language query parameter is invalid.');
    $this->request(self::mintRequest(['path' => '/some-path', 'language' => 'unknown']));
  }

  /**
   * Tests that entity resolution refuses unknown entity types.
   */
  public function testMintRejectsUnknownEntityType(): void {
    $this->setCurrentUser($this->editor);
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('Unknown entity type.');
    $this->request(self::mintRequest(['entity_type' => 'no_such_type', 'entity' => '1']));
  }

  /**
   * Tests that entity resolution refuses nonexistent entities.
   */
  public function testMintRejectsMissingEntity(): void {
    $this->setCurrentUser($this->editor);
    $this->expectException(NotFoundHttpException::class);
    $this->expectExceptionMessage('The entity does not exist.');
    $this->request(self::mintRequest(['entity_type' => 'node', 'entity' => '999']));
  }

  /**
   * Tests that entity resolution enforces view access.
   */
  public function testMintRejectsEntityWithoutViewAccess(): void {
    // An unpublished node owned by someone else: the editor holds neither
    // "view any unpublished content" nor ownership, so view access fails.
    $other_user = $this->createUser();
    $node = Node::create([
      'type' => 'article',
      'title' => 'Unpublished article',
      'uid' => $other_user->id(),
      'status' => FALSE,
    ]);
    $node->save();

    $this->setCurrentUser($this->editor);
    $this->expectException(AccessDeniedHttpException::class);
    $this->expectExceptionMessage('The entity may not be viewed.');
    $this->request(self::mintRequest([
      'entity_type' => 'node',
      'entity' => (string) $node->id(),
    ]));
  }

  /**
   * Tests that the entry path must be a relative path.
   *
   * An absolute or protocol-relative URL would turn the standalone renewal
   * redirect into an open redirect; the same validation guards minting.
   */
  #[DataProvider('providerInvalidPaths')]
  public function testMintRejectsInvalidPaths(string $path): void {
    $this->setCurrentUser($this->editor);
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('The path query parameter must be a relative path.');
    $this->request(self::mintRequest(['path' => $path]));
  }

  /**
   * Data provider of paths that must be refused.
   *
   * @return array<string, array{string}>
   *   Invalid path cases.
   */
  public static function providerInvalidPaths(): array {
    return [
      'empty' => [''],
      'not absolute' => ['some-path'],
      'protocol-relative URL' => ['//evil.example.com'],
      'backslash' => ['/some\\path'],
    ];
  }

  /**
   * Tests that minting requires the editor to name its workspace.
   *
   * The assertion's workspace claim comes from the active workspace. Without
   * the X-Canvas-Workspace header the mint cannot tell whether that is the
   * workspace the editor works in.
   */
  public function testMintRequiresWorkspaceHeader(): void {
    $this->defaultWorkspaceHeader = NULL;
    $this->setCurrentUser($this->editor);
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage(\sprintf('This route requires the %s header', WorkspaceRequestSubscriber::HEADER));
    $this->request(self::mintRequest(['path' => '/some-path']));
  }

  /**
   * Tests that minting refuses a workspace the session has left.
   *
   * A Canvas tab loaded in one workspace mints while another tab has switched
   * the session to a different workspace. The mint returns 409 (Conflict)
   * instead of an assertion for the other workspace's drafts.
   */
  public function testMintRefusesWorkspaceTheSessionLeft(): void {
    $this->setUpWorkspaces();
    $response = $this->request(self::mintRequest(['path' => '/some-path'], 'campaign'));
    self::assertSame('campaign', self::decodeAssertion($response->getContent())->claims()->get(PreviewAssertionFactory::WORKSPACE_CLAIM));

    // Another tab switches the session.
    $this->switchWorkspace('other');
    $this->expectException(ConflictHttpException::class);
    $this->request(self::mintRequest(['path' => '/some-path'], 'campaign'));
  }

  /**
   * Tests that the standalone renewal route redirects back into the app.
   */
  public function testRenewRedirectsIntoTheApp(): void {
    $this->setCurrentUser($this->editor);
    foreach (self::providerPreviewPaths() as [$query, $expected_path]) {
      $url = Url::fromRoute('canvas_headless.renew', [], [
        'query' => $query + [PreviewAssertionFactory::RENEW_WORKSPACE_PARAMETER => AutoSaveWorkspace::ID],
      ])->toString();
      $response = $this->request(Request::create($url));

      self::assertTrue($response->isRedirection());
      $location = (string) $response->headers->get('Location');
      self::assertStringStartsWith('http://localhost:3000/api/draft?assertion=', $location);

      // The redirect carries a real assertion whose session enters at the
      // requested path, including request-specific rendering options.
      parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
      self::assertIsString($query['assertion']);
      $claims = self::decodeAssertion($query['assertion']);
      self::assertSame($expected_path, $claims->claims()->get('path'));
      self::assertFalse($claims->claims()->has('previewContext'));
      self::assertStringNotContainsString('exclude_auto_save', $claims->claims()->get('renewUrl'));
    }
  }

  /**
   * Tests that the renewal route requires the preview permission.
   */
  public function testRenewIsDeniedForAnonymous(): void {
    $url = Url::fromRoute('canvas_headless.renew', [], ['query' => ['path' => '/some-path']])->toString();
    $this->expectException(AccessDeniedHttpException::class);
    $this->request(Request::create($url));
  }

  /**
   * Tests that the renewal route refuses non-relative paths.
   */
  public function testRenewRejectsInvalidPaths(): void {
    $this->setCurrentUser($this->editor);
    $url = Url::fromRoute('canvas_headless.renew', [], ['query' => ['path' => '//evil.example.com']])->toString();
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('The path query parameter must be a relative path.');
    $this->request(Request::create($url));
  }

  /**
   * Tests that the renewal route requires the workspace parameter.
   */
  public function testRenewRequiresWorkspaceParameter(): void {
    $this->setCurrentUser($this->editor);
    $url = Url::fromRoute('canvas_headless.renew', [], ['query' => ['path' => '/some-path']])->toString();
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage(\sprintf('The %s query parameter is required.', PreviewAssertionFactory::RENEW_WORKSPACE_PARAMETER));
    $this->request(Request::create($url));
  }

  /**
   * Tests that renewal refuses a workspace the session has left.
   *
   * A standalone tab renews by navigating to the assertion's renewUrl, which
   * cannot carry the X-Canvas-Workspace header. The renewUrl names the
   * workspace the assertion was minted in, so once another tab switches the
   * session, renewal returns 409 (Conflict) instead of redirecting into the
   * other workspace's drafts.
   */
  public function testRenewRefusesWorkspaceTheSessionLeft(): void {
    $this->setUpWorkspaces();
    $response = $this->request(self::mintRequest(['path' => '/some-path'], 'campaign'));
    $renew_url = self::decodeAssertion($response->getContent())->claims()->get('renewUrl');
    self::assertIsString($renew_url);

    // While the session stays in the workspace, renewal enters it again.
    $response = $this->request(Request::create($renew_url, 'GET', ['path' => '/some-path']));
    self::assertTrue($response->isRedirection());
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
    self::assertIsString($query['assertion']);
    self::assertSame('campaign', self::decodeAssertion($query['assertion'])->claims()->get(PreviewAssertionFactory::WORKSPACE_CLAIM));

    // Another tab switches the session.
    $this->switchWorkspace('other');
    $this->expectException(ConflictHttpException::class);
    $this->request(Request::create($renew_url, 'GET', ['path' => '/some-path']));
  }

  /**
   * Tests that renewal into a deleted workspace says it no longer exists.
   */
  public function testRenewRefusesDeletedWorkspace(): void {
    $this->setUpWorkspaces();
    $this->switchWorkspace('other');
    $response = $this->request(self::mintRequest(['path' => '/some-path'], 'other'));
    $renew_url = self::decodeAssertion($response->getContent())->claims()->get('renewUrl');
    self::assertIsString($renew_url);

    // Another tab switches the session, then deletes the workspace.
    $this->switchWorkspace('campaign');
    $other = Workspace::load('other');
    \assert($other instanceof WorkspaceInterface);
    $other->delete();
    try {
      $this->request(Request::create($renew_url, 'GET', ['path' => '/some-path']));
      self::fail('Renewal into a deleted workspace was not refused.');
    }
    catch (WorkspaceConflictException $e) {
      self::assertSame(ErrorCodesEnum::WorkspaceNoLongerExists, $e->errorCode);
    }
  }

  /**
   * Creates two workspaces and switches an editor's session to "campaign".
   */
  private function setUpWorkspaces(): void {
    $this->installWorkspacesSchema();
    Workspace::create(['id' => 'campaign', 'label' => 'Campaign'])->save();
    Workspace::create(['id' => 'other', 'label' => 'Other'])->save();
    $workspace_editor = $this->createUser(['access canvas headless preview', 'view any workspace']);
    \assert($workspace_editor instanceof UserInterface);
    $this->setCurrentUser($workspace_editor);
    $this->switchWorkspace('campaign');
  }

  /**
   * Switches the session to a workspace, as core's workspace switcher does.
   */
  private function switchWorkspace(string $workspace_id): void {
    $workspace = Workspace::load($workspace_id);
    \assert($workspace instanceof WorkspaceInterface);
    $this->container->get(WorkspaceManagerInterface::class)->setActiveWorkspace($workspace);
  }

  /**
   * Builds a POST request to the assertion minting endpoint.
   *
   * @param array<string, string> $query
   *   Query parameters identifying the session entry point.
   * @param string|null $workspace
   *   The X-Canvas-Workspace header value, or NULL to send none.
   */
  private static function mintRequest(array $query, ?string $workspace = NULL): Request {
    $url = Url::fromRoute('canvas_headless.assertion', [], ['query' => $query])->toString();
    $request = Request::create($url, 'POST');
    if ($workspace !== NULL) {
      $request->headers->set(WorkspaceRequestSubscriber::HEADER, $workspace);
    }
    return $request;
  }

  /**
   * Parses the JSON response body (or a raw JWT) into an assertion token.
   *
   * @param string|false $content
   *   A response body containing {"assertion": …}, or a serialized JWT.
   */
  private static function decodeAssertion(string|false $content): UnencryptedToken {
    self::assertIsString($content);
    $assertion = $content;
    if (str_starts_with($content, '{')) {
      $body = \json_decode($content, TRUE);
      self::assertIsArray($body);
      self::assertIsString($body['assertion']);
      $assertion = $body['assertion'];
    }
    \assert($assertion !== '');
    $token = (new Parser(new JoseEncoder()))->parse($assertion);
    \assert($token instanceof UnencryptedToken);
    return $token;
  }

}
