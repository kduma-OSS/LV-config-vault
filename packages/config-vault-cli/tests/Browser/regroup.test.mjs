// Dragging (or Move to…) a section, subsection or heading onto another level changes its structure: one queue entry, one Undo,
// written as the banners of the new level into the layer files. See "Web editor" in packages/config-vault-cli/README.md.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
  skipReason, withEditor, setView, groupSel, groupMenu, headingSel, markMenu, itemSel, treeItems, fullTree, previewReady, saveAndWait,
  beginDrag, dragItem, shot,
} from './harness.mjs';
import { banner } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };
const BAR = '#'.repeat(60);
const heading = (title) => banner(title, false)[1];
const read = (dir, file) => fs.readFileSync(path.join(dir, file), 'utf8');
const lines = (dir, file) => read(dir, file).split('\n');
const queueNames = (page) => page.$$eval('#queue-list .q-name', (nodes) => nodes.map((n) => n.textContent));
const toastTexts = (page) => page.$$eval('.toast', (nodes) => nodes.map((n) => n.textContent));
/** The active definitions of a file as sorted lines: values must not change by a structure save. */
const entries = (dir, file) => lines(dir, file).filter((line) => /^(#~ )?[A-Z_0-9]+=/.test(line)).sort();
/** True when the file has the banner of this level: a 5-line one contains the 3-line one, so look at the lines around it. */
const hasBanner = (list, title, section) => {
  const at = find(list, banner(title, false));
  if (section) return find(list, banner(title, true)) >= 0;
  return at >= 0 && list[at - 1] !== BAR && list[at + 3] !== BAR;
};
/** The index of the first place where `sequence` is found in `list` as consecutive lines, or -1. */
const find = (list, sequence) => list.findIndex((_, at) => sequence.every((line, offset) => list[at + offset] === line));

/**
 * Billing (note) with Gateway (note, its own heading Login with a note) and Invoices (a placeholder in default.env); Payments with
 * Cards (heading Bank login with a note, a separator) and Refunds; Mail with a heading Gateway among its own keys and a subsection Cards.
 */
function regroupVault(dir) {
  const layer = (...parts) => parts.join('\n') + '\n';
  fs.writeFileSync(path.join(dir, '.gitignore'), '*.decrypt.key\n*.bak\n.vault-*\n');
  fs.writeFileSync(path.join(dir, 'default.env'), layer(
    '', ...banner('Billing', true), '# Billing **note**', '',
    'BILLING_CURRENCY=EUR', '',
    ...banner('Gateway', false), '# Gateway note', '',
    'GATEWAY_HOST=gw.example.test', '',
    heading('Login'), '# Login note', '',
    'GATEWAY_USER=user', '',
    ...banner('Invoices', false), '',
    'INVOICES_PREFIX=INV',
    '# Only in production', '# SECRET_ONLY=', '',
    '', ...banner('Payments', true), '',
    'PAYMENTS_MODE=live', '',
    ...banner('Cards', false), '',
    'CARDS_BIN=411', '',
    heading('Bank login'), '# Sync **bank**', '',
    'BANK_USER=jan', 'BANK_PASS=pw', '',
    BAR, '',
    'CARDS_EXTRA=1', '',
    ...banner('Refunds', false), '',
    'REFUNDS_DAYS=14', '',
    '', ...banner('Mail', true), '',
    'MAIL_HOST=smtp.example.test', '',
    heading('Gateway'), '',
    'MAIL_RELAY=relay', '',
    ...banner('Cards', false), '',
    'MAIL_CARD=1',
  ));
  fs.writeFileSync(path.join(dir, 'production.env'), layer(
    '', ...banner('Billing', true), '# Billing **note**', '',
    ...banner('Gateway', false), '# Gateway note', '',
    'GATEWAY_HOST=prod.example.test', '',
    ...banner('Invoices', false), '',
    '# Only in production', 'SECRET_ONLY=sek', '',
    '', ...banner('Payments', true), '',
    ...banner('Refunds', false), '',
    'REFUNDS_DAYS=7',
  ));
}

async function expandGroups(page, ...groups) {
  await setView(page, 'structure');
  for (const group of groups) await page.click(await groupSel(page, group));
}

const rows = async (page) => (await fullTree(page));
const rowsBelow = (tree, label) => {
  const at = tree.findIndex(([, text]) => text === label);
  const level = tree[at][0];
  const end = tree.findIndex(([l], i) => i > at && l <= level);
  return tree.slice(at + 1, end < 0 ? undefined : end);
};
const ORIGINAL = [
  [1, 'Billing'], [2, 'BILLING_CURRENCY'], [2, 'Gateway'], [3, 'GATEWAY_HOST'], [3, 'Login'], [3, 'GATEWAY_USER'], [2, 'Invoices'], [3, 'INVOICES_PREFIX'], [3, 'SECRET_ONLY'],
  [1, 'Payments'], [2, 'PAYMENTS_MODE'], [2, 'Cards'], [3, 'CARDS_BIN'], [3, 'Bank login'], [3, 'BANK_USER'], [3, 'BANK_PASS'], [3, 'separator'], [3, 'CARDS_EXTRA'],
  [2, 'Refunds'], [3, 'REFUNDS_DAYS'],
  [1, 'Mail'], [2, 'MAIL_HOST'], [2, 'Gateway'], [2, 'MAIL_RELAY'], [2, 'Cards'], [3, 'MAIL_CARD'],
];

async function setSelect(page, label, text) {
  await page.evaluate((aria, wanted) => {
    const select = document.querySelector(`#modal-body select[aria-label="${aria}"]`);
    const option = [...select.options].find((o) => o.textContent === wanted);
    if (!option) throw new Error('no option ' + wanted + ' in ' + [...select.options].map((o) => o.textContent).join(' | '));
    select.value = option.value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }, label, text);
}

test('a section dropped into another section becomes a subsection and its subsections become headings', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page, dir }) => {
    const before = { default: entries(dir, 'default.env'), production: entries(dir, 'production.env') };
    await setView(page, 'structure');
    assert.deepEqual(await rows(page), ORIGINAL);
    await page.click('#collapse-all');

    const drag = await beginDrag(page, await groupSel(page, 'Billing'));
    await drag.over(await groupSel(page, 'Payments'));
    assert.equal(await page.$$eval('#structure-tree .drop-into', (n) => n.length), 1);
    assert.equal(await page.$eval(await groupSel(page, 'Payments'), (n) => n.dataset.dropHint), 'as subsection');
    await shot(page, 'regroup-drop-hint');
    await drag.drop(await groupSel(page, 'Payments'));

    assert.deepEqual(await queueNames(page), ['Make Billing a subsection of Payments']);
    const tree = await rows(page);
    assert.deepEqual(tree.filter(([level]) => level === 1).map(([, text]) => text), ['Payments', 'Mail']);
    assert.deepEqual(rowsBelow(tree, 'Billing'), [
      [3, 'BILLING_CURRENCY'], [3, 'Gateway'], [3, 'GATEWAY_HOST'], [3, 'Login'], [3, 'GATEWAY_USER'], [3, 'Invoices'], [3, 'INVOICES_PREFIX'], [3, 'SECRET_ONLY'],
    ]);
    assert.equal(await page.$eval(await groupSel(page, 'Billing'), (n) => n.getAttribute('aria-level')), '2');
    assert.equal(await page.$eval(await headingSel(page, 'Gateway'), (n) => n.getAttribute('aria-level')), '3');
    assert.equal(await page.$eval((await groupSel(page, 'Billing')) + ' .note-line strong', (n) => n.textContent), 'note', 'the note travels');
    await shot(page, 'regroup-result-tree');

    // the Variables matrix follows: the section tab is gone, Payments lists Billing's variables
    await setView(page, 'variables');
    assert.equal(await page.$$eval('#section-tabs button', (n) => n.some((b) => b.textContent.startsWith('Billing'))), false);

    await previewReady(page);
    const summary = await page.$$eval('#modal-body ul.msg-list li', (n) => n.map((li) => li.textContent));
    assert.deepEqual(summary, ['Make Billing a subsection of Payments (at the end): its subsections Gateway, Invoices become headings']);
    await shot(page, 'regroup-preview');
    await saveAndWait(page);

    const defaults = lines(dir, 'default.env');
    assert.ok(hasBanner(defaults, 'Billing', false), 'a 3-line subsection banner');
    assert.equal(find(defaults, banner('Billing', true)), -1, 'no 5-line section banner any more');
    assert.ok(hasBanner(defaults, 'Payments', true));
    for (const title of ['Gateway', 'Login', 'Invoices']) assert.ok(defaults.includes(heading(title)), 'heading ' + title);
    assert.equal(find(defaults, banner('Gateway', false)), -1);
    assert.equal(find(defaults, banner('Invoices', false)), -1);
    // note of Billing under its new banner, note of Gateway under its heading, the placeholder still a comment line
    assert.ok(find(defaults, [...banner('Billing', false), '# Billing **note**', '', 'BILLING_CURRENCY=EUR']) > 0, defaults.join('\n'));
    assert.ok(find(defaults, [heading('Gateway'), '# Gateway note', '', 'GATEWAY_HOST=gw.example.test']) > 0);
    assert.ok(find(defaults, ['# Only in production', '# SECRET_ONLY=']) > 0, 'placeholder untouched');
    assert.ok(!defaults.includes('SECRET_ONLY=sek') && !defaults.some((l) => l.startsWith('SECRET_ONLY=')));
    // the sublayer: Payments section, Billing subsection, headings only where their run has a key
    const production = lines(dir, 'production.env');
    assert.ok(find(production, banner('Payments', true)) >= 0);
    assert.ok(find(production, banner('Billing', false)) > find(production, banner('Payments', true)));
    assert.ok(production.includes(heading('Gateway')) && production.includes(heading('Invoices')));
    assert.ok(!production.includes(heading('Login')));
    assert.equal(find(production, banner('Billing', true)), -1);
    // values are byte-identical
    assert.deepEqual(entries(dir, 'default.env'), before.default);
    assert.deepEqual(entries(dir, 'production.env'), before.production);

    // the layout the server read back from the files is the one that was shown
    await setView(page, 'structure');
    assert.deepEqual(rowsBelow(await rows(page), 'Billing').map(([, text]) => text).slice(0, 3), ['BILLING_CURRENCY', 'Gateway', 'GATEWAY_HOST']);
    assert.deepEqual(await queueNames(page), []);
  });
});

