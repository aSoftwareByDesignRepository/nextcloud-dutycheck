// Login as each role, dump session cookie + requesttoken for curl probes.
import { chromium } from 'playwright';
const BASE = 'http://localhost:8081';
const USERS = [
  ['mqc_admin', 'MqcAdmin!2026'],
  ['mqc_user', 'MqcUser!2026'],
  ['mqc_atk', 'MqcAtk!2026'],
];
const browser = await chromium.launch();
for (const [u, pw] of USERS) {
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="user"]', u);
  await page.fill('input[name="password"]', pw);
  await page.click('button[type="submit"]');
  await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
  const token = await page.evaluate(() => (globalThis.OC && OC.requestToken) || document.documentElement.getAttribute('data-requesttoken') || '');
  const cookies = await ctx.cookies(BASE);
  const sess = cookies.map(c => `${c.name}=${c.value}`).join('; ');
  console.log(JSON.stringify({ user: u, token, cookie: sess, url: page.url() }));
  await ctx.close();
}
await browser.close();
