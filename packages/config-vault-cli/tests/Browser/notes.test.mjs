// Notes (rendered Markdown), shared multi-line descriptions, layer notes, the drift / import panel and the key ordering rule,
// checked in the browser and on disk (the structure lives in the layer files).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
  skipReason, withEditor, tab, setView, groupMenu, groupSel, itemSel, fullTree, previewReady, saveAndWait, dragItem, shot,
  readStructure, writeStructure,
} from './harness.mjs';
import { densityVault, largeVault, banner } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };

const read = (dir, file) => fs.readFileSync(path.join(dir, file), 'utf8');
const escapeRe = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const queueNames = (page) => page.$$eval('#queue-list .q-name', (nodes) => nodes.map((n) => n.textContent));
const fieldError = (page) => page.$eval('.field-error:not([hidden])', (n) => n.textContent).catch(() => null);
const BAR = '#'.repeat(60);

async function setText(page, selector, text) {
  await page.$eval(selector, (node, value) => {
    node.value = value;
    node.dispatchEvent(new Event('input', { bubbles: true }));
  }, text);
}

async function ctrlEnter(page) {
  await page.keyboard.down('Control');
  await page.keyboard.press('Enter');
  await page.keyboard.up('Control');
}

/** Edits the note of a group in Structure through its row menu and queues it. */
async function writeNote(page, label, pathLabel, text) {
  await groupMenu(page, label, 'Edit note');
  const selector = `textarea[aria-label="Note of ${pathLabel}"]`;
  await page.waitForSelector(selector);
  await setText(page, selector, text);
  await ctrlEnter(page);
}

const expandNote = (page, id) => page.evaluate((wanted) => {
  [...document.querySelectorAll('[data-note-toggle]')].find((b) => b.dataset.noteToggle === wanted && b.getClientRects().length).click();
}, id);

async function cellAction(page, name, col, text) {
  const cell = `td.cell-td[data-name="${name}"][data-col="${col}"]`;
  await page.$eval(cell + ' .menu-trigger', (n) => n.click());
  await page.waitForFunction((selector) => !!document.querySelector(selector + ' .action-popover:popover-open'), {}, cell);
  await page.$$eval(cell + ' .action-popover button', (buttons, wanted) => buttons.find((b) => b.textContent === wanted).click(), text);
}

const NOTE = '**Important** storage\n\n- one\n- two\n\nSee [docs](https://example.test/docs)';
const NOTE_FILE = '# **Important** storage\n#\n# - one\n# - two\n#\n# See [docs](https://example.test/docs)\n\n';

test('a Markdown note renders in Structure and Variables and is written under the header of every layer that has it', { skip }, async () => {
  await withEditor(densityVault, size, async ({ page, dir }) => {
    await setView(page, 'structure');
    await writeNote(page, 'Storage', 'Storage', NOTE);
    await writeNote(page, 'Mail', 'Mail', 'Outgoing mail');
    assert.deepEqual(await queueNames(page), ['Note of Storage changed', 'Note of Mail changed']);

    const storage = await groupSel(page, 'Storage');
    assert.equal(await page.$eval(storage + ' .note-line strong', (n) => n.textContent), 'Important');
    assert.equal(await page.$(storage + ' .tree-note-block'), null, 'collapsed: first line only');
    const id = await page.$eval(storage, (n) => n.dataset.id);
    await expandNote(page, id);
    assert.equal(await page.$$eval(storage + ' .tree-note-block ul li', (n) => n.map((li) => li.textContent).join('|')), 'one|two');
    const link = await page.$eval(storage + ' .tree-note-block a', (a) => ({ href: a.getAttribute('href'), rel: a.rel, target: a.target, text: a.textContent }));
    assert.deepEqual(link, { href: 'https://example.test/docs', rel: 'noreferrer noopener', target: '_blank', text: 'docs' });
    await page.click('#expand-all');
    await shot(page, 'web-structure-note');
    await expandNote(page, id); // less: the state is shared with Variables

    await previewReady(page);
    const files = await page.$eval('.files-summary', (n) => n.textContent);
    assert.match(files, /default\.env/);
    assert.match(files, /production\.env/);
    assert.doesNotMatch(files, /staging\.env/);
    assert.ok((await page.$$eval('#modal-body li', (n) => n.map((li) => li.textContent))).includes('Note of Storage changed'));
    await shot(page, 'web-preview-files');
    await saveAndWait(page);

    // on disk: under the banner of every layer that has the header, and nowhere else
    for (const file of ['default.env', 'production.env']) assert.match(read(dir, file), new RegExp(escapeRe(BAR + '\n' + NOTE_FILE)), file);
    assert.doesNotMatch(read(dir, 'development.env'), /Important/);
    const document = readStructure(dir);
    assert.equal(document.sections.find((s) => s.name === 'Storage').note, NOTE);

    // Variables: the note under the header, collapsed to one line
    await setView(page, 'variables');
    await tab(page, 'All');
    assert.equal(await page.$eval('tr.section .note-line strong', (n) => n.textContent), 'Important');
    assert.equal(await page.$$eval('tr.section th', (n) => n.some((th) => /null/i.test(th.textContent))), false);
    assert.equal(await page.$('.group-note-block'), null);
    await expandNote(page, await groupIdIn(page, 'Storage'));
    assert.equal(await page.$$eval('.group-note-block li', (n) => n.length), 2);
    assert.equal(await page.$eval('.group-note-block a', (a) => a.getAttribute('href')), 'https://example.test/docs');
    await expandNote(page, await groupIdIn(page, 'Storage')); // less
    assert.equal(await page.$('.group-note-block'), null);
    await shot(page, 'web-variables-notes');
  });
});

