// Headings and separators inside a group: the web client keeps them untouched (PR E builds their UI): the grid lists the keys, the
// Structure tree has no row for them, and a structure save writes them back into every layer by the per-layer rule.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { skipReason, withEditor, setView, groupMenu, previewReady, saveAndWait, fullTree } from './harness.mjs';
import { banner } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };
const BAR = '#'.repeat(60);
const heading = (title) => banner(title, false)[1];

function headingVault(dir) {
  const layer = (...parts) => parts.join('\n') + '\n';
  fs.writeFileSync(path.join(dir, 'default.env'), layer(
    ...banner('Mail', true), '',
    'MAIL_HOST=smtp.example.test', 'MAIL_PORT=25', '',
    heading('Login'), 'MAIL_USER=user', 'MAIL_PASS=pass', '',
    BAR, '',
    heading('Tuning'), 'MAIL_TIMEOUT=30',
  ));
  fs.writeFileSync(path.join(dir, 'production.env'), layer(
    ...banner('Mail', true), '',
    heading('Tuning'), 'MAIL_TIMEOUT=60',
  ));
}

test('headings and separators stay in the files, the grid and the tree skip them, and a note save keeps them in every layer', { skip }, async () => {
  await withEditor(headingVault, size, async ({ page, dir }) => {
    const names = await page.$$eval('th.name[data-name]', (nodes) => nodes.map((n) => n.dataset.name));
    assert.deepEqual(names, ['MAIL_HOST', 'MAIL_PORT', 'MAIL_USER', 'MAIL_PASS', 'MAIL_TIMEOUT']);

    await setView(page, 'structure');
    assert.deepEqual(await fullTree(page), [[1, 'Mail'], [2, 'MAIL_HOST'], [2, 'MAIL_PORT'], [2, 'MAIL_USER'], [2, 'MAIL_PASS'], [2, 'MAIL_TIMEOUT']]);

    await groupMenu(page, 'Mail', 'Edit note');
    await page.waitForSelector('textarea[aria-label="Note of Mail"]');
    await page.$eval('textarea[aria-label="Note of Mail"]', (node) => {
      node.value = 'Outgoing mail';
      node.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await page.keyboard.down('Control');
    await page.keyboard.press('Enter');
    await page.keyboard.up('Control');

    await previewReady(page);
    await saveAndWait(page);
    const defaults = fs.readFileSync(path.join(dir, 'default.env'), 'utf8');
    const production = fs.readFileSync(path.join(dir, 'production.env'), 'utf8');
    assert.ok(defaults.includes('\n' + heading('Login') + '\nMAIL_USER=user\nMAIL_PASS=pass\n\n' + BAR + '\n\n' + heading('Tuning') + '\nMAIL_TIMEOUT=30\n'), defaults);
    assert.ok(production.includes('# Outgoing mail\n\n' + heading('Tuning') + '\nMAIL_TIMEOUT=60\n'), production);
    assert.ok(!production.includes('Login'));
    assert.ok(!production.includes(BAR + '\n\n' + heading('Tuning')));
  });
});
