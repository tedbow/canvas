<?php

declare(strict_types=1);

namespace Drupal\canvas_headless;

use Drupal\canvas_headless\Controller\CanvasEntityController;
use Drupal\canvas_headless\StackMiddleware\CanvasContentApiRequest;
use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Matches Canvas content API requests before routing.
 *
 * Core decodes paths and strips language prefixes only while routing, so the
 * path is normalized the same way first.
 */
final class CanvasContentApiRequestMatcher {

  public function __construct(
    private readonly ?InboundPathProcessorInterface $languagePathProcessor,
  ) {}

  /**
   * Whether the request targets the content API or the entity endpoint.
   */
  public function isEndpointRequest(Request $request): bool {
    $path = urldecode($request->getPathInfo());
    if ($this->languagePathProcessor !== NULL) {
      // A duplicate, so the processor's request attributes stay off the
      // request routing handles later.
      $path = $this->languagePathProcessor->processInbound($path, $request->duplicate());
    }
    return \in_array($path, [
      CanvasContentApiRequest::API_PATH,
      CanvasEntityController::API_PATH,
    ], TRUE);
  }

  /**
   * Whether the request is an endpoint request or one rewritten from it.
   *
   * The content API middleware rewrites a content API request to the Drupal
   * URI it names and marks the rewritten request with an attribute.
   */
  public function isContentApiRequest(Request $request): bool {
    return \is_string($request->attributes->get(CanvasContentApiRequest::REQUESTED_URI_ATTRIBUTE))
      || $this->isEndpointRequest($request);
  }

}
