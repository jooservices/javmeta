import { test, expect } from '@playwright/test';
import { watch, signIn } from './helpers.mjs';

test('an admin opens every Command Center and settings page without a failed API call', async ({ page }) => {
  await signIn(page, 'admin@e2e.test');
  const problems = watch(page);
  for (const path of ['/admin', '/admin/infrastructure', '/admin/queue', '/admin/nodes', '/admin/alerts', '/admin/errors', '/admin/runs', '/admin/events', '/admin/sources', '/admin/keys', '/admin/settings', '/admin/notifications', '/admin/reports']) {
    await page.goto(path);
    await page.waitForLoadState('networkidle');
  }
  // Prometheus is not configured in this environment: the infrastructure page degrades (200), it is not an error.
  expect(problems).toEqual([]);
});

test('the infrastructure view shows current PostgreSQL role usage against its limit', async ({ page }) => {
  await signIn(page, 'admin@e2e.test');
  await page.route('**/api/v2/infrastructure', route => route.fulfill({
    json: {
      data: {
        at: '2026-12-09T00:00:00Z',
        vms: [],
        services: {},
        series: {},
        deps: {
          postgres: { conn: 50, max: 300, connXcrawler: 50, roleConn: 50, roleLimit: 200, rolePercent: 25 },
        },
        probes: {},
      },
      meta: {},
    },
  }));

  await page.goto('/admin/infrastructure');
  await expect(page.getByText('Current role: 50 / 200 connections (25% of limit)')).toBeVisible();
});