test('one queue entry, one Undo restores the tree', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await rows(page);
    await page.click('#collapse-all');
    await dragItem(page, await groupSel(page, 'Billing'), await groupSel(page, 'Payments'));
    assert.equal((await queueNames(page)).length, 1);
    await page.click('#queue-list button');
    assert.deepEqual(await rows(page), ORIGINAL);
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), true);
  });
});

test('a subsection dragged to the top level becomes a section, with its note and items', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page, dir }) => {
    await expandGroups(page, 'Payments');
    const before = entries(dir, 'default.env');
    const drag = await beginDrag(page, await groupSel(page, 'Refunds'));
    await drag.over(await groupSel(page, 'Mail'), 0.1);
    assert.equal(await page.$$eval('#structure-tree .drop-line.drop-before', (n) => n.length), 1);
    assert.equal(await page.$eval(await groupSel(page, 'Mail'), (n) => n.dataset.dropHint), 'as section');
    await drag.drop(await groupSel(page, 'Mail'), 0.1);
    assert.deepEqual(await queueNames(page), ['Make Refunds a section']);
    const tree = await rows(page);
    assert.deepEqual(tree.filter(([level]) => level === 1).map(([, text]) => text), ['Billing', 'Payments', 'Refunds', 'Mail']);
    assert.deepEqual(rowsBelow(tree, 'Refunds'), [[2, 'REFUNDS_DAYS']]);
    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    assert.ok(find(defaults, [...banner('Refunds', true), 'REFUNDS_DAYS=14']) > 0, defaults.join('\n'));
    assert.ok(hasBanner(defaults, 'Refunds', true) && !hasBanner(defaults, 'Refunds', false));
    assert.ok(find(lines(dir, 'production.env'), [...banner('Refunds', true), 'REFUNDS_DAYS=7']) > 0);
    assert.deepEqual(entries(dir, 'default.env'), before);
  });
});

