import { Drupal, isolatedPerTestSnapshot } from '@drupal/playwright';

import { Ai } from '../objects/Ai.js';
import { Canvas } from '../objects/Canvas.js';
import { setupSite } from '../setup.js';

import type { BrowserContext, Page } from '@playwright/test';

export type SessionOptions = {
  username: string;
  roles: string[];
  // A role to create first, for a user whose permissions no existing role has.
  newRole?: { name: string; permissions: string[] };
};

export type Session = { page: Page; drupal: Drupal; canvas: Canvas };

export type CreateSession = (options: SessionOptions) => Promise<Session>;

/**
 * Gives each test a pristine Canvas site, restored from a per-worker snapshot.
 *
 * Each worker installs Drupal and `modules`, and runs setupSite() once, then
 * snapshots the site. The snapshot is restored before each test, so no state
 * leaks between tests. `modules` and `enableTestExtensions` are worker-scoped
 * options: specs using different values run in separate workers, each with its
 * own snapshot.
 *
 * `modules` defaults to Canvas. A spec's own value replaces the default, so it
 * must include `canvas` unless one of its modules depends on Canvas.
 *
 * @drupal/playwright treats equal `modules` arrays as the same value, in any
 * order, so spec files with the same modules share workers and snapshots.
 *
 * Requires an sqlite DRUPAL_TEST_DB_URL. Set DRUPAL_TEST_SNAPSHOT_CACHE=1 to
 * reuse snapshots across runs.
 *
 * @see https://www.npmjs.com/package/@drupal/playwright#isolated-per-test-with-a-snapshot
 */
export const isolatedPerTest = isolatedPerTestSnapshot.extend<{
  canvas: Canvas;
  ai: Ai;
  createSession: CreateSession;
}>({
  modules: ['canvas'],
  // Runs once per worker, on a page that is closed before the snapshot is
  // taken. @drupal/playwright has already applied `enableTestExtensions` and
  // installed `modules`.
  setup: [
    async ({}, use) => {
      await use(async ({ drupal }) => {
        await setupSite({ drupal });
      });
    },
    { scope: 'worker' },
  ],
  canvas: [
    async ({ drupal }, use) => {
      const canvas = new Canvas({ drupal });
      await use(canvas);
    },
    { auto: true },
  ],
  ai: [
    async ({ page }, use) => {
      const ai = new Ai({ page });
      await use(ai);
    },
    { auto: true },
  ],
  // Logs another user in, in a browser context of their own, so that two
  // sessions stay logged in side by side. The password is the username.
  createSession: async ({ browser, drupal, baseURL }, use) => {
    const contexts: BrowserContext[] = [];
    await use(async ({ username, roles, newRole }) => {
      const context = await browser.newContext({
        baseURL,
        ignoreHTTPSErrors: true,
      });
      contexts.push(context);
      const page = await context.newPage();
      const sessionDrupal = new Drupal({ page, drupalSite: drupal.drupalSite });
      await sessionDrupal.setTestCookie();
      await sessionDrupal.loginAsAdmin();
      if (newRole) {
        await sessionDrupal.createRole({ name: newRole.name });
        await sessionDrupal.addPermissions({
          role: newRole.name,
          permissions: newRole.permissions,
        });
      }
      await sessionDrupal.createUser({
        email: `${username}@example.com`,
        username,
        password: username,
        roles,
      });
      await sessionDrupal.logout();
      await sessionDrupal.login({ username, password: username });
      return {
        page,
        drupal: sessionDrupal,
        canvas: new Canvas({ drupal: sessionDrupal }),
      };
    });
    await Promise.all(contexts.map((context) => context.close()));
  },
});
