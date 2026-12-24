// @ts-check
/**
 * Atlas POLICY ≥3.5.17 — rendered reproof for the agent-auth destructive
 * confirmation copy contract (destructive_confirm_copy_mismatch phase2).
 *
 * The same native dialog is reused for three different destructive actions.
 * These legs prove the visible h3, the dialog's aria-labelledby accessible
 * name source, the body copy, and the danger button all agree for:
 *   - rotate token
 *   - revoke token
 *   - revoke webhook endpoint
 * Each action is cancelled once with zero mutation requests/state change,
 * then confirmed only against fixtures owned by this spec and re-read for a
 * durable postcondition. Raw token secrets are compared in memory only —
 * never written to logs, screenshots-as-text, or proof JSON.
 */
import { test, expect } from '@playwright/test'
import { execSync } from 'child_process'
import { mkdirSync, writeFileSync } from 'fs'
import { dirname, resolve } from 'path'
import { fileURLToPath } from 'url'
import { credsFromEnv, login } from './helpers/auth.js'

const AGENT_URL = '/apps/dutycheck/settings/agent'
const RUN = `duc-agent-e2e-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`
const ARTIFACT_ROOT = resolve(
	dirname(fileURLToPath(import.meta.url)),
	'../../../../../.cursor/atlas-farm-v3/artifacts/dutycheck',
)
const CRAFT_DIR = resolve(ARTIFACT_ROOT, 'craft/web')
const PROOF_DIR = resolve(ARTIFACT_ROOT, 'proofs/agent-auth-confirm-copy-phase2')
const WEBHOOK_URL = `https://1.1.1.1/${RUN}`

/** @type {Array<Record<string, unknown>>} */
const proofLegs = []

function craftStamp() {
	return new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z')
}

/** @param {import('@playwright/test').Page} page @param {string} slug */
async function craftShot(page, slug) {
	mkdirSync(CRAFT_DIR, { recursive: true })
	const dest = resolve(CRAFT_DIR, `dc-agent-destructive-${slug}-${craftStamp()}.png`)
	await page.screenshot({ path: dest, fullPage: false })
	console.log(`craft: ${dest}`)
	return dest
}

const DB_CONTAINER = process.env.NC_DB_CONTAINER || 'nextcloud-mariadb'
const DB_USER = process.env.NC_DB_USER || 'nextcloud'
const DB_PASS = process.env.NC_DB_PASS || 'nextcloud_password'
const DB_NAME = process.env.NC_DB_NAME || 'nextcloud'

function db(sql) {
	return execSync(
		`docker exec ${DB_CONTAINER} mariadb -u ${DB_USER} -p${DB_PASS} ${DB_NAME} -N -e "${sql}"`,
		{ encoding: 'utf8' },
	).trim()
}

function sqlCount(sql) {
	const out = db(sql)
	return Number.parseInt(out || '0', 10) || 0
}

/** Session+CSRF JSON helper bound to the browser context. */
async function agentApi(page, method, path, body) {
	const rt = await page.evaluate(() => window.OC?.requestToken || '')
	const init = {
		method,
		headers: { 'requesttoken': rt, 'Content-Type': 'application/json' },
	}
	if (body !== undefined) {
		init.data = body
	}
	const res = await page.request.fetch(`/apps/dutycheck${path}`, init)
	return { status: res.status(), json: await res.json().catch(() => ({})) }
}

function cleanupFixtures() {
	const idsCsv = db(`SELECT GROUP_CONCAT(id) FROM oc_dc_agent_tokens WHERE label LIKE '${RUN}-%'`) || ''
	const tokenCountBefore = sqlCount(`SELECT COUNT(*) FROM oc_dc_agent_tokens WHERE label LIKE '${RUN}-%'`)
	const webhookCountBefore = sqlCount(`SELECT COUNT(*) FROM oc_dc_agent_webhooks WHERE url LIKE 'https://1.1.1.1/${RUN}%'`)
	let auditCountBefore = 0
	if (idsCsv) {
		auditCountBefore = sqlCount(`SELECT COUNT(*) FROM oc_dc_agent_audit WHERE token_id IN (${idsCsv})`)
		db(`DELETE FROM oc_dc_agent_audit WHERE token_id IN (${idsCsv})`)
	}
	db(`DELETE FROM oc_dc_agent_tokens WHERE label LIKE '${RUN}-%'`)
	db(`DELETE FROM oc_dc_agent_webhooks WHERE url LIKE 'https://1.1.1.1/${RUN}%'`)
	const residualTokens = sqlCount(`SELECT COUNT(*) FROM oc_dc_agent_tokens WHERE label LIKE '${RUN}-%'`)
	const residualWebhooks = sqlCount(`SELECT COUNT(*) FROM oc_dc_agent_webhooks WHERE url LIKE 'https://1.1.1.1/${RUN}%'`)
	const residualAudits = idsCsv ? sqlCount(`SELECT COUNT(*) FROM oc_dc_agent_audit WHERE token_id IN (${idsCsv})`) : 0
	return {
		tokenCountBefore,
		webhookCountBefore,
		auditCountBefore,
		residualTokens,
		residualWebhooks,
		residualAudits,
	}
}