async function groupIdIn(page, title) {
  return page.evaluate((wanted) => [...document.querySelectorAll('[data-note-toggle]')]
    .find((b) => b.getAttribute('aria-label').endsWith(' of ' + wanted)).dataset.noteToggle, title);
}

test('a note with markup or a script link stays text', { skip }, async () => {
  await withEditor(densityVault, size, async ({ page }) => {
    const dialogs = [];
    page.on('dialog', (dialog) => { dialogs.push(dialog.message()); dialog.dismiss(); });
    await setView(page, 'structure');
    await writeNote(page, 'Mail', 'Mail', '<img src=x onerror=alert(1)>\n\n[x](javascript:alert(1))\n\n[ok](mailto:a@b.test)\n\n`<b>code</b>` and **<i>bold</i>**');
    const mail = await groupSel(page, 'Mail');
    await expandNote(page, await page.$eval(mail, (n) => n.dataset.id));
    const block = mail + ' .tree-note-block';
    assert.equal(await page.$$eval(block + ' img, ' + block + ' script, ' + block + ' b, ' + block + ' i', (n) => n.length), 0);
    assert.equal(await page.$$eval(block + ' a', (n) => n.map((a) => a.getAttribute('href'))).then((hrefs) => hrefs.join()), 'mailto:a@b.test');
    const text = await page.$eval(block, (n) => n.textContent);
    assert.ok(text.includes('<img src=x onerror=alert(1)>'));
    assert.ok(text.includes('[x](javascript:alert(1))'));
    assert.ok(text.includes('<b>code</b>'));
    assert.equal(await page.$eval(block + ' code', (n) => n.textContent), '<b>code</b>');
    // the same text in Variables
    await setView(page, 'variables');
    await tab(page, 'Mail');
    assert.equal(await page.$$eval('.group-note-block img, .group-note-block a[href^="javascript"]', (n) => n.length), 0);
    assert.ok((await page.$eval('.group-note-block', (n) => n.textContent)).includes('<img src=x onerror=alert(1)>'));
    assert.deepEqual(dialogs, []);
  });
});

