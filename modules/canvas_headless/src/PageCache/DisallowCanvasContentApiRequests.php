<?php

declare(strict_types=1);

namespace Drupal\canvas_headless\PageCache;

use Drupal\canvas_headless\CanvasContentApiRequestMatcher;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Prevents Internal Page Cache from caching Canvas content API responses.
 *
 * These endpoints return legacy or json-render content based on client
 * capabilities. Internal Page Cache does not vary by the capabilities header,
 * so it could serve the wrong format. Dynamic Page Cache handles this variation
 * through the content format cache context.
 *
 * @see https://www.drupal.org/project/drupal/issues/2972483
 */
final class DisallowCanvasContentApiRequests implements RequestPolicyInterface {

  public function __construct(
    private readonly CanvasContentApiRequestMatcher $requestMatcher,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function check(Request $request): ?string {
    // Page Cache runs before routing, so this matches the path.
    return $this->requestMatcher->isEndpointRequest($request) ? self::DENY : NULL;
  }

}