/**
 * Machine-readable copy proof. Assert the aria-labelledby id/source in the
 * DOM AND Chromium's native accessibility-tree name for the same dialog —
 * a visual-only h3 or a hand-computed label would not prove what assistive
 * technology actually exposes.
 */
async function readDialogCopy(page) {
	const copy = await page.locator('#dc-agent-revoke-dialog').evaluate((dlg) => {
		const heading = dlg.querySelector('#dc-agent-revoke-h')
		const refs = (dlg.getAttribute('aria-labelledby') || '').split(/\s+/).filter(Boolean)
		const ariaText = refs.map((id) => (document.getElementById(id)?.textContent || '').trim()).join(' ').trim()
		return {
			visibleHeading: (heading?.textContent || '').trim(),
			ariaLabelledby: dlg.getAttribute('aria-labelledby') || '',
			ariaAccessibleNameSource: ariaText,
			bodyText: (dlg.querySelector('#dc-agent-revoke-text')?.textContent || '').trim(),
			confirmText: (dlg.querySelector('#dc-agent-revoke-confirm')?.textContent || '').trim(),
			dialogHtml: dlg.outerHTML,
		}
	})
	const client = await page.context().newCDPSession(page)
	const doc = await client.send('DOM.getDocument')
	const query = await client.send('DOM.querySelector', {
		nodeId: doc.root.nodeId,
		selector: '#dc-agent-revoke-dialog',
	})
	const described = await client.send('DOM.describeNode', { nodeId: query.nodeId })
	const axTree = await client.send('Accessibility.getFullAXTree')
	const axNode = (axTree.nodes || []).find((node) => node.backendDOMNodeId === described.node.backendNodeId)
	const labelledbyProperty = (axNode?.properties || []).find((prop) => prop.name === 'labelledby')
	copy.nativeAccessibilityRole = axNode?.role?.value || ''
	copy.nativeAccessibleName = axNode?.name?.value || ''
	copy.nativeLabelledbyTexts = (labelledbyProperty?.value?.relatedNodes || []).map((node) => node.text || '')
	return copy
}

async function assertOpenCopy(page, action, expected) {
	const dlg = page.locator('#dc-agent-revoke-dialog')
	await expect(dlg).toBeVisible()
	const copy = await readDialogCopy(page)
	expect(copy.visibleHeading, `${action}: visible destructive heading`).toBe(expected.title)
	expect(copy.ariaLabelledby, `${action}: dialog aria-labelledby points at the h3`).toBe('dc-agent-revoke-h')
	expect(copy.ariaAccessibleNameSource, `${action}: aria-labelledby accessible name source`).toBe(expected.title)
	expect(copy.nativeAccessibilityRole, `${action}: native accessibility role`).toBe('dialog')
	expect(copy.nativeAccessibleName, `${action}: native accessibility-tree accessible name`).toBe(expected.title)
	expect(copy.nativeLabelledbyTexts, `${action}: native labelledby resolves to the same h3 copy`).toEqual([expected.title])
	expect(copy.bodyText, `${action}: body copy names the same action and fixture`).toBe(expected.body)
	expect(copy.confirmText, `${action}: danger button agrees with the action`).toBe(expected.button)
	return copy
}