test('limits of notes, descriptions and layer notes block the edit with a message', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await setView(page, 'structure');
    const note = 'textarea[aria-label="Note of Mail"]';
    await groupMenu(page, 'Mail', 'Edit note');
    await page.waitForSelector(note);
    await setText(page, note, Array.from({ length: 21 }, (_, i) => 'line ' + i).join('\n'));
    await ctrlEnter(page);
    assert.match(await fieldError(page), /at most 20 lines/);
    assert.ok(await page.$(note), 'the field stays open');
    assert.deepEqual(await queueNames(page), []);
    await setText(page, note, 'fine\n### Title ###');
    await page.click('form.layout-textarea-form button[type=submit]');
    assert.match(await fieldError(page), /banner/);
    await setText(page, note, 'x'.repeat(501));
    await ctrlEnter(page);
    assert.match(await fieldError(page), /at most 500 characters/);
    await page.keyboard.press('Escape'); // cancels
    assert.equal(await page.$(note), null);

    await page.click('#expand-all');
    const description = 'textarea[aria-label="Description of GATEWAY_HOST"]';
    await page.click(itemSel('key:GATEWAY_HOST') + ' button[aria-label="Edit description of GATEWAY_HOST"]');
    await setText(page, description, 'First line\nGATEWAY=oops');
    await ctrlEnter(page);
    assert.match(await fieldError(page), /commented-out variable/);
    await setText(page, description, 'One\nTwo');
    await ctrlEnter(page);
    assert.deepEqual(await queueNames(page), ['Describe GATEWAY_HOST']);

    await setView(page, 'variables');
    await tab(page, 'Billing');
    await cellAction(page, 'GATEWAY_HOST', 'production', 'Edit layer note');
    const layerNote = 'input[aria-label="Layer note of GATEWAY_HOST in production"]';
    await page.waitForSelector(layerNote);
    assert.equal(await page.$eval(layerNote, (n) => n.maxLength), 500);
    await page.type(layerNote, '### Title ###');
    await page.keyboard.press('Enter');
    assert.ok((await page.$$eval('.toast', (n) => n.map((t) => t.textContent))).some((t) => /banner/.test(t)));
    assert.deepEqual(await queueNames(page), ['Describe GATEWAY_HOST']);
  });
});

test('a multi-line description is saved into every layer that has the key and shows its first line in the matrix', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    await setView(page, 'structure');
    await page.click('#expand-all');
    const edit = itemSel('key:GATEWAY_HOST') + ' button[aria-label="Edit description of GATEWAY_HOST"]';
    await page.click(edit);
    const field = 'textarea[aria-label="Description of GATEWAY_HOST"]';
    await page.type(field, 'Host of the payment gateway\nSecond line of detail\nThird');
    assert.equal(await page.$eval(field, (n) => n.rows), 3);
    await ctrlEnter(page);
    assert.equal(await page.$eval(itemSel('key:GATEWAY_HOST') + ' .tree-description', (n) => n.textContent), 'Host of the payment gateway\nSecond line of detail\nThird');

    await previewReady(page);
    const files = await page.$eval('.files-summary', (n) => n.textContent);
    for (const file of ['default.env', 'development.env', 'production.env']) assert.match(files, new RegExp(escapeRe(file)));
    await shot(page, 'web-preview-files');
    await saveAndWait(page);

    for (const file of ['default.env', 'development.env', 'production.env']) {
      assert.match(read(dir, file), /# Host of the payment gateway\n# Second line of detail\n# Third\nGATEWAY_HOST=/, file);
    }
    assert.doesNotMatch(read(dir, 'staging.env'), /payment gateway/);

    await setView(page, 'variables');
    await tab(page, 'Billing');
    const cell = await page.$eval('td.description:has(button[aria-label="Edit description of GATEWAY_HOST"])', (n) => ({ text: n.textContent, title: n.title }));
    assert.equal(cell.text, 'Host of the payment gateway …');
    assert.equal(cell.title, 'Host of the payment gateway\nSecond line of detail\nThird');
    assert.equal(await page.$eval('td.description button[aria-label="Edit description of GATEWAY_HOST"]', (n) => n.title), cell.title);
  });
});

test('a layer note is written as an inline comment in that layer only', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    await tab(page, 'Billing');
    await cellAction(page, 'GATEWAY_HOST', 'production', 'Edit layer note');
    await page.waitForSelector('input[aria-label="Layer note of GATEWAY_HOST in production"]');
    await page.type('input[aria-label="Layer note of GATEWAY_HOST in production"]', 'only here');
    await page.keyboard.press('Enter');
    assert.deepEqual(await queueNames(page), ['layer note of GATEWAY_HOST']);
    await previewReady(page);
    assert.match(await page.$eval('.files-summary', (n) => n.textContent), /^1 file changes: production\.env$/);
    await saveAndWait(page);
    assert.match(read(dir, 'production.env'), /^GATEWAY_HOST=pay\.example\.test # only here$/m);
    assert.match(read(dir, 'development.env'), /^GATEWAY_HOST=localhost$/m);
    assert.match(read(dir, 'default.env'), /^GATEWAY_HOST=gateway\.example\.test$/m);
    assert.equal(await page.$eval('td[data-name="GATEWAY_HOST"][data-col="production"] .comment-toggle', (n) => n.title), 'only here');
  });
});

