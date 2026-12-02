import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { skipReason, withEditor, tab, setView, treeItems, rowMenu, activeCell, hideLayer } from './harness.mjs';
import { densityVault, largeVault, readOnlyVault } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };

/** The expected tree in document order, from the files of the vault. */
function expectedTree(dir) {
  const layout = JSON.parse(fs.readFileSync(path.join(dir, 'layout.json'), 'utf8'));
  const out = [];
  const keys = new Set();
  const walk = (items, level) => {
    for (const item of items) {
      if (item.key) { keys.add(item.key); out.push({ level, label: item.key, description: item.description ?? '', group: false }); }
      else {
        out.push({ level, label: item.name ?? item.group, description: '', group: true });
        walk(item.items, level + 1);
      }
    }
  };
  walk(layout.sections, 1);
  const free = fs.readFileSync(path.join(dir, 'default.env'), 'utf8').split('\n')
    .filter((line) => /^[A-Z_][A-Z0-9_]*=/.test(line)).map((line) => line.split('=')[0]).filter((key) => !keys.has(key));
  if (free.length) {
    out.push({ level: 1, label: 'Unassigned', description: '', group: true });
    for (const key of free) out.push({ level: 2, label: key, description: '', group: false });
  }
  return out;
}

const expandAll = (page) => page.click('#expand-all');
const status = (page) => page.$eval('#find-status', (n) => n.textContent);

test('switching views keeps the filter, a draft row, hidden layers and the focused cell', { skip }, async () => {
  await withEditor(densityVault, size, async ({ page }) => {
    await page.click('#add-btn');
    await page.type('#add-name', 'IMAGES_DRAFT');
    await page.select('#add-section', '');
    await page.click('#add-form button[type=submit]');
    await tab(page, 'All');
    await page.type('#filter', 'IMAGES');
    await hideLayer(page, 'staging.env');
    const cells = () => page.$$eval('td[data-name="IMAGES_HOST"]', (nodes) => nodes.length);
    assert.equal(await cells(), 6);
    await page.focus('td[data-name="IMAGES_HOST"][data-col="production"] .val');

    await setView(page, 'structure');
    assert.equal(await page.$eval('#grid-wrap', (n) => n.hidden), true);
    for (const id of ['#filters', '#section-tabs', '#show-comments-label']) assert.equal(await page.$eval(id, (n) => n.hidden), true, id);
    assert.equal(await page.$eval('#preview-btn', (n) => n.hidden), false);
    assert.equal(await page.$eval('#view-structure', (n) => n.getAttribute('aria-pressed')), 'true');
    // the draft is part of the tree, under Unassigned
    const items = await treeItems(page);
    assert.deepEqual(items.map((i) => i.text), ['Storage', 'Mail', 'Workers', 'Unassigned']);

    await setView(page, 'variables');
    assert.equal(await page.$eval('#filter', (n) => n.value), 'IMAGES');
    assert.equal(await page.$eval('#filters', (n) => n.hidden), false);
    assert.equal(await page.$eval('th.name[data-name="IMAGES_DRAFT"]', (n) => n.classList.contains('is-new')), true);
    assert.equal(await cells(), 6);
    assert.deepEqual(await activeCell(page), { name: 'IMAGES_HOST', col: 'production' });
  });
});

test('the first Structure visit is collapsed and the second restores the expansion', { skip }, async () => {
  await withEditor(densityVault, size, async ({ page }) => {
    await setView(page, 'structure');
    let items = await treeItems(page);
    assert.deepEqual(items.map((i) => [i.text, i.level, i.expanded]), [['Storage', 1, false], ['Mail', 1, false], ['Workers', 1, false]]);

    await page.click('[role=treeitem][data-id*="Storage"]');
    items = await treeItems(page);
    assert.deepEqual(items.map((i) => i.text), ['Storage', 'IMAGES', 'EXPORTS', 'IMPORTS', 'BACKUPS', 'Mail', 'Workers']);
    await page.click('[role=treeitem][data-id*="IMAGES"]');
    assert.equal((await treeItems(page)).length, 11);

    await setView(page, 'variables');
    await setView(page, 'structure');
    items = await treeItems(page);
    assert.equal(items.length, 11);
    assert.deepEqual(items.filter((i) => i.expanded).map((i) => i.text), ['Storage', 'IMAGES']);
  });
});

test('the tree follows the document order, with Unassigned last', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    await setView(page, 'structure');
    await expandAll(page);
    const items = await treeItems(page);
    const expected = expectedTree(dir);
    assert.ok(expected.length > 150);
    assert.deepEqual(items.map((i) => [i.level, i.text]), expected.map((e) => [e.level, e.label]));

    const labels = items.map((i) => i.text);
    // a section-level key after the subsections keeps the section indentation
    const tax = items[labels.indexOf('BILLING_TAX_MODE')];
    assert.equal(tax.level, 2);
    assert.ok(labels.indexOf('BILLING_TAX_MODE') > labels.indexOf('REFUNDS_REGION'));
    assert.equal(items[labels.indexOf('REFUNDS_REGION')].level, 3);
    assert.ok(labels.indexOf('BILLING_CURRENCY') < labels.indexOf('Gateway'));
    assert.deepEqual(labels.slice(-5), ['Unassigned', 'LEGACY_FLAG', 'OLD_ENDPOINT', 'SCRATCH_VALUE', 'TMP_DEBUG']);
    assert.equal(labels.filter((l) => l === 'Unassigned').length, 1);
  });
  // no Unassigned group when every variable has a place
  await withEditor(densityVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await expandAll(page);
    assert.ok(!(await treeItems(page)).some((i) => i.text === 'Unassigned'));
  });
});