test('a group dropped into a subsection or between its items becomes a heading with its keys; notes travel', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page, dir }) => {
    await expandGroups(page, 'Payments');
    // between the items: Refunds above PAYMENTS_MODE, a heading in the own items of the section Payments
    const drag = await beginDrag(page, await groupSel(page, 'Refunds'));
    await drag.over(itemSel('key:PAYMENTS_MODE'), 0.25);
    // the position is inside the run of the own keys: it snaps to the end of them, the line is drawn above the subsection Cards
    assert.equal(await page.$eval(await groupSel(page, 'Cards'), (n) => n.dataset.dropHint), 'as heading');
    assert.ok(await page.$eval(await groupSel(page, 'Cards'), (n) => n.classList.contains('drop-before')));
    await drag.drop(itemSel('key:PAYMENTS_MODE'), 0.25);
    assert.deepEqual(await queueNames(page), ['Make Refunds a heading in Payments']);
    let tree = await rows(page);
    assert.deepEqual(rowsBelow(tree, 'Payments').slice(0, 4), [[2, 'PAYMENTS_MODE'], [2, 'Refunds'], [2, 'REFUNDS_DAYS'], [2, 'Cards']]);
    assert.equal((await treeItems(page)).filter((i) => i.text === 'Refunds').length, 1);

    // a section with notes into a subsection: Billing, Gateway and Login (own heading) follow flat, notes stay on the headings
    await page.click('#collapse-all');
    await page.click(await groupSel(page, 'Payments'));
    await page.click(await groupSel(page, 'Cards'));
    await dragItem(page, await groupSel(page, 'Billing'), await groupSel(page, 'Cards'));
    assert.deepEqual(await queueNames(page), ['Make Refunds a heading in Payments', 'Make Billing a heading in Payments / Cards']);
    tree = await rows(page);
    assert.deepEqual(rowsBelow(tree, 'Cards').slice(0, 14).map(([, text]) => text), [
      'CARDS_BIN', 'Bank login', 'BANK_USER', 'BANK_PASS', 'separator', 'CARDS_EXTRA',
      'Billing', 'BILLING_CURRENCY', 'Gateway', 'GATEWAY_HOST', 'Login', 'GATEWAY_USER', 'Invoices', 'INVOICES_PREFIX',
    ]);
    assert.equal(await page.$eval((await headingSel(page, 'Billing')) + ' .note-line strong', (n) => n.textContent), 'note');
    assert.equal(await page.$eval((await headingSel(page, 'Login')) + ' .note-line', (n) => n.textContent.includes('Login note')), true);
    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    assert.ok(find(defaults, [heading('Billing'), '# Billing **note**', '', 'BILLING_CURRENCY=EUR']) > 0, defaults.join('\n'));
    assert.ok(find(defaults, [heading('Refunds'), 'REFUNDS_DAYS=14']) > 0, defaults.join('\n'));
    assert.equal(find(defaults, banner('Billing', true)), -1);
    // the heading comes before the first subsection banner of Payments: a section's own items stay first
    assert.ok(defaults.indexOf(heading('Refunds')) < find(defaults, banner('Cards', false)));
    assert.ok(defaults.indexOf('PAYMENTS_MODE=live') < defaults.indexOf(heading('Refunds')), 'the own keys were not captured by the new heading');
  });
});

