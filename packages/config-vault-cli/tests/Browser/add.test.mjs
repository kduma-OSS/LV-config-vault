import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  skipReason, withEditor, tab, setView, rowMenu, groupSel, itemSel, activeCell, hideLayer, previewReady, shot,
} from './harness.mjs';
import { largeVault, densityVault, readOnlyVault } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };

/** The body of the matrix as a list: 'H Mail', 'H Delivery', 'R NAME', 'FIELD'. */
const sequence = (page) => page.$$eval('#grid tbody tr', (rows) => rows.map((row) => {
  if (row.classList.contains('add-row')) return 'FIELD';
  const name = row.querySelector('th.name[data-name]');
  if (name) return 'R ' + name.dataset.name;
  return 'H ' + row.querySelector('.group-label')?.textContent;
}));

const headerButton = (page, path) => page.$(`button[aria-label="Add variable to ${path}"]`);
const fieldSel = (path) => `input[aria-label="New variable in ${path}"]`;
const active = (page) => page.evaluate(() => document.activeElement?.getAttribute('aria-label') ?? document.activeElement?.tagName);

async function openField(page, path) {
  await (await headerButton(page, path)).click();
  await page.waitForSelector(fieldSel(path));
}

async function typeAndEnter(page, path, name) {
  await page.type(fieldSel(path), name);
  await page.keyboard.press('Enter');
}

const toasts = (page) => page.$$eval('.toast', (nodes) => nodes.map((n) => n.textContent));

test('a header Add variable names its group and opens the field at the end of that group', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'All');
    const names = await page.$$eval('button.group-add', (n) => n.map((b) => b.getAttribute('aria-label')));
    assert.ok(names.includes('Add variable to Mail'));
    assert.ok(names.includes('Add variable to Mail / Delivery'));
    assert.ok(names.includes('Add variable to Unassigned'));
    assert.equal(await page.$$eval('button.group-add', (n) => n.every((b) => b.textContent === 'Add variable')), true);

    // a subsection: after its last row, before the next header
    await openField(page, 'Mail / Delivery');
    let rows = await sequence(page);
    const at = rows.indexOf('FIELD');
    assert.match(rows[at - 1], /^R DELIVERY_/);
    assert.equal(rows[at + 1], 'H Bounce');
    assert.equal(await active(page), 'New variable in Mail / Delivery');

    // a section: at the end of its own keys, before its first subsection (Mail has none of its own)
    await page.keyboard.press('Escape');
    await openField(page, 'Mail');
    rows = await sequence(page);
    const end = rows.indexOf('FIELD');
    assert.equal(rows[end - 1], 'H Mail');
    assert.equal(rows[end + 1], 'H Delivery');
  });
});

test('Enter creates the draft where the field was and focuses its first editable layer cell', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'Mail');
    await openField(page, 'Mail / Bounce');
    await shot(page, 'pr3-header-add');
    await typeAndEnter(page, 'Mail / Bounce', 'BOUNCE_EXTRA');
    const rows = await sequence(page);
    const at = rows.indexOf('R BOUNCE_EXTRA');
    assert.match(rows[at - 1], /^R BOUNCE_/);
    assert.equal(rows[at + 1], 'H Digest');
    assert.ok(!rows.includes('FIELD'));
    assert.deepEqual(await activeCell(page), { name: 'BOUNCE_EXTRA', col: 'default' });
    assert.equal(await page.evaluate(() => document.activeElement.classList.contains('val')), true);
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), true); // a draft alone is not saved
  });
});

test('a section field ends its own keys, before the first subsection, and the first visible layer is used', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await hideLayer(page, 'default.env');
    await tab(page, 'Billing');
    await openField(page, 'Billing');
    const rows = await sequence(page);
    assert.equal(rows[rows.indexOf('FIELD') - 1], 'R BILLING_TAX_MODE'); // the last of the section's own keys
    assert.equal(rows[rows.indexOf('FIELD') + 1], 'H Gateway');
    await typeAndEnter(page, 'Billing', 'BILLING_NEW');
    const rowsAfter = await sequence(page);
    assert.equal(rowsAfter.at(rowsAfter.indexOf('R BILLING_TAX_MODE') + 1), 'R BILLING_NEW');
    assert.equal(rowsAfter.at(rowsAfter.indexOf('R BILLING_NEW') + 1), 'H Gateway');
    const cell = await activeCell(page);
    assert.equal(cell.name, 'BILLING_NEW');
    assert.notEqual(cell.col, 'default');
    const firstVisible = await page.$eval('td[data-name="BILLING_NEW"]', (n) => n.dataset.col);
    assert.equal(cell.col, firstVisible);
  });
});