test('the tree is keyboard operable', { skip }, async () => {
  await withEditor(densityVault, size, async ({ page }) => {
    await setView(page, 'structure');
    const focused = () => page.evaluate(() => document.activeElement?.dataset.id ?? null);
    const tabindexes = () => page.$$eval('#structure-tree [role=treeitem]', (nodes) => nodes.filter((n) => n.tabIndex === 0).length);
    assert.equal(await tabindexes(), 1);
    await page.keyboard.press('ArrowRight'); // expands the focused section
    assert.equal((await treeItems(page)).length, 7);
    await page.keyboard.press('ArrowRight'); // into its first subsection
    assert.match(await focused(), /IMAGES/);
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('ArrowDown');
    assert.equal(await focused(), 'key:IMAGES_HOST');
    await page.keyboard.press('ArrowLeft'); // a key goes to its parent
    assert.match(await focused(), /IMAGES/);
    await page.keyboard.press('ArrowLeft'); // collapses it
    assert.equal((await treeItems(page)).length, 7);
    await page.keyboard.press('End');
    assert.match(await focused(), /Workers/);
    await page.keyboard.press('Home');
    assert.match(await focused(), /Storage/);
    assert.equal(await tabindexes(), 1);
  });
});

test('Show in structure expands and focuses the key; returning focuses the same cell', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'All');
    await page.$eval('th.name[data-name="INDEX_HOST"]', (n) => n.scrollIntoView({ block: 'center' }));
    const scrollTop = await page.$eval('#grid-wrap', (n) => n.scrollTop);
    assert.ok(scrollTop > 500);
    await page.focus('td[data-name="INDEX_HOST"][data-col="production"] .val');
    await rowMenu(page, 'INDEX_HOST', 'Show in structure');

    assert.equal(await page.$eval('#structure-wrap', (n) => n.hidden), false);
    assert.equal(await page.evaluate(() => document.activeElement.dataset.id), 'key:INDEX_HOST');
    const items = await treeItems(page);
    assert.deepEqual(items.filter((i) => i.expanded).map((i) => i.text), ['Search', 'Index']);
    const inView = await page.evaluate(() => {
      const box = document.activeElement.getBoundingClientRect();
      const tree = document.querySelector('#structure-tree').getBoundingClientRect();
      return box.top >= tree.top && box.bottom <= tree.bottom;
    });
    assert.ok(inView);

    await setView(page, 'variables');
    assert.deepEqual(await activeCell(page), { name: 'INDEX_HOST', col: 'production' });
    const restored = await page.$eval('#grid-wrap', (n) => n.scrollTop);
    assert.ok(Math.abs(restored - scrollTop) <= 2, `scroll ${restored} vs ${scrollTop}`);
  });
});

test('Show in structure for a variable that is unassigned', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'Unassigned');
    await rowMenu(page, 'TMP_DEBUG', 'Show in structure');
    assert.equal(await page.evaluate(() => document.activeElement.dataset.id), 'key:TMP_DEBUG');
    assert.deepEqual((await treeItems(page)).filter((i) => i.expanded).map((i) => i.text), ['Unassigned']);
  });
});

test('after a queued move to another section the return switches the tab and focuses the same cell', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'Billing');
    await page.focus('td[data-name="GATEWAY_HOST"][data-col="production"] .val');
    await rowMenu(page, 'GATEWAY_HOST', 'Move to…');
    const target = await page.$$eval('select[aria-label="Destination group"] option', (options) => options.find((o) => o.textContent === 'Mail / Delivery').value);
    await page.select('select[aria-label="Destination group"]', target);
    await page.click('#modal-body button[type=submit]');
    await page.waitForFunction(() => !document.querySelector('th.name[data-name="GATEWAY_HOST"]'));
    assert.equal(await page.$eval('#queue-count', (n) => n.textContent), '1');

    await setView(page, 'structure');
    await page.click('#find-btn');
    await page.type('#find-input', 'GATEWAY_HOST');
    assert.equal(await status(page), '1 of 1');
    assert.equal(await page.$eval('.find-current', (n) => n.getAttribute('aria-level')), '3');
    assert.ok((await treeItems(page)).some((i) => i.text === 'Delivery' && i.expanded));

    await setView(page, 'variables');
    assert.equal(await page.$eval('#section-tabs button[aria-pressed=true]', (n) => n.textContent.split(' ')[0]), 'Mail');
    assert.deepEqual(await activeCell(page), { name: 'GATEWAY_HOST', col: 'production' });
    assert.equal(await page.$eval('#queue-count', (n) => n.textContent), '1');
  });
});

