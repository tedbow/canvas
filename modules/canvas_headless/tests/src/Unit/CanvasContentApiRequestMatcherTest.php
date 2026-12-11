<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_headless\Unit;

use Drupal\canvas_headless\CanvasContentApiRequestMatcher;
use Drupal\canvas_headless\Controller\CanvasEntityController;
use Drupal\canvas_headless\StackMiddleware\CanvasContentApiRequest;
use Drupal\Core\Language\Language;
use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Plugin\LanguageNegotiation\LanguageNegotiationUrl;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests matching Canvas content API requests before routing.
 */
#[CoversClass(CanvasContentApiRequestMatcher::class)]
#[Group('canvas_headless')]
final class CanvasContentApiRequestMatcherTest extends UnitTestCase {

  /**
   * Tests matching the endpoint paths without the language module.
   */
  public function testEndpointPaths(): void {
    $matcher = new CanvasContentApiRequestMatcher(NULL);
    foreach ([CanvasContentApiRequest::API_PATH, CanvasEntityController::API_PATH] as $path) {
      self::assertTrue($matcher->isEndpointRequest(Request::create($path)), $path);
    }
    self::assertFalse($matcher->isEndpointRequest(Request::create('/ordinary')));
    // Without the language module's path processor, prefixes stay untouched.
    self::assertFalse($matcher->isEndpointRequest(Request::create('/francais/canvas/content-api/entity')));
  }

  /**
   * Tests that encoded and language-prefixed endpoint paths match.
   */
  public function testNormalizedEndpointPaths(): void {
    $matcher = new CanvasContentApiRequestMatcher($this->languagePathProcessor());
    foreach ([
      '/canvas/content-api',
      '/canvas/content-api/entity',
      '/francais/canvas/content-api',
      '/francais/canvas/content-api/entity',
      // cspell:ignore ncais Dapi
      '/fr%61ncais/canvas/content-api/entity',
      '/canvas/content%2Dapi/entity',
    ] as $path) {
      self::assertTrue($matcher->isEndpointRequest(Request::create($path)), $path);
    }
    foreach ([
      '/ordinary',
      '/francais/ordinary',
      '/fr/canvas/content-api/entity',
      '/francais/canvas/content-api/entity/extra',
    ] as $path) {
      self::assertFalse($matcher->isEndpointRequest(Request::create($path)), $path);
    }
  }

  /**
   * Tests that the language processor sees a copy of the request.
   */
  public function testLanguageProcessorLeavesRequestUntouched(): void {
    $request = Request::create('/francais/canvas/content-api/entity');
    $processor = $this->createMock(InboundPathProcessorInterface::class);
    $processor->expects($this->once())->method('processInbound')->willReturnCallback(
      static function (string $path, Request $processed_request) use ($request): string {
        self::assertNotSame($request, $processed_request);
        $processed_request->attributes->set('_language_processed', TRUE);
        return '/canvas/content-api/entity';
      },
    );
    self::assertTrue((new CanvasContentApiRequestMatcher($processor))->isEndpointRequest($request));
    self::assertFalse($request->attributes->has('_language_processed'));
  }

  /**
   * Tests that a rewritten content API request is a content API request.
   */
  public function testRewrittenRequest(): void {
    $matcher = new CanvasContentApiRequestMatcher(NULL);
    $rewritten = Request::create('/node/1');
    $rewritten->attributes->set(CanvasContentApiRequest::REQUESTED_URI_ATTRIBUTE, '/node/1');
    self::assertTrue($matcher->isContentApiRequest($rewritten));
    // It no longer targets an endpoint path.
    self::assertFalse($matcher->isEndpointRequest($rewritten));

    self::assertTrue($matcher->isContentApiRequest(Request::create(CanvasEntityController::API_PATH)));
    self::assertFalse($matcher->isContentApiRequest(Request::create('/node/1')));
  }

  /**
   * Builds the language module's URL prefix processor: "francais" is French.
   */
  private function languagePathProcessor(): LanguageNegotiationUrl {
    $language_manager = $this->createMock(ConfigurableLanguageManagerInterface::class);
    $language_manager->method('getLanguages')->willReturn([
      'en' => new Language(['id' => 'en']),
      'fr' => new Language(['id' => 'fr']),
    ]);
    $language_processor = new LanguageNegotiationUrl();
    $language_processor->setLanguageManager($language_manager);
    $language_processor->setConfig($this->getConfigFactoryStub([
      'language.negotiation' => [
        'url' => [
          'source' => LanguageNegotiationUrl::CONFIG_PATH_PREFIX,
          'prefixes' => ['en' => '', 'fr' => 'francais'],
        ],
      ],
    ]));
    return $language_processor;
  }

}
