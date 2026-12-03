import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { skipReason, withEditor, tab, setView, previewReady, saveAndWait } from './harness.mjs';
import { banner } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };

const mail = (...lines) => [...banner('Mail', true), '', ...banner('Delivery', false), ...lines].join('\n') + '\n';

/** default.env has no line for DELIVERY_PORT (a vault from before default.env listed every variable). */
function legacyVault(dir) {
  fs.writeFileSync(path.join(dir, 'default.env'), mail('# Service host', 'DELIVERY_HOST=default.example.test', '# Connection retries', 'DELIVERY_RETRIES=3'));
  fs.writeFileSync(path.join(dir, 'production.env'), mail('DELIVERY_HOST=prod.example.test', '# Connection port', 'DELIVERY_PORT=25', 'DELIVERY_RETRIES=5'));
  fs.writeFileSync(path.join(dir, '.gitignore'), '*.decrypt.key\n*.bak\n.vault-*\n');
}

const read = (dir, file) => fs.readFileSync(path.join(dir, file), 'utf8');

async function setValue(page, name, column, value) {
  await tab(page, 'All');
  await page.click(`td[data-name="${name}"][data-col="${column}"] .val`);
  await page.waitForSelector('input[aria-label^="Value of"]');
  await page.$eval('input[aria-label^="Value of"]', (n) => n.select());
  await page.type('input[aria-label^="Value of"]', value);
  await page.keyboard.press('Enter');
}

test('Synchronise all layers adds the placeholders to default.env', { skip }, async () => {
  await withEditor(legacyVault, size, async ({ page, dir }) => {
    await setView(page, 'structure');
    await page.waitForSelector('.drift-sync');
    const warnings = await page.$$eval('.drift-list li', (n) => n.map((li) => li.textContent));
    assert.ok(warnings.includes('DELIVERY_PORT is missing from default.env'), warnings.join('; '));

    await page.click('.drift-sync');
    await previewReady(page);
    await saveAndWait(page);

    const lines = read(dir, 'default.env').split('\n');
    const retries = lines.indexOf('DELIVERY_RETRIES=3');
    // the canonical order is the one of the layers merged: PORT comes after the key that precedes it in production
    assert.equal(lines[lines.indexOf('DELIVERY_HOST=default.example.test') + 1], '# Connection port');
    assert.equal(lines[lines.indexOf('# Connection port') + 1], '# DELIVERY_PORT=');
    assert.equal(lines[lines.indexOf('# DELIVERY_PORT=') + 1], '# Connection retries');
    assert.ok(retries > lines.indexOf('# DELIVERY_PORT='));
    assert.match(read(dir, 'production.env'), /DELIVERY_PORT=25/);
    await page.waitForFunction(() => !document.querySelector('.drift-sync'));
  });
});

test('a variable added with a value only in production gets its placeholder in default.env, and Remove everywhere drops it', { skip }, async () => {
  await withEditor(legacyVault, size, async ({ page, dir }) => {
    page.on('dialog', (dialog) => dialog.dismiss()); // keep the variable in the layout when asked

    await page.click('#add-btn');
    await page.type('#add-name', 'DELIVERY_NEW');
    await page.$eval('#add-section', (select) => {
      const option = [...select.options].find((o) => o.textContent === 'Mail / Delivery');
      select.value = option.value;
    });
    await page.click('#add-form button[type=submit]');
    await page.waitForFunction(() => document.querySelector('th.name[data-name="DELIVERY_NEW"]'));
    await setValue(page, 'DELIVERY_NEW', 'production', 'fresh');
    await previewReady(page);
    await saveAndWait(page);

    assert.match(read(dir, 'production.env'), /DELIVERY_NEW=fresh\n/);
    const lines = read(dir, 'default.env').split('\n');
    assert.equal(lines[lines.indexOf('DELIVERY_RETRIES=3') + 1], '# DELIVERY_NEW=');
    assert.ok(!lines.some((line) => line.startsWith('DELIVERY_NEW=')));

    // remove everywhere: the last definition goes, so does the placeholder
    await tab(page, 'All');
    await page.evaluate(() => document.querySelector('th.name[data-name="DELIVERY_NEW"] .menu-trigger, th.name[data-name="DELIVERY_NEW"] button')?.click());
    await page.evaluate(() => [...document.querySelectorAll('th.name[data-name="DELIVERY_NEW"] .action-popover button')].find((b) => b.textContent === 'Remove everywhere').click());
    await previewReady(page);
    await saveAndWait(page);

    assert.ok(!read(dir, 'production.env').includes('DELIVERY_NEW'));
    assert.ok(!read(dir, 'default.env').includes('DELIVERY_NEW'));
  });
});
