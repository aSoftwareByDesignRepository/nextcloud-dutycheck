// @ts-check
/**
 * FOCUS_PRESERVATION_CONTRACT — dutycheck permanent harness.
 *
 * The roster Week view rebuilds asynchronously. This spec activates that
 * surface so the shared focus-rescue observer is installed, then uses DOM
 * surgery (clone -> wipe -> re-add) to exercise the same rescue machinery a
 * real week re-render relies on.
 *
 * Class refs: focus_loss_on_rebuild, focus_steal_after_leave,
 * interim_decoy_ends_rescue, landmark_uniqueness.
 */
import { test, expect } from '@playwright/test'
import { createRequire } from 'node:module'
import { plannerCredsCandidates, loginWithFallback } from './helpers/auth.js'

const require = createRequire(import.meta.url)
const {
	assertRebuildPreservesFocus,
	assertLeaveThenWipeDoesNotSteal,
	assertInterimDecoyDoesNotEndRescue,
	assertUniqueLandmarks,
} = require('../../../_shared/e2e/focus-preservation-contract.js')

// Prefer a control inside the async Week panel (empty/error states always
// render one). The view toggle is the fallback for data-filled weeks whose
// tables intentionally contain no row actions. Broad descendant selectors are
// unsuitable here: hidden quick-start/setup CTAs remain in #dc-main-content.
const TARGET = '#dc-roster-week-panel button, #dc-roster-view-week'
const SURGERY_CONTAINER = `a.closest('ul, ol, tbody, [role="list"], [role="group"], form, .dc-card, .dc-section, .dc-roster-empty-panel, .dc-week-section') || a.parentElement`
const REBUILD = `(() => {
	const a = document.activeElement;
	const container = ${SURGERY_CONTAINER};
	const clone = container.cloneNode(true);
	container.replaceWith(clone);
	return true;
})()`

test.describe('FOCUS_PRESERVATION_CONTRACT', () => {
	test.beforeEach(async ({ page }) => {
		await page.goto('/apps/dutycheck/roster', { waitUntil: 'domcontentloaded' })
		if (!await page.locator('#dc-main-content').isVisible().catch(() => false)) {
			const candidates = plannerCredsCandidates()
			test.skip(candidates.length === 0, 'Requires planner credentials or a valid planner storageState')
			await loginWithFallback(page, candidates)
			await page.goto('/apps/dutycheck/roster', { waitUntil: 'domcontentloaded' })
		}
		await page.waitForSelector('#dc-main-content', { state: 'visible', timeout: 30_000 })
		await expect(page.locator('#dc-roster-view-week')).toBeVisible({ timeout: 30_000 })
		// Activation is part of the surface contract: roster.js installs the
		// shared observer exactly when the async Week view is entered.
		await page.locator('#dc-roster-view-week').click()
		await expect(page.locator('#dc-roster-week-panel')).toBeVisible()
		await page.waitForTimeout(300)
	})

	test('rebuild under focus rescues to rebuilt equivalent (never body)', async ({ page }) => {
		await assertRebuildPreservesFocus(page, {
			target: TARGET,
			rebuild: () => page.evaluate(REBUILD),
		})
	})

	test('genuine leave then wipe does not steal focus back', async ({ page }) => {
		await assertLeaveThenWipeDoesNotSteal(page, {
			target: TARGET,
			leave: async () => {
				// Trusted gesture on neutral NC chrome (top-left header area).
				await page.mouse.click(10, 8)
				await page.waitForTimeout(150)
			},
			rebuild: () => page.evaluate(REBUILD),
		})
	})

	test('interim decoy inside wiped hood does not end the rescue', async ({ page }) => {
		const sig = await page.evaluate(`(() => {
			const el = document.querySelector(${JSON.stringify(TARGET)});
			if (!el) return null;
			el.focus();
			return el.getAttribute('aria-label') || (el.textContent || '').trim().slice(0, 80);
		})()`)
		test.skip(!sig, 'no focusable target in main content')

		await assertInterimDecoyDoesNotEndRescue(page, {
			target: TARGET,
			wipe: () => page.evaluate(`(() => {
				const a = document.activeElement;
				const container = ${SURGERY_CONTAINER};
				window.__probeClone = container.cloneNode(true);
				window.__probeContainer = container;
				container.textContent = '';
				return true;
			})()`),
			paintInterim: () => page.evaluate(`(() => {
				const decoy = document.createElement('button');
				decoy.textContent = 'Loading…';
				decoy.setAttribute('aria-label', 'probe decoy');
				window.__probeContainer.appendChild(decoy);
				return true;
			})()`),
			rebuild: () => page.evaluate(`(() => {
				window.__probeContainer.replaceChildren(...window.__probeClone.childNodes);
				return true;
			})()`),
			expectSignature: sig,
		})
	})

	test('landmark uniqueness: no in-app banner, no top-level <footer>', async ({ page }) => {
		await assertUniqueLandmarks(page)
	})
})
