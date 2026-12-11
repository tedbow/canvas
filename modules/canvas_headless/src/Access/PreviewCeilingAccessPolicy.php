<?php

declare(strict_types=1);

namespace Drupal\canvas_headless\Access;

use Drupal\canvas_headless\PreviewTokenInspector;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccessPolicyBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\CalculatedPermissionsItem;
use Drupal\Core\Session\RefinableCalculatedPermissionsInterface;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Drupal\simple_oauth\Oauth2ScopeProviderInterface;
use Drupal\user\RoleInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Clamps administrative roles down to the preview scope's view-only ceiling.
 *
 * Simple OAuth's access policy intersects a preview token's permissions with
 * the scope's view-only ceiling, which caps an ordinary editor correctly. It
 * cannot cap an administrative role, though: such a role carries the isAdmin
 * flag instead of an enumerated permission list, and core's permission check
 * short-circuits to TRUE whenever any calculated item is admin. Left alone,
 * an editor holding an administrative role (or the super user) would receive
 * a preview token that authenticates with every permission — the exact
 * write access the view-only ceiling exists to withhold.
 *
 * For a token carrying the preview scope, this policy replaces each admin
 * item with the scope's ceiling permissions and clears the flag, so the
 * editor previews with exactly the view-only permissions and no more. The
 * rewrite is order-independent: whether it runs before or after Simple
 * OAuth's intersection, the intersection copies the (cleared) flag and
 * re-intersects the ceiling against itself, leaving the same result.
 *
 * Core lets "administer workspaces" view every workspace, but the ceiling
 * excludes it. An editor whose roles hold it gets "view any workspace"
 * instead, so the token can view the workspaces its user can.
 *
 * @see \Drupal\simple_oauth\Access\Oauth2AccessPolicy
 * @see \Drupal\canvas_headless\Plugin\ScopeGranularity\PreviewSafePermissions
 */
final class PreviewCeilingAccessPolicy extends AccessPolicyBase {

  public function __construct(
    #[Autowire(service: 'simple_oauth.oauth2_scope.provider')]
    protected Oauth2ScopeProviderInterface $scopeProvider,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(string $scope): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function alterPermissions(AccountInterface $account, string $scope, RefinableCalculatedPermissionsInterface $calculated_permissions): void {
    // Act only on tokens carrying the preview scope; every other token is
    // Simple OAuth's to govern.
    $preview_scope = PreviewTokenInspector::getPreviewScope($account);
    if ($preview_scope === NULL || !$account instanceof TokenAuthUserInterface) {
      return;
    }

    // Simple OAuth calculates permissions from the subject's roles, while
    // TokenAuthUser::getRoles() exposes only roles declared by role scopes.
    // Permission-scoped preview tokens can therefore share user.roles despite
    // different subject permissions. Keep their calculated results per user.
    $calculated_permissions->addCacheContexts(['user']);
    $ceiling = $this->scopeProvider->getPermissions($preview_scope);
    $views_any_workspace = \in_array('view any workspace', $ceiling, TRUE)
      && $this->subjectAdministersWorkspaces($account, $calculated_permissions);
    foreach ($calculated_permissions->getItems() as $item) {
      if ($item->isAdmin()) {
        $permissions = $ceiling;
      }
      elseif ($views_any_workspace) {
        $permissions = \array_unique([...$item->getPermissions(), 'view any workspace']);
      }
      else {
        continue;
      }
      $calculated_permissions->addItem(
        new CalculatedPermissionsItem(
          permissions: $permissions,
          isAdmin: FALSE,
          scope: $item->getScope(),
          identifier: $item->getIdentifier(),
        ),
        overwrite: TRUE,
      );
    }
  }

  /**
   * Whether the token's user holds "administer workspaces" through a role.
   *
   * Reads the roles, not the calculated items: Simple OAuth's intersection
   * removes the permission, and nothing fixes which policy runs first.
   */
  private function subjectAdministersWorkspaces(TokenAuthUserInterface $account, RefinableCalculatedPermissionsInterface $calculated_permissions): bool {
    $roles = $this->entityTypeManager->getStorage('user_role')
      ->loadMultiple($account->getSubject()->getRoles());
    foreach ($roles as $role) {
      \assert($role instanceof RoleInterface);
      $calculated_permissions->addCacheableDependency($role);
      if ($role->hasPermission('administer workspaces')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getPersistentCacheContexts(): array {
    return ['oauth2_scopes'];
  }

}