test('find counts matches, wraps around and Escape focuses the current row', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    const needle = 'gateway';
    const matches = expectedTree(dir).filter((n) => n.label.toLowerCase().includes(needle) || n.description.toLowerCase().includes(needle));
    assert.equal(matches.length, 9);
    await setView(page, 'structure');
    await page.click('#find-btn');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'find-input');
    await page.type('#find-input', 'GateWay');
    assert.equal(await status(page), '1 of 9');
    assert.equal(await page.$eval('#find-status', (n) => n.getAttribute('role')), 'status');
    const first = await page.$eval('.find-current', (n) => n.dataset.id);
    assert.ok((await treeItems(page)).find((i) => i.id === first).text === 'Gateway');
    assert.ok((await page.$$('#structure-tree mark')).length >= 1);
    // the full tree stays: other groups are still listed
    assert.ok((await treeItems(page)).some((i) => i.text === 'Mail'));

    for (let n = 2; n <= 9; n++) {
      await page.keyboard.press('Enter');
      assert.equal(await status(page), `${n} of 9`);
    }
    await page.keyboard.press('Enter');
    assert.equal(await status(page), '1 of 9');
    await page.keyboard.down('Shift');
    await page.keyboard.press('Enter');
    await page.keyboard.up('Shift');
    assert.equal(await status(page), '9 of 9');
    assert.equal(await page.$eval('.find-current', (n) => n.dataset.id), 'key:GATEWAY_LIMIT');
    assert.ok((await treeItems(page)).find((i) => i.text === 'Gateway').expanded);
    assert.equal((await page.$$('#structure-tree mark')).length, 9);

    const current = await page.$eval('.find-current', (n) => n.dataset.id);
    await page.keyboard.press('Escape');
    assert.equal(await page.$eval('#find-box', (n) => n.hidden), true);
    assert.equal(await page.evaluate(() => document.activeElement.dataset.id), current);
    assert.equal(await page.$$eval('#structure-tree mark', (n) => n.length), 0);
    assert.equal(await page.$eval('#filter', (n) => n.value), '');
    assert.equal(await page.$eval('#filters', (n) => n.hidden), true);
    // a search without a result
    await page.click('#find-btn');
    await page.$eval('#find-input', (n) => { n.value = ''; });
    await page.type('#find-input', 'no-such-thing');
    assert.equal(await status(page), 'No matches');
  });
});

test('descriptions are searched too', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await page.click('#find-btn');
    await page.type('#find-input', 'tax calculation');
    assert.equal(await status(page), '1 of 1');
    assert.equal(await page.$eval('.find-current .key-name', (n) => n.textContent), 'BILLING_TAX_MODE');
    assert.equal(await page.$eval('.find-current mark', (n) => n.textContent), 'Tax calculation');
  });
});

test('a read-only layout still shows the tree and find, and says why', { skip }, async () => {
  await withEditor(readOnlyVault, size, async ({ page }) => {
    assert.equal(await page.$eval('#structure-reason', (n) => n.textContent), '');
    await setView(page, 'structure');
    assert.equal(await page.$eval('#structure-reason', (n) => n.textContent), 'Layout contains unknown fields.');
    assert.deepEqual((await treeItems(page)).map((i) => i.text), ['Mail']);
    await page.click('#find-btn');
    await page.type('#find-input', 'sender');
    assert.equal(await status(page), '1 of 1');
    assert.equal(await page.$eval('.find-current .tree-description', (n) => n.tagName), 'SPAN');
    assert.ok((await treeItems(page)).some((i) => i.text === 'MAIL_FROM'));
  });
});

test('groups renamed by a save stay expanded', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, requests }) => {
    await setView(page, 'structure');
    await page.click('[role=treeitem][data-id*="Billing"]');
    await page.click('[role=treeitem][data-id*="Gateway"]');
    const before = (await treeItems(page)).filter((i) => i.expanded).map((i) => i.text);
    assert.deepEqual(before, ['Billing', 'Gateway']);

    await setView(page, 'variables');
    await page.click('button.layout-heading-label[aria-label="Rename Billing"]');
    await page.$eval('input[aria-label="Name of Billing"]', (n) => n.select());
    await page.type('input[aria-label="Name of Billing"]', 'Invoicing');
    await page.keyboard.press('Enter');
    await page.click('#preview-btn');
    await page.waitForFunction(() => document.querySelector('#modal').open && !document.querySelector('#modal-save').hidden && !document.querySelector('#modal-save').disabled);
    await page.click('#modal-save');
    await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((t) => t.textContent.startsWith('Saved')));
    assert.equal(requests.preview.length, 1);
    assert.equal(requests.save.length, 1);
    assert.deepEqual(requests.save[0].changes.map((c) => c.op), ['layout']);

    await setView(page, 'structure');
    const items = await treeItems(page);
    assert.deepEqual(items.filter((i) => i.expanded).map((i) => i.text), ['Invoicing', 'Gateway']);
    assert.ok(!items.some((i) => i.text === 'Billing'));
  });
});