test('a heading dropped on a section header becomes a subsection with its run, at the top level a section', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page, dir }) => {
    await expandGroups(page, 'Payments', 'Cards');
    const before = entries(dir, 'default.env');
    const drag = await beginDrag(page, await headingSel(page, 'Bank login'));
    await drag.over(await groupSel(page, 'Mail'));
    assert.equal(await page.$eval(await groupSel(page, 'Mail'), (n) => n.dataset.dropHint), 'as subsection');
    await drag.drop(await groupSel(page, 'Mail'));
    assert.deepEqual(await queueNames(page), ['Make Bank login a subsection of Mail']);
    let tree = await rows(page);
    assert.deepEqual(rowsBelow(tree, 'Cards').slice(0, 5), [[3, 'CARDS_BIN'], [3, 'separator'], [3, 'CARDS_EXTRA']]);
    assert.deepEqual(rowsBelow(tree, 'Bank login'), [[3, 'BANK_USER'], [3, 'BANK_PASS']], 'the run: the keys up to the separator');
    assert.equal(await page.$eval((await groupSel(page, 'Bank login')) + ' .note-line strong', (n) => n.textContent), 'bank');

    // the top level: the edge of a section header makes it a section
    await dragItem(page, await groupSel(page, 'Bank login'), await groupSel(page, 'Payments'), 0.1);
    assert.equal((await queueNames(page)).at(-1), 'Make Bank login a section');
    tree = await rows(page);
    assert.deepEqual(tree.filter(([level]) => level === 1).map(([, text]) => text), ['Billing', 'Bank login', 'Payments', 'Mail']);
    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    assert.ok(find(defaults, [...banner('Bank login', true), '# Sync **bank**', '', 'BANK_USER=jan', 'BANK_PASS=pw']) > 0, defaults.join('\n'));
    assert.deepEqual(entries(dir, 'default.env'), before);
  });
});