test.describe('agent destructive confirmation copy — rendered reproof', () => {
	test.skip(!process.env.NC_ADMIN_USER, 'Requires NC_ADMIN_USER / NC_ADMIN_PASS')
	test.setTimeout(120_000)

	test.afterAll(() => {
		const cleanup = cleanupFixtures()
		mkdirSync(PROOF_DIR, { recursive: true })
		const proofPath = resolve(PROOF_DIR, `agent-destructive-confirm-proof-${craftStamp()}.json`)
		writeFileSync(proofPath, JSON.stringify({
			app: 'dutycheck',
			spec: 'tests/e2e/atlas-agent-destructive-confirm.spec.js',
			run: RUN,
			ts: craftStamp(),
			webhookUrlShape: 'https://1.1.1.1/<run> (public-IP fixture; never delivery-tested)',
			secretHandling: 'raw token secrets compared in memory only; no secret material is written to this proof',
			legs: proofLegs,
			cleanup,
		}, null, 2))
		console.log(`proof-json: ${proofPath}`)
	})

	test('rotate token, revoke token, and revoke webhook dialogs expose action-specific visible+aria copy with durable postconditions', async ({ page }) => {
		const rotateLabel = `${RUN}-rotate`
		const revokeLabel = `${RUN}-revoke`

		await login(page, credsFromEnv('ADMIN'))
		await page.goto(AGENT_URL, { waitUntil: 'domcontentloaded' })
		await expect(page.locator('#dc-agent-access')).toBeVisible()

		// Owned fixtures: two scoped tokens plus one webhook endpoint. The
		// webhook target is a public-IP https URL and is never test-fired, so
		// the fixture creates no external delivery side effect.
		const rotateMint = await agentApi(page, 'POST', '/agent/v1/tokens', { label: rotateLabel, preset: 'act' })
		expect(rotateMint.status, 'rotate fixture mint status').toBe(201)
		const revokeMint = await agentApi(page, 'POST', '/agent/v1/tokens', { label: revokeLabel, preset: 'act' })
		expect(revokeMint.status, 'revoke fixture mint status').toBe(201)
		const webhookCreate = await agentApi(page, 'POST', '/agent/v1/webhooks', {
			url: WEBHOOK_URL,
			events: ['webhook.test'],
		})
		expect(webhookCreate.status, 'webhook fixture create status').toBe(201)

		const rotateId = rotateMint.json.token?.id
		const revokeId = revokeMint.json.token?.id
		const webhookId = webhookCreate.json.webhook?.id
		expect(rotateId).toBeTruthy()
		expect(revokeId).toBeTruthy()
		expect(webhookId).toBeTruthy()
		const originalRotateSecret = String(rotateMint.json.secret || '')
		expect(originalRotateSecret).toMatch(/^ckst_dutycheck_/)

		// Attach the destructive-mutation observer only after fixture creation:
		// cancel legs may then assert an exact zero without conflating setup POSTs.
		/** @type {string[]} */
		const destructiveRequests = []
		page.on('request', (request) => {
			const url = request.url()
			const tokenMutation = request.method() === 'POST' && /\/agent\/v1\/tokens\/\d+\/(rotate|revoke)(?:\?|$)/.test(url)
			const webhookMutation = request.method() === 'DELETE' && /\/agent\/v1\/webhooks\/\d+(?:\?|$)/.test(url)
			if (tokenMutation || webhookMutation) {
				destructiveRequests.push(`${request.method()} ${url}`)
			}
		})

		await page.reload({ waitUntil: 'domcontentloaded' })
		const rotateRow = page.locator(`#dc-agent-tbody tr[data-token-id="${rotateId}"]`)
		const revokeRow = page.locator(`#dc-agent-tbody tr[data-token-id="${revokeId}"]`)
		const webhookRow = page.locator(`#dc-agent-webhook-tbody tr[data-webhook-id="${webhookId}"]`)
		await expect(rotateRow).toHaveCount(1)
		await expect(revokeRow).toHaveCount(1)
		await expect(webhookRow).toHaveCount(1)

		const rotateExpected = {
			title: 'Rotate token?',
			body: `Rotate "${rotateLabel}"? The old token stops working within a minute — you will get a new one.`,
			button: 'Rotate',
		}
		const revokeExpected = {
			title: 'Revoke token?',
			body: `Revoke "${revokeLabel}"? AI clients using it stop working within a minute.`,
			button: 'Revoke',
		}
		const webhookExpected = {
			title: 'Revoke webhook endpoint?',
			body: `Stop notifications to "${WEBHOOK_URL}"? Pending events are dropped — your AI can register a new endpoint any time.`,
			button: 'Revoke',
		}

		// ── rotate token: cancel-no-mutation, then durable rotation ──
		await rotateRow.locator('.dc-agent-rotate').click()
		const rotateCancelCopy = await assertOpenCopy(page, 'rotate token cancel', rotateExpected)
		const rotatePng = await craftShot(page, 'rotate-open')
		await page.locator('#dc-agent-revoke-cancel').click()
		await expect(page.locator('#dc-agent-revoke-dialog')).not.toBeVisible()
		let tokensAfterCancel = await agentApi(page, 'GET', '/agent/v1/tokens')
		expect(tokensAfterCancel.json.tokens.find((t) => String(t.id) === String(rotateId))?.state).toBe('active')
		expect(destructiveRequests.filter((r) => r.includes(`/agent/v1/tokens/${rotateId}/rotate`)), 'rotate cancel sends no mutation').toEqual([])
		proofLegs.push({
			action: 'rotate_token', phase: 'cancel', copy: rotateCancelCopy, png: rotatePng,
			mutationRequests: [], stateAfterCancel: 'active',
		})

		await rotateRow.locator('.dc-agent-rotate').click()
		const rotateConfirmCopy = await assertOpenCopy(page, 'rotate token confirm', rotateExpected)
		const rotateResponsePromise = page.waitForResponse((r) => r.url().includes(`/agent/v1/tokens/${rotateId}/rotate`) && r.request().method() === 'POST')
		await page.locator('#dc-agent-revoke-confirm').click()
		const rotateResponse = await rotateResponsePromise
		expect(rotateResponse.status(), 'rotate mutation status').toBe(201)
		await expect(page.locator('#dc-agent-secret-dialog')).toBeVisible()
		const rotatedSecret = await page.locator('#dc-agent-secret').inputValue()
		expect(rotatedSecret).toMatch(/^ckst_dutycheck_/)
		expect(rotatedSecret === originalRotateSecret, 'rotated secret differs from the original').toBe(false)
		const rotateSecretChanged = rotatedSecret !== originalRotateSecret
		await page.locator('#dc-agent-secret-close').click()
		const tokensAfterRotate = await agentApi(page, 'GET', '/agent/v1/tokens')
		const rotateRows = (tokensAfterRotate.json.tokens || []).filter((t) => t.label === rotateLabel)
		const oldRotateRow = rotateRows.find((t) => String(t.id) === String(rotateId))
		const replacementRotateRow = rotateRows.find((t) => String(t.id) !== String(rotateId) && t.state === 'active')
		expect(oldRotateRow?.state, 'old token is durably revoked after rotation').toBe('revoked')
		expect(replacementRotateRow, 'replacement token is durably active after rotation').toBeTruthy()
		expect(destructiveRequests.filter((r) => r.includes(`/agent/v1/tokens/${rotateId}/rotate`))).toHaveLength(1)
		proofLegs.push({
			action: 'rotate_token', phase: 'confirm', copy: rotateConfirmCopy, png: rotatePng,
			confirmStatus: rotateResponse.status(),
			durablePostcondition: {
				oldTokenState: oldRotateRow?.state,
				replacementTokenActive: Boolean(replacementRotateRow),
				replacementTokenIdDifferent: replacementRotateRow ? String(replacementRotateRow.id) !== String(rotateId) : false,
				secretChanged: rotateSecretChanged,
			},
		})

		// ── revoke token: cancel-no-mutation, then durable revocation ──
		await revokeRow.locator('.dc-agent-revoke').click()
		const revokeCancelCopy = await assertOpenCopy(page, 'revoke token cancel', revokeExpected)
		const revokePng = await craftShot(page, 'revoke-token-open')
		await page.locator('#dc-agent-revoke-cancel').click()
		await expect(page.locator('#dc-agent-revoke-dialog')).not.toBeVisible()
		tokensAfterCancel = await agentApi(page, 'GET', '/agent/v1/tokens')
		expect(tokensAfterCancel.json.tokens.find((t) => String(t.id) === String(revokeId))?.state).toBe('active')
		expect(destructiveRequests.filter((r) => r.includes(`/agent/v1/tokens/${revokeId}/revoke`)), 'token revoke cancel sends no mutation').toEqual([])
		proofLegs.push({
			action: 'revoke_token', phase: 'cancel', copy: revokeCancelCopy, png: revokePng,
			mutationRequests: [], stateAfterCancel: 'active',
		})

		await revokeRow.locator('.dc-agent-revoke').click()
		const revokeConfirmCopy = await assertOpenCopy(page, 'revoke token confirm', revokeExpected)
		const revokeResponsePromise = page.waitForResponse((r) => r.url().includes(`/agent/v1/tokens/${revokeId}/revoke`) && r.request().method() === 'POST')
		await page.locator('#dc-agent-revoke-confirm').click()
		const revokeResponse = await revokeResponsePromise
		expect(revokeResponse.status(), 'token revoke mutation status').toBe(200)
		const tokensAfterRevoke = await agentApi(page, 'GET', '/agent/v1/tokens')
		expect(tokensAfterRevoke.json.tokens.find((t) => String(t.id) === String(revokeId))?.state).toBe('revoked')
		await expect(page.locator(`#dc-agent-tbody tr[data-token-id="${revokeId}"]`)).toHaveClass(/dc-agent-row--inactive/)
		await expect(page.locator(`#dc-agent-tbody tr[data-token-id="${revokeId}"] .dc-agent-revoke`)).toHaveCount(0)
		expect(destructiveRequests.filter((r) => r.includes(`/agent/v1/tokens/${revokeId}/revoke`))).toHaveLength(1)
		proofLegs.push({
			action: 'revoke_token', phase: 'confirm', copy: revokeConfirmCopy, png: revokePng,
			confirmStatus: revokeResponse.status(),
			durablePostcondition: {
				tokenState: tokensAfterRevoke.json.tokens.find((t) => String(t.id) === String(revokeId))?.state,
				rowInactive: true,
				actionButtonsRemoved: true,
			},
		})

		// ── revoke webhook endpoint: cancel-no-mutation, then durable revocation ──
		await webhookRow.locator('.dc-agent-webhook-revoke').click()
		const webhookCancelCopy = await assertOpenCopy(page, 'webhook revoke cancel', webhookExpected)
		const webhookPng = await craftShot(page, 'revoke-webhook-open')
		await page.locator('#dc-agent-revoke-cancel').click()
		await expect(page.locator('#dc-agent-revoke-dialog')).not.toBeVisible()
		const webhooksAfterCancel = await agentApi(page, 'GET', '/agent/v1/webhooks')
		expect(webhooksAfterCancel.json.webhooks.find((w) => String(w.id) === String(webhookId))?.state).toBe('active')
		expect(destructiveRequests.filter((r) => r.includes(`/agent/v1/webhooks/${webhookId}`)), 'webhook cancel sends no mutation').toEqual([])
		proofLegs.push({
			action: 'revoke_webhook', phase: 'cancel', copy: webhookCancelCopy, png: webhookPng,
			mutationRequests: [], stateAfterCancel: 'active',
		})

		await webhookRow.locator('.dc-agent-webhook-revoke').click()
		const webhookConfirmCopy = await assertOpenCopy(page, 'webhook revoke confirm', webhookExpected)
		const webhookResponsePromise = page.waitForResponse((r) => r.url().includes(`/agent/v1/webhooks/${webhookId}`) && r.request().method() === 'DELETE')
		await page.locator('#dc-agent-revoke-confirm').click()
		const webhookResponse = await webhookResponsePromise
		expect(webhookResponse.status(), 'webhook revoke mutation status').toBe(200)
		const webhooksAfterRevoke = await agentApi(page, 'GET', '/agent/v1/webhooks')
		expect(webhooksAfterRevoke.json.webhooks.find((w) => String(w.id) === String(webhookId))?.state).toBe('revoked')
		await expect(page.locator(`#dc-agent-webhook-tbody tr[data-webhook-id="${webhookId}"]`)).toHaveClass(/dc-agent-row--inactive/)
		await expect(page.locator(`#dc-agent-webhook-tbody tr[data-webhook-id="${webhookId}"] .dc-agent-webhook-revoke`)).toHaveCount(0)
		expect(destructiveRequests.filter((r) => r.includes(`/agent/v1/webhooks/${webhookId}`))).toHaveLength(1)
		const afterPng = await craftShot(page, 'postconditions')
		proofLegs.push({
			action: 'revoke_webhook', phase: 'confirm', copy: webhookConfirmCopy, png: webhookPng,
			afterPng,
			confirmStatus: webhookResponse.status(),
			durablePostcondition: {
				webhookState: webhooksAfterRevoke.json.webhooks.find((w) => String(w.id) === String(webhookId))?.state,
				rowInactive: true,
				actionButtonsRemoved: true,
			},
		})
	})
})
