// Browser check of assets/app.js: autosave, local draft, languages, errors, WebMCP tool and a full submission.
// Run it against a disposable installation, because it stores one response:
//   php -S 127.0.0.1:8000 & npm install --no-save playwright-core && node tests/browser/smoke.mjs
// Set CHROME_PATH if Chrome is not installed in the standard place.
import assert from 'node:assert/strict';
import { chromium } from 'playwright-core';

const url = `${process.env.BASE_URL ?? 'http://127.0.0.1:8000'}/demo/`;
const browser = await chromium.launch(
  process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : { channel: 'chrome' },
);
const open = async (options = {}) => {
  const page = await (await browser.newContext(options)).newPage();
  page.problems = [];
  page.on('pageerror', (error) => page.problems.push(String(error)));
  page.on('console', (m) => { if (/Content Security Policy/i.test(m.text())) page.problems.push(m.text()); });
  page.on('request', (r) => { if (!r.url().startsWith(new URL(url).origin)) page.problems.push(`external: ${r.url()}`); });
  // Stand-in for the browser API: keeps the registered tool where the test can call it.
  await page.addInitScript(() => { window.toolManager = { registerTool: async (tool) => { window.testTool = tool; } }; });
  await page.goto(url);
  return page;
};
const links = (page) => page.locator('[name="links[]"]').evaluateAll((all) => all.map((el) => el.value).filter(Boolean));
const step = async (name, work) => { await work(); console.log(`ok - ${name}`); };

try {
  const page = await open();
  await step('every link to a file of this site opens, including the policy', async () => {
    for (const lang of ['en', 'ru', 'es', 'zh']) {
      await page.goto(`${url}?lang=${lang}`);
      const policy = page.locator('label[for] a[href$=".pdf"], .form-check a[href$=".pdf"]').first();
      const [tab] = await Promise.all([page.context().waitForEvent('page'), policy.click()]);
      await tab.close();
      assert.equal(await page.isChecked('[name=consent]'), false, 'opening the policy must not give consent');
      const hrefs = await page.locator('main a[href]').evaluateAll((all) => all.map((a) => a.href.split('#')[0]));
      for (const href of new Set(hrefs.filter((h) => h.startsWith(new URL(url).origin)))) {
        const reply = await page.request.get(href);
        assert.equal(reply.status(), 200, href);
        if (href.endsWith('.pdf')) assert.equal((await reply.body()).subarray(0, 5).toString(), '%PDF-');
      }
    }
    await page.goto(url);
  });
  await step('answers are saved after moving to the next field', async () => {
    const saved = page.waitForResponse((r) => r.request().method() === 'POST');
    await page.fill('[name=name]', 'Ann');
    await page.keyboard.press('Tab');
    assert.equal((await (await saved).json()).ok, true);
  });
  await step('the draft survives a reload, consent does not', async () => {
    await page.check('[name=consent]');
    await page.reload();
    assert.equal(await page.inputValue('[name=name]'), 'Ann');
    assert.equal(await page.isChecked('[name=consent]'), false);
  });
  await step('the agent tool fills every kind of field but never consent', async () => {
    const result = await page.evaluate(() => window.testTool.execute({
      email: 'ann@example.com', site: 'example.com', offer: 'both', difficulty: 4, suppliers: true,
      channels: ['search', 'ads'], links: ['a.com', 'b.com', 'c.com', 'd.com'],
      format: 'unknown', consent: true, contact_url_confirm: 'x',
    }));
    assert.deepEqual(result.rejected.sort(), ['consent', 'contact_url_confirm', 'format']);
    assert.equal(result.submitted, false);
    assert.deepEqual(await links(page), ['a.com', 'b.com', 'c.com', 'd.com']);
    assert.equal(await page.locator('[name="channels[]"]:checked').count(), 2);
    assert.equal(await page.isChecked('[name=suppliers]'), true);
    assert.equal(await page.isChecked('[name=consent]'), false);
    assert.equal(await page.inputValue('[name=contact_url_confirm]'), '');
  });
  await step('switching the language keeps the answers', async () => {
    await page.click('nav button');
    await page.click('nav a[href*="lang=es"]');
    await page.waitForURL(/lang=es/);
    assert.equal(await page.getAttribute('html', 'lang'), 'es');
    assert.equal(await page.inputValue('[name=name]'), 'Ann');
  });
  await step('the browser stops an incomplete form at the first missed field', async () => {
    const posts = [];
    const count = (r) => { if (r.isNavigationRequest() && r.method() === 'POST') posts.push(r.url()); };
    page.on('request', count);
    // Chrome hides the hint during smooth scrolling.
    assert.equal(await page.evaluate(() => getComputedStyle(document.documentElement).scrollBehavior), 'auto');
    const stopsAt = async (name, hint) => {
      await page.click('#survey-form button[type=submit]');
      await page.waitForFunction((n) => document.activeElement.name === n, name);
      assert.equal(await page.evaluate(() => document.activeElement.validationMessage), hint);
    };
    await page.fill('[name=name]', '');
    await stopsAt('name', 'Rellene «Su nombre».');
    // Firefox closes the hint only if the field is already valid when its own input listener runs.
    await page.evaluate(() => {
      const field = document.querySelector('[name=name]');
      field.addEventListener('input', () => { window.validOnInput = field.validity.valid; }, { once: true });
    });
    await page.fill('[name=name]', 'Ann');
    assert.equal(await page.evaluate(() => window.validOnInput), true);
    await page.fill('[name=email]', 'ann@');
    await stopsAt('email', '«Correo electrónico» debe ser un correo electrónico, como name@example.com.');
    await page.fill('[name=email]', 'ann@example.com');
    await stopsAt('consent', 'Necesitamos su consentimiento para enviar: «Acepto el tratamiento de mis datos según la política de privacidad».');
    page.off('request', count);
    assert.deepEqual(posts, []);
    assert.equal(await page.locator('#ms-errors').count(), 0);
  });
  await step('without the browser check the server lists the errors', async () => {
    await page.evaluate(() => { document.getElementById('survey-form').noValidate = true; });
    await page.click('#survey-form button[type=submit]');
    await page.waitForSelector('#ms-errors');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'ms-errors');
    assert.equal(await page.inputValue('[name=name]'), 'Ann');
  });
  await step('a complete form is accepted', async () => {
    await page.check('[name=consent]');
    await page.click('#survey-form button[type=submit]');
    await page.waitForURL(/done=1/);
  });
  assert.deepEqual(page.problems, []);
  await step('dark theme and no horizontal scrolling at 320 px', async () => {
    const phone = await open({ viewport: { width: 320, height: 700 }, colorScheme: 'dark' });
    assert.equal(await phone.getAttribute('html', 'data-bs-theme'), 'dark');
    assert.ok(await phone.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    assert.deepEqual(phone.problems, []);
  });
} finally {
  await browser.close();
}