test('name conflicts block the move with a toast naming them', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page }) => {
    await expandGroups(page, 'Payments');
    // Cards already exists in Mail
    await page.click(await groupSel(page, 'Mail'));
    await dragItem(page, await groupSel(page, 'Cards'), await groupSel(page, 'Mail'));
    assert.deepEqual(await queueNames(page), []);
    assert.ok((await toastTexts(page)).some((t) => /Cannot apply Move Cards to Mail: "Cards" already exists in "Mail"/.test(t)), (await toastTexts(page)).join('|'));
    // Billing's subsection Gateway would be a second heading Gateway in Mail
    await page.evaluate(() => document.querySelectorAll('.toast').forEach((n) => n.remove()));
    await dragItem(page, await groupSel(page, 'Billing'), itemSel('key:MAIL_HOST'), 0.25);
    assert.deepEqual(await queueNames(page), []);
    assert.ok((await toastTexts(page)).some((t) => /Cannot apply Make Billing a heading in Mail: the heading "Gateway" would appear twice in "Mail"/.test(t)), (await toastTexts(page)).join('|'));
    // a section named like the subsection becomes: Payments / Billing does not exist, so make Mail / Cards a section named Cards is fine, but
    // a section Cards cannot be made twice
    await page.evaluate(() => document.querySelectorAll('.toast').forEach((n) => n.remove()));
    await groupMenu(page, 'Cards', 'Make section');
    assert.equal((await queueNames(page)).length, 1);
  });
});