test('Escape cancels and returns to the header button; invalid and duplicate names keep the field', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'Mail');
    await openField(page, 'Mail / Delivery');
    await page.keyboard.press('Escape');
    assert.equal(await page.$(fieldSel('Mail / Delivery')), null);
    assert.equal(await active(page), 'Add variable to Mail / Delivery');

    await openField(page, 'Mail / Delivery');
    await typeAndEnter(page, 'Mail / Delivery', 'lower case');
    assert.ok(await page.$(fieldSel('Mail / Delivery')), 'field stays after an invalid name');
    assert.ok((await toasts(page)).some((t) => t.startsWith('Name must match')));
    await page.$eval(fieldSel('Mail / Delivery'), (n) => { n.select(); });
    await typeAndEnter(page, 'Mail / Delivery', 'DELIVERY_HOST');
    assert.ok(await page.$(fieldSel('Mail / Delivery')), 'field stays after a duplicate');
    assert.ok((await toasts(page)).some((t) => t.includes('already exists')));
    assert.equal(await page.$eval('#queue-count', (n) => n.textContent), '0');
  });
});

test('a read-only layout has no header Add variable but the dialog still offers Unassigned', { skip }, async () => {
  await withEditor(readOnlyVault, size, async ({ page }) => {
    assert.equal(await page.$$eval('button.group-add', (n) => n.length), 0);
    await page.click('#add-btn');
    assert.deepEqual(await page.$$eval('#add-section option', (n) => n.map((o) => o.textContent)), ['Unassigned']);
  });
});

test('the global dialog is compact and starts in the group of the current tab', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'Mail');
    await page.click('#add-btn');
    const width = await page.$eval('#add-dialog', (n) => n.getBoundingClientRect().width);
    assert.ok(width <= 420, 'dialog width ' + width);
    assert.deepEqual(await page.$$eval('#add-dialog label:not([hidden])', (n) => n.map((l) => l.textContent)), ['Variable name', 'Layout group']);
    assert.equal(await page.$eval('#add-section', (n) => n.selectedOptions[0].textContent), 'Mail');
    assert.ok(await page.$$eval('#add-section option', (n) => n.some((o) => o.textContent === 'New section…')));
    await shot(page, 'pr3-global-dialog');
    await page.click('#add-cancel');

    await tab(page, 'All');
    await page.click('#add-btn');
    assert.equal(await page.$eval('#add-section', (n) => n.selectedOptions[0].textContent), 'Unassigned');
    await page.click('#add-cancel');
  });
});

test('in Structure the dialog starts in the group of the focused row; submit goes to Variables and focuses the new row', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await page.click('#expand-all');
    await page.focus(itemSel('key:DELIVERY_HOST'));
    await page.click('#add-btn');
    assert.equal(await page.$eval('#add-section', (n) => n.selectedOptions[0].textContent), 'Mail / Delivery');
    await page.click('#add-cancel');

    await page.focus(await groupSel(page, 'Storage'));
    await page.click('#add-btn');
    assert.equal(await page.$eval('#add-section', (n) => n.selectedOptions[0].textContent), 'Storage');
    await page.type('#add-name', 'STORAGE_NEW');
    await page.click('#add-form button[type=submit]');
    await page.waitForFunction(() => document.querySelector('#grid-wrap').hidden === false);
    assert.equal(await page.$eval('#view-variables', (n) => n.getAttribute('aria-pressed')), 'true');
    assert.equal(await page.$eval('#section-tabs [aria-pressed=true]', (n) => n.textContent.startsWith('Storage')), true);
    assert.deepEqual(await activeCell(page), { name: 'STORAGE_NEW', col: 'default' });
  });
});

test('the dialog focuses the first visible editable layer, not the name cell', { skip }, async () => {
  await withEditor(densityVault, size, async ({ page }) => {
    await hideLayer(page, 'default.env');
    await page.click('#add-btn');
    await page.type('#add-name', 'EXTRA_FLAG');
    await page.click('#add-form button[type=submit]');
    const cell = await activeCell(page);
    assert.equal(cell.name, 'EXTRA_FLAG');
    assert.notEqual(cell.col, 'default');
  });
});

test('a draft added from a header is saved with its first value only', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, requests }) => {
    await tab(page, 'Mail');
    await openField(page, 'Mail / Delivery');
    await typeAndEnter(page, 'Mail / Delivery', 'DELIVERY_NEW');
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), true);
    assert.deepEqual(requests.preview, []);
    assert.ok(!JSON.stringify(requests).includes('layout.json'));

    await page.keyboard.press('Enter'); // the focused cell opens its editor
    await page.waitForSelector('input[aria-label^="Value of"]');
    await page.type('input[aria-label^="Value of"]', 'on');
    await page.keyboard.press('Enter');
    await previewReady(page);
    const changes = requests.preview[0].changes;
    assert.deepEqual(changes.filter((c) => c.op === 'set').map((c) => c.name), ['DELIVERY_NEW']);
    const layout = changes.find((c) => c.op === 'layout').document;
    const delivery = layout.sections.find((s) => s.name === 'Mail').items.find((i) => i.group === 'Delivery');
    assert.equal(delivery.items.at(-1).key, 'DELIVERY_NEW');
  });
});