/** The values of every layer (entry lines without their comments), sorted: a structure save must keep them byte for byte. */
function entryLines(dir) {
  return Object.fromEntries(fs.readdirSync(dir).filter((file) => file.endsWith('.env')).map((file) => [file,
    read(dir, file).split('\n').filter((line) => /^(#~ )?[A-Z_0-9]+=/.test(line)).sort()]));
}

test('the drift panel lists the differences and Synchronise all layers fixes them without touching a value', { skip }, async () => {
  const drifted = (dir) => {
    densityVault(dir);
    fs.writeFileSync(path.join(dir, 'production.env'), [...banner('Storage', true), '', ...banner('IMAGES', false), '#~ IMAGES_PORT=8080', 'IMAGES_HOST=media.example.test', ''].join('\n'));
  };
  await withEditor(drifted, size, async ({ page, dir }) => {
    const before = entryLines(dir);
    await setView(page, 'structure');
    assert.equal(await page.$eval('#drift-panel', (n) => n.hidden), false);
    assert.equal(await page.$('.drift-import'), null);
    await page.click('.drift-toggle');
    const warnings = await page.$$eval('.drift-list li', (n) => n.map((li) => li.textContent));
    assert.ok(warnings.some((w) => w === 'production.env: key order differs'), warnings.join(' / '));

    await page.click('.drift-sync');
    assert.deepEqual(await queueNames(page), ['Synchronise all layers']);
    assert.equal(await page.$eval('.drift-sync', (n) => n.disabled), true);
    await previewReady(page);
    assert.match(await page.$eval('.files-summary', (n) => n.textContent), /production\.env/);
    assert.equal(await page.$$eval('#modal-body .diff-file', (n) => n.some((d) => d.textContent === 'production.env')), true);
    await saveAndWait(page);

    assert.equal(await page.$eval('#drift-panel', (n) => n.hidden), true);
    assert.deepEqual(entryLines(dir), before);
    const text = read(dir, 'production.env');
    assert.ok(text.indexOf('IMAGES_HOST=') < text.indexOf('IMAGES_PORT='), 'canonical order');
  });
});

test('inline comments that every layer repeats are imported as descriptions with one entry and one Undo', { skip }, async () => {
  const legacy = (dir) => {
    const section = banner('Mail', true).join('\n');
    fs.writeFileSync(path.join(dir, 'default.env'), [section, 'MAIL_HOST=smtp.example.test # SMTP host', 'MAIL_PORT=25 # SMTP port', 'MAIL_FROM=info@example.test # Sender', ''].join('\n'));
    fs.writeFileSync(path.join(dir, 'production.env'), [section, 'MAIL_PORT=587 # SMTP port', 'MAIL_HOST=smtp.prod.example.test # SMTP host', 'MAIL_FROM=ops@example.test # Production sender', ''].join('\n'));
    fs.writeFileSync(path.join(dir, '.gitignore'), '*.decrypt.key\n*.bak\n.vault-*\n');
  };
  await withEditor(legacy, size, async ({ page, dir }) => {
    const before = entryLines(dir);
    await setView(page, 'structure');
    const button = '.drift-import';
    assert.equal(await page.$eval(button, (n) => n.textContent), 'Import 2 inline comments as descriptions');
    assert.equal(await page.$eval('.drift-sync', (n) => n.textContent), 'Synchronise all layers');
    await page.click('.drift-toggle');
    await page.click('.drift-import-list summary');
    assert.deepEqual(await page.$$eval('.drift-import-list li', (n) => n.map((li) => li.textContent)), ['MAIL_HOST SMTP host', 'MAIL_PORT SMTP port']);
    await page.click('#expand-all');
    await shot(page, 'web-drift-import');

    await page.click(button);
    assert.deepEqual(await queueNames(page), ['Import 2 descriptions']);
    assert.equal(await page.$(button), null, 'nothing left to import');
    await page.click('#queue-list button'); // the one Undo
    assert.deepEqual(await queueNames(page), []);
    await page.click(button);
    await previewReady(page);
    const files = await page.$eval('.files-summary', (n) => n.textContent);
    assert.match(files, /default\.env/);
    assert.match(files, /production\.env/);
    await saveAndWait(page);

    for (const file of ['default.env', 'production.env']) {
      const text = read(dir, file);
      assert.match(text, /# SMTP host\nMAIL_HOST=/, file);
      assert.match(text, /# SMTP port\nMAIL_PORT=/, file);
      assert.doesNotMatch(text, /MAIL_HOST=\S+ #/, file);
      assert.doesNotMatch(text, /MAIL_PORT=\S+ #/, file);
    }
    assert.match(read(dir, 'default.env'), /MAIL_FROM=info@example\.test # Sender/); // differing notes stay layer notes
    assert.match(read(dir, 'production.env'), /MAIL_FROM=ops@example\.test # Production sender/);
    const values = (text) => text.map((line) => line.replace(/ #.*$/, ''));
    for (const [file, lines] of Object.entries(entryLines(dir))) assert.deepEqual(values(lines), values(before[file]), file);
    assert.equal(await page.$eval('#drift-panel', (n) => n.hidden), true);
    await page.click('#expand-all');
    assert.equal(await page.$eval(itemSel('key:MAIL_HOST') + ' .tree-description', (n) => n.textContent), 'SMTP host');
  });
});

test('a key moved into a section lands among its own keys, before the first subsection', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    await setView(page, 'structure');
    // Only the groups this test needs, so nothing scrolls: the edge autoscroll would move rows under the pointer.
    for (const name of ['Billing', 'Gateway', 'Mail', 'Bounce']) await page.click(await groupSel(page, name));
    assert.equal(await page.$eval('#structure-tree', (n) => n.scrollTop), 0);
    await dragItem(page, itemSel('key:BOUNCE_HOST'), await groupSel(page, 'Billing')); // on the section header
    let tree = await fullTree(page);
    const billing = tree.findIndex(([, text]) => text === 'Billing');
    assert.deepEqual(tree.slice(billing + 1, billing + 5).map(([, text]) => text), ['BILLING_CURRENCY', 'BILLING_TAX_MODE', 'BOUNCE_HOST', 'Gateway']);
    assert.equal(tree[billing + 3][0], 2);

    // after the last row of a subsection: the end of that subsection
    await dragItem(page, itemSel('key:BILLING_TAX_MODE'), itemSel('key:GATEWAY_LIMIT'), 0.75);
    tree = await fullTree(page);
    const limit = tree.findIndex(([, text]) => text === 'GATEWAY_LIMIT');
    assert.deepEqual(tree.slice(limit, limit + 2), [[3, 'GATEWAY_LIMIT'], [3, 'BILLING_TAX_MODE']]);

    await previewReady(page);
    await saveAndWait(page);
    const section = readStructure(dir).sections.find((s) => s.name === 'Billing');
    assert.deepEqual(section.items.map((item) => item.key ?? item.group).slice(0, 4), ['BILLING_CURRENCY', 'BOUNCE_HOST', 'Gateway', 'Invoices']);
    assert.ok(section.items.find((item) => item.group === 'Gateway').items.some((item) => item.key === 'BILLING_TAX_MODE'));
    const text = read(dir, 'default.env');
    assert.ok(text.indexOf('BOUNCE_HOST=') < text.indexOf(' Gateway '), 'before the Gateway banner');
  });
});

test('density holds with a note under every header', { skip }, async () => {
  const withNotes = (dir) => {
    densityVault(dir);
    const document = readStructure(dir);
    for (const section of document.sections) {
      section.note = 'Section note with **bold** text\n\nand a second paragraph';
      for (const item of section.items) if (item.group) item.note = 'Short note of ' + item.group + '\nsecond line';
    }
    writeStructure(dir, document);
  };
  await withEditor(withNotes, size, async ({ page }) => {
    await tab(page, 'All');
    assert.equal(await page.$$eval('tr.section .note-line, tr.subsection .note-line', (n) => n.length), 3 + 10);
    const sizes = await page.evaluate(() => {
      const wrap = document.querySelector('#grid-wrap');
      const area = wrap.getBoundingClientRect();
      const head = document.querySelector('#grid thead').getBoundingClientRect();
      const rows = [...document.querySelectorAll('tr')].filter((row) => row.querySelector('th[scope=row]'));
      const cells = [...rows[0].querySelectorAll('td.cell-td')];
      return {
        total: rows.length,
        rows: rows.filter((row) => { const b = row.getBoundingClientRect(); return b.top >= head.bottom && b.bottom <= area.top + wrap.clientHeight; }).length,
        layers: cells.filter((cell) => { const b = cell.getBoundingClientRect(); return b.left >= area.left && b.right <= area.left + wrap.clientWidth + 1; }).length,
      };
    });
    assert.equal(sizes.total, 40);
    assert.ok(sizes.rows >= 25, `fully visible rows: ${sizes.rows}`);
    assert.ok(sizes.layers >= 6, `fully visible layers: ${sizes.layers}`);
    console.log('density with notes:', JSON.stringify(sizes));
  });
});