test('Move to… and the quick actions do the same from the keyboard', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page, dir }) => {
    await expandGroups(page, 'Billing', 'Payments');
    await groupMenu(page, 'Refunds', 'Make section');
    assert.deepEqual(await queueNames(page), ['Make Refunds a section']);
    assert.deepEqual((await rows(page)).filter(([level]) => level === 1).map(([, text]) => text), ['Billing', 'Payments', 'Refunds', 'Mail']);

    await groupMenu(page, 'Gateway', 'Move to…');
    await page.waitForSelector('#modal-body select[aria-label="Destination"]');
    const options = await page.$$eval('#modal-body select[aria-label="Destination"] option', (n) => n.map((o) => o.textContent));
    assert.ok(options.includes('Top level (section)'));
    assert.ok(options.includes('Payments (as subsection)'));
    assert.ok(options.includes('Payments / Cards (as heading)'));
    assert.ok(!options.some((text) => text.startsWith('Billing / Gateway')), 'not into itself');
    await setSelect(page, 'Destination', 'Payments / Cards (as heading)');
    await setSelect(page, 'Position', 'Before separator 1');
    await page.click('#modal-body button[type=submit]');
    assert.equal((await queueNames(page)).at(-1), 'Make Gateway a heading in Payments / Cards');
    const tree = await rows(page);
    assert.deepEqual(rowsBelow(tree, 'Cards').map(([, text]) => text), [
      'CARDS_BIN', 'Bank login', 'BANK_USER', 'BANK_PASS', 'Gateway', 'GATEWAY_HOST', 'Login', 'GATEWAY_USER', 'separator', 'CARDS_EXTRA',
    ]);

    // "Make subsection of…" on a section, M on a group row
    await groupMenu(page, 'Billing', 'Make subsection of…');
    await page.waitForSelector('#modal-body select[aria-label="Destination"]');
    await setSelect(page, 'Destination', 'Mail (as subsection)');
    await page.click('#modal-body button[type=submit]');
    assert.equal((await queueNames(page)).at(-1), 'Make Billing a subsection of Mail');
    await page.focus(await groupSel(page, 'Payments'));
    await page.keyboard.press('m');
    await page.waitForSelector('#modal-body select[aria-label="Destination"]');
    assert.equal(await page.$eval('#modal-title', (n) => n.textContent), 'Move Payments');
    await page.keyboard.press('Escape');

    // a heading: Make section, in the same queue
    await expandGroups(page);
    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    assert.ok(hasBanner(defaults, 'Refunds', true));
    assert.ok(defaults.includes(heading('Gateway')));
    assert.ok(hasBanner(defaults, 'Billing', false) && find(defaults, banner('Billing', false)) > find(defaults, banner('Mail', true)));
  });
});

test('a heading gets Make section from its menu', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page }) => {
    await expandGroups(page, 'Payments', 'Cards');
    await markMenu(page, await headingSel(page, 'Bank login'), 'Make section');
    assert.deepEqual(await queueNames(page), ['Make Bank login a section']);
    assert.deepEqual((await rows(page)).filter(([level]) => level === 1).map(([, text]) => text), ['Billing', 'Payments', 'Bank login', 'Mail']);
  });
});

test('a regroup replays after an unrelated change on disk and is skipped when its group was renamed', { skip }, async () => {
  await withEditor(regroupVault, size, async ({ page, dir }) => {
    await setView(page, 'structure');
    await dragItem(page, await groupSel(page, 'Billing'), await groupSel(page, 'Payments'));
    assert.deepEqual(await queueNames(page), ['Make Billing a subsection of Payments']);
    const conflict = async () => {
      await page.click('#preview-btn');
      await page.waitForFunction(() => document.querySelector('#modal-title').textContent === 'Conflict');
      await page.click('#modal-reload');
      await page.waitForFunction(() => !document.querySelector('#modal').open);
    };

    // another session adds a section: the regroup stays
    fs.appendFileSync(path.join(dir, 'default.env'), ['', '', ...banner('Extra', true), '', 'EXTRA_KEY=1', ''].join('\n'));
    await conflict();
    assert.equal(await page.$('#problems .skipped-notice'), null);
    assert.deepEqual(await queueNames(page), ['Make Billing a subsection of Payments']);
    await previewReady(page);
    await page.click('#modal-close');

    // another session renames the group: the regroup is skipped and says which one
    for (const file of ['default.env', 'production.env']) {
      fs.writeFileSync(path.join(dir, file), read(dir, file).replace(banner('Billing', true).join('\n'), banner('Facturen', true).join('\n')));
    }
    await conflict();
    assert.deepEqual(await queueNames(page), []);
    const notice = await page.$eval('#problems .skipped-notice', (n) => n.textContent);
    assert.match(notice, /Make Billing a subsection of Payments/);
    assert.match(notice, /Billing no longer exists/);
    assert.ok((await toastTexts(page)).some((t) => t.startsWith('Skipped after reload')));
    await setView(page, 'structure');
    assert.ok((await treeItems(page)).some((i) => i.text === 'Facturen' && i.level === 1));
  });
});