test('Discard draft removes the assignment', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, requests }) => {
    await tab(page, 'Mail');
    await openField(page, 'Mail / Delivery');
    await typeAndEnter(page, 'Mail / Delivery', 'DELIVERY_NEW');
    await rowMenu(page, 'DELIVERY_NEW', 'Discard draft');
    assert.equal(await page.$('th.name[data-name="DELIVERY_NEW"]'), null);
    // a later value change carries no assignment of the discarded draft
    await page.click('td[data-name="DELIVERY_HOST"][data-col="default"] .val');
    await page.waitForSelector('input[aria-label^="Value of"]');
    await page.$eval('input[aria-label^="Value of"]', (n) => n.select());
    await page.type('input[aria-label^="Value of"]', 'other.example.test');
    await page.keyboard.press('Enter');
    await previewReady(page);
    assert.deepEqual(requests.preview[0].changes.map((c) => c.op), ['set']);
    assert.ok(!JSON.stringify(requests.preview[0]).includes('DELIVERY_NEW'));
  });
});

test('Variables has no group editing controls and the row menu keeps its actions', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'Billing');
    assert.equal(await page.$$eval('.group-add-actions, [draggable=true], .layout-heading-label, .layout-heading-actions', (n) => n.length), 0);
    const texts = await page.$$eval('tr.section button, tr.subsection button', (n) => n.map((b) => b.textContent));
    assert.ok(texts.length > 0 && texts.every((t) => t === 'Add variable'));
    for (const label of ['+', '←', '→', '+ Subsection', 'Rename', 'Remove']) assert.ok(!texts.includes(label), label);
    const items = await page.$$eval('th.name[data-name="GATEWAY_HOST"] .action-popover button', (n) => n.map((b) => b.textContent));
    for (const wanted of ['Remove everywhere', 'Show in structure', 'Move to…', 'Edit description']) assert.ok(items.includes(wanted), wanted);
    assert.ok(items.every((t) => /everywhere|Show in structure|Move to…|description|comment|draft/i.test(t)), items.join(', '));
    await page.click('#vault-menu .menu-trigger');
    const vault = await page.$$eval('#vault-menu .action-popover button', (n) => n.map((b) => b.textContent));
    assert.ok(vault.includes('Layout…'));
  });
});

test('Structure row menu triggers follow the row content and are subtle until hovered', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await page.click('#expand-all');
    const sel = itemSel('key:GATEWAY_HOST');
    const geometry = () => page.$eval(sel, (row) => {
      const trigger = row.querySelector('.menu-trigger').getBoundingClientRect();
      const description = row.querySelector('.tree-description').getBoundingClientRect();
      return { gap: trigger.left - description.right, right: row.getBoundingClientRect().right - trigger.right, opacity: Number(getComputedStyle(row.querySelector('.menu-trigger')).opacity), width: row.getBoundingClientRect().width };
    });
    const resting = await geometry();
    assert.ok(resting.gap >= 0 && resting.gap < 40, 'trigger right after the description: ' + resting.gap);
    // headless Chrome reports (hover: none), where the triggers are always opaque
    if (await page.evaluate(() => matchMedia('(hover: hover)').matches)) {
      assert.ok(resting.opacity > 0 && resting.opacity < 1, 'subtle: ' + resting.opacity);
      await page.hover(sel + ' .tree-label');
      const hovered = await geometry();
      assert.equal(hovered.opacity, 1);
      assert.equal(hovered.gap, resting.gap);
    }
    // no layout shift: the trigger keeps its place when the row is selected or focused
    await page.focus(sel);
    assert.equal((await geometry()).gap, resting.gap);
  });
});

test('density holds with header Add variable buttons', { skip }, async () => {
  await withEditor(densityVault, size, async ({ page }) => {
    await tab(page, 'All');
    await shot(page, 'pr3-density');
    const rows = await page.evaluate(() => {
      const wrap = document.querySelector('#grid-wrap');
      const head = document.querySelector('#grid thead').getBoundingClientRect();
      const top = wrap.getBoundingClientRect().top;
      return [...document.querySelectorAll('tr')].filter((r) => r.querySelector('th[scope=row]')).filter((r) => { const b = r.getBoundingClientRect(); return b.top >= head.bottom && b.bottom <= top + wrap.clientHeight; }).length;
    });
    assert.ok(rows >= 25, 'rows ' + rows);
  });
});
