// Headings and separators in the web editor: shown in Structure and Variables, added, renamed, annotated, moved and removed,
// and saved as one-line banners and lone full lines into the layer files that have keys of their run.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
  skipReason, withEditor, setView, groupSel, groupMenu, keyMenu, headingSel, separatorSel, markMenu, itemSel, treeItems, fullTree,
  previewReady, saveAndWait, dragItem, shot, tab,
} from './harness.mjs';
import { banner } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };
const BAR = '#'.repeat(60);
const heading = (title) => banner(title, false)[1];
const LOGIN = 'Dane logowania do banku';
const ACCOUNTS = 'Numery Kont Bankowych';

const read = (dir, file) => fs.readFileSync(path.join(dir, file), 'utf8');
const lines = (dir, file) => read(dir, file).split('\n');
const queueNames = (page) => page.$$eval('#queue-list .q-name', (nodes) => nodes.map((n) => n.textContent));

/** An integration section in the style of a real vault: a subsection with two keys and two headings, another one, and Mail with a separator. */
function emszmalVault(dir) {
  const layer = (...parts) => parts.join('\n') + '\n';
  fs.writeFileSync(path.join(dir, '.gitignore'), '*.decrypt.key\n*.bak\n.vault-*\n');
  fs.writeFileSync(path.join(dir, 'default.env'), layer(
    ...banner('Integrations', true), '',
    'INTEGRATIONS_MODE=live', '',
    ...banner('emSzmal API', false), '',
    'EMSZMAL_API_ID=id-1', 'EMSZMAL_API_KEY=key-1', '',
    heading(LOGIN), '# Credentials used by the **bank** sync', '',
    'BANK_LOGIN=jan', 'BANK_PASSWORD=pw', 'BANK_PIN=1234', 'BANK_TOKEN=tok', 'BANK_URL=https://bank.example.test', '',
    heading(ACCOUNTS),
    'ACCOUNT_PLN=PL00', 'ACCOUNT_EUR=PL11', '',
    ...banner('Webhooks', false), '',
    'WEBHOOK_URL=https://hook.example.test', 'WEBHOOK_SECRET=s3', '',
    '', ...banner('Mail', true), '',
    'MAIL_HOST=smtp.example.test', 'MAIL_PORT=25', '',
    BAR, '',
    'MAIL_USER=user',
  ));
  fs.writeFileSync(path.join(dir, 'production.env'), layer(
    ...banner('Integrations', true), '',
    ...banner('Webhooks', false), '',
    'WEBHOOK_SECRET=prod',
  ));
}

/** Types a name into the inline field that is open and presses Enter. */
async function typeName(page, label, text) {
  await page.waitForSelector(`input[aria-label="${label}"]`);
  await page.focus(`input[aria-label="${label}"]`);
  await page.keyboard.type(text);
  await page.keyboard.press('Enter');
}

async function openTree(page, ...groups) {
  await setView(page, 'structure');
  for (const group of groups) await page.click(await groupSel(page, group));
}

const treeText = (page) => treeItems(page).then((items) => items.map((i) => i.text));

async function setText(page, selector, text) {
  await page.$eval(selector, (node, value) => {
    node.value = value;
    node.dispatchEvent(new Event('input', { bubbles: true }));
  }, text);
}

test('headings and separators show in Structure and Variables in file order, with their notes', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page }) => {
    // Variables: heading rows between the keys, the first line of the note, no checkbox or name cell
    await tab(page, 'Integrations');
    const rows = await page.$$eval('#grid tbody tr', (trs) => trs.map((tr) => tr.classList.contains('heading-row') ? 'H:' + tr.textContent
      : tr.classList.contains('separator-row') ? 'S' : tr.querySelector('th.name')?.dataset.name ?? '(' + tr.className + ')'));
    assert.deepEqual(rows.slice(0, 14), [
      '(section)', 'INTEGRATIONS_MODE', '(subsection)', 'EMSZMAL_API_ID', 'EMSZMAL_API_KEY',
      'H:' + LOGIN + 'Credentials used by the bank sync', 'BANK_LOGIN', 'BANK_PASSWORD', 'BANK_PIN', 'BANK_TOKEN', 'BANK_URL',
      'H:' + ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR',
    ]);
    assert.equal(await page.$eval('tr.heading-row .note-line strong', (n) => n.textContent), 'bank');
    assert.equal(await page.$$eval('tr.heading-row th[scope=colgroup]', (n) => n.length), 2);

    // a heading row is not taller than a variable row; the density budget of the plain matrix is checked by density.test.mjs
    const heights = await page.evaluate(() => ({
      heading: document.querySelector('tr.heading-row').getBoundingClientRect().height,
      key: document.querySelector('tr:has(th.name[data-name="BANK_PIN"])').getBoundingClientRect().height,
    }));
    assert.ok(heights.heading <= heights.key, JSON.stringify(heights));
    await shot(page, 'headings-variables');
    await tab(page, 'Mail');
    assert.equal(await page.$$eval('tr.separator-row', (n) => n.length), 1);

    // Structure: same order, headings at the level of the keys, a note collapsed to its first line
    await setView(page, 'structure');
    assert.deepEqual(await fullTree(page), [
      [1, 'Integrations'], [2, 'INTEGRATIONS_MODE'], [2, 'emSzmal API'], [3, 'EMSZMAL_API_ID'], [3, 'EMSZMAL_API_KEY'],
      [3, LOGIN], [3, 'BANK_LOGIN'], [3, 'BANK_PASSWORD'], [3, 'BANK_PIN'], [3, 'BANK_TOKEN'], [3, 'BANK_URL'],
      [3, ACCOUNTS], [3, 'ACCOUNT_PLN'], [3, 'ACCOUNT_EUR'],
      [2, 'Webhooks'], [3, 'WEBHOOK_URL'], [3, 'WEBHOOK_SECRET'],
      [1, 'Mail'], [2, 'MAIL_HOST'], [2, 'MAIL_PORT'], [2, 'separator'], [2, 'MAIL_USER'],
    ]);
    const login = await headingSel(page, LOGIN);
    assert.equal(await page.$eval(login + ' .note-line strong', (n) => n.textContent), 'bank');
    assert.equal(await page.$(login + ' .tree-check'), null, 'no checkbox on a heading');
    assert.equal(await page.$(`${await separatorSel(page)} .tree-check`), null);
    assert.equal(await page.$eval(login, (n) => n.getAttribute('aria-level')), '3');
    // the keys of a heading run are indented, the ones before the first heading are not
    const pad = (name) => page.$eval(itemSel('key:' + name), (n) => parseFloat(getComputedStyle(n).paddingLeft));
    assert.ok(await pad('BANK_PIN') > await pad('EMSZMAL_API_KEY'));
    const sep = await page.$eval(await separatorSel(page), (n) => n.getBoundingClientRect().height);
    const key = await page.$eval(itemSel('key:MAIL_HOST'), (n) => n.getBoundingClientRect().height);
    assert.ok(sep <= key * 0.6, `separator ${sep}px, key ${key}px`);
    await page.evaluate(() => document.querySelector('#structure-tree').scrollTo(0, 0));
    await shot(page, 'headings-structure');
  });
});

test('Add heading from a group menu and Insert heading above from a key: one banner line each, only in the layers that have keys of its run', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'Webhooks');
    await groupMenu(page, 'Webhooks', 'Add heading');
    await typeName(page, 'New heading in Integrations / Webhooks', 'Podpis');
    await keyMenu(page, 'WEBHOOK_SECRET', 'Insert heading above');
    await typeName(page, 'New heading above WEBHOOK_SECRET', 'Sekrety');
    assert.deepEqual(await queueNames(page), ['Add heading Podpis', 'Add heading Sekrety']);
    assert.deepEqual(await treeText(page), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'Webhooks', 'WEBHOOK_URL', 'Sekrety', 'WEBHOOK_SECRET', 'Podpis', 'Mail']);

    await previewReady(page);
    const summary = await page.$$eval('#modal-body ul.msg-list li', (n) => n.map((li) => li.textContent));
    assert.deepEqual(summary.slice(0, 2), ['Add heading Podpis → Integrations / Webhooks (at the end)', 'Add heading Sekrety → Integrations / Webhooks (before WEBHOOK_SECRET)']);
    await shot(page, 'headings-preview');
    await saveAndWait(page);

    const defaults = lines(dir, 'default.env');
    const at = defaults.indexOf(heading('Sekrety'));
    assert.ok(at > 0, defaults.join('\n'));
    assert.equal(defaults[at + 1], 'WEBHOOK_SECRET=s3');
    assert.equal(defaults[at - 1], '');
    assert.equal(defaults[at - 2], 'WEBHOOK_URL=https://hook.example.test');
    assert.ok(defaults.includes(heading('Podpis')), 'the empty trailing heading lives in default.env');
    assert.ok(defaults.indexOf(heading('Podpis')) > at);
    assert.equal(heading('Sekrety').length, 60);
    assert.match(heading('Sekrety'), /^#{3,} Sekrety #{3,}$/);

    const production = lines(dir, 'production.env');
    assert.equal(production.filter((line) => line === heading('Sekrety')).length, 1);
    assert.equal(production[production.indexOf(heading('Sekrety')) + 1], 'WEBHOOK_SECRET=prod');
    assert.ok(!production.includes(heading('Podpis')), 'no key of its run in production.env');
    assert.equal(production.filter((line) => /^#{3,} .* #{3,}$/.test(line) && !/^#+$/.test(line)).length, 3, 'two banner titles plus the heading');
  });
});

test('a heading is renamed, gets a note, and Remove heading keeps its keys', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'emSzmal API');
    await markMenu(page, await headingSel(page, ACCOUNTS), 'Rename');
    await page.waitForSelector(`input[aria-label="Name of heading ${ACCOUNTS}"]`);
    await page.$eval(`input[aria-label="Name of heading ${ACCOUNTS}"]`, (n) => { n.value = 'Konta'; });
    await page.keyboard.press('Enter');
    const text = await treeText(page);
    assert.deepEqual(text.slice(text.indexOf('Konta'), text.indexOf('Konta') + 3), ['Konta', 'ACCOUNT_PLN', 'ACCOUNT_EUR']);

    await markMenu(page, await headingSel(page, 'Konta'), 'Add note');
    const selector = 'textarea[aria-label="Note of Integrations / emSzmal API / Konta"]';
    await page.waitForSelector(selector);
    await setText(page, selector, 'IBAN of **every** account');
    await page.keyboard.down('Control');
    await page.keyboard.press('Enter');
    await page.keyboard.up('Control');
    assert.equal(await page.$eval((await headingSel(page, 'Konta')) + ' .note-line strong', (n) => n.textContent), 'every');

    await markMenu(page, await headingSel(page, LOGIN), 'Remove heading');
    assert.deepEqual(await queueNames(page), ['Rename heading ' + ACCOUNTS, 'Note of heading Konta changed', 'Remove heading ' + LOGIN]);
    assert.deepEqual((await treeText(page)).slice(2, 12), ['emSzmal API', 'EMSZMAL_API_ID', 'EMSZMAL_API_KEY', 'BANK_LOGIN', 'BANK_PASSWORD', 'BANK_PIN', 'BANK_TOKEN', 'BANK_URL', 'Konta', 'ACCOUNT_PLN']);

    await previewReady(page);
    await saveAndWait(page);
    const defaults = read(dir, 'default.env');
    assert.ok(!defaults.includes(LOGIN) && !defaults.includes('bank** sync'), 'the heading and its note are gone');
    assert.ok(!defaults.includes(ACCOUNTS));
    assert.ok(defaults.includes('\n' + heading('Konta') + '\n# IBAN of **every** account\n\nACCOUNT_PLN=PL00\nACCOUNT_EUR=PL11\n'), defaults);
    for (const key of ['BANK_LOGIN=jan', 'BANK_PASSWORD=pw', 'BANK_PIN=1234', 'BANK_TOKEN=tok', 'BANK_URL=https://bank.example.test']) assert.ok(defaults.includes(key + '\n'), key);
    assert.ok(defaults.indexOf('EMSZMAL_API_KEY=') < defaults.indexOf('BANK_LOGIN=') && defaults.indexOf('BANK_URL=') < defaults.indexOf(heading('Konta')));
    // the saved structure reads back the same way
    await setView(page, 'variables');
    await setView(page, 'structure');
    assert.ok((await treeText(page)).includes('Konta'));
    assert.ok(!(await treeText(page)).includes(LOGIN));
  });
});

test('a separator is added above a key, saved as a lone full line, and removed again', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'Webhooks');
    await keyMenu(page, 'WEBHOOK_SECRET', 'Insert separator above');
    assert.deepEqual(await queueNames(page), ['Add separator']);
    assert.deepEqual(await treeText(page), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'Webhooks', 'WEBHOOK_URL', 'separator', 'WEBHOOK_SECRET', 'Mail']);
    await groupMenu(page, 'Webhooks', 'Add separator');
    assert.equal((await treeText(page)).filter((text) => text === 'separator').length, 2);
    await previewReady(page);
    await saveAndWait(page);
    let defaults = lines(dir, 'default.env');
    const at = defaults.indexOf('WEBHOOK_SECRET=s3');
    assert.equal(defaults[at - 1], BAR);
    assert.equal(defaults[at - 2], '');
    assert.equal(defaults[at - 3], 'WEBHOOK_URL=https://hook.example.test');
    assert.equal(defaults[at + 2], BAR, 'the group-end separator follows the last key');
    const production = lines(dir, 'production.env');
    const secret = production.indexOf('WEBHOOK_SECRET=prod');
    assert.deepEqual(production.slice(secret - 2, secret + 1), ['', BAR, 'WEBHOOK_SECRET=prod'], 'the separator above its key reaches the layer that has the key');
    assert.equal(production.filter((line) => line === BAR).length, 7, 'six banner lines and the separator');

    // remove the first one again
    await page.click('#expand-all');
    await markMenu(page, await separatorSel(page, 0), 'Remove separator');
    assert.deepEqual(await queueNames(page), ['Remove separator']);
    await previewReady(page);
    await saveAndWait(page);
    defaults = lines(dir, 'default.env');
    const secret2 = defaults.indexOf('WEBHOOK_SECRET=s3');
    assert.equal(defaults[secret2 - 1], 'WEBHOOK_URL=https://hook.example.test', 'the removed separator left no blank line behind');
    assert.deepEqual(defaults.slice(secret2 + 1, secret2 + 3), ['', BAR], 'the separator at the end of the group stays');
    assert.equal(defaults[defaults.indexOf('MAIL_USER=user') - 1], BAR, 'so does the one of Mail');
    const after = lines(dir, 'production.env');
    assert.equal(after.filter((line) => line === BAR).length, 6, 'production.env lost its separator too');
  });
});

test('dragging a heading moves it with its run; a key dropped right after a heading lands first under it', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'emSzmal API');
    // the heading of the bank login goes below the last key of the group: its five keys come along, the other run stays intact
    await dragItem(page, await headingSel(page, LOGIN), itemSel('key:ACCOUNT_EUR'), 0.75);
    assert.deepEqual(await queueNames(page), ['Move heading ' + LOGIN + ' (5 variables)']);
    assert.deepEqual(await treeText(page), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'EMSZMAL_API_ID', 'EMSZMAL_API_KEY', ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR', LOGIN, 'BANK_LOGIN',
      'BANK_PASSWORD', 'BANK_PIN', 'BANK_TOKEN', 'BANK_URL', 'Webhooks', 'Mail']);

    // a key dropped on the lower half of a heading row becomes the first key of that run
    await dragItem(page, itemSel('key:EMSZMAL_API_KEY'), await headingSel(page, ACCOUNTS), 0.75);
    assert.deepEqual((await queueNames(page)).slice(-1), ['Move EMSZMAL_API_KEY']);
    assert.deepEqual((await treeText(page)).slice(3, 8), ['EMSZMAL_API_ID', ACCOUNTS, 'EMSZMAL_API_KEY', 'ACCOUNT_PLN', 'ACCOUNT_EUR']);

    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    const accounts = defaults.indexOf(heading(ACCOUNTS));
    assert.equal(defaults[accounts - 2], 'EMSZMAL_API_ID=id-1');
    assert.deepEqual(defaults.slice(accounts + 1, accounts + 4), ['EMSZMAL_API_KEY=key-1', 'ACCOUNT_PLN=PL00', 'ACCOUNT_EUR=PL11']);
    const login = defaults.indexOf(heading(LOGIN));
    assert.deepEqual(defaults.slice(login, login + 9), [heading(LOGIN), '# Credentials used by the **bank** sync', '', 'BANK_LOGIN=jan', 'BANK_PASSWORD=pw', 'BANK_PIN=1234', 'BANK_TOKEN=tok',
      'BANK_URL=https://bank.example.test', '']);
  });
});

test('Move to… moves a heading with its run to the end of another group', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'emSzmal API', 'Webhooks');
    await markMenu(page, await headingSel(page, ACCOUNTS), 'Move to…');
    await page.waitForSelector('select[aria-label="Destination group"]');
    const options = await page.$$eval('select[aria-label="Position in group"] option', (n) => n.map((o) => o.textContent));
    assert.deepEqual(options, ['At the end', 'Before heading ' + LOGIN], 'only run boundaries are offered');
    await page.select('select[aria-label="Destination group"]', await page.$$eval('select[aria-label="Destination group"] option', (n) => n.find((o) => o.textContent === 'Integrations / Webhooks').value));
    await page.click('#modal-body button[type=submit]');
    assert.deepEqual(await queueNames(page), ['Move heading ' + ACCOUNTS + ' (2 variables)']);
    assert.deepEqual((await treeText(page)).slice(-7), ['Webhooks', 'WEBHOOK_URL', 'WEBHOOK_SECRET', ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR', 'Mail']);
    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    assert.deepEqual(defaults.slice(defaults.indexOf('WEBHOOK_SECRET=s3'), defaults.indexOf('WEBHOOK_SECRET=s3') + 5), ['WEBHOOK_SECRET=s3', '', heading(ACCOUNTS), 'ACCOUNT_PLN=PL00', 'ACCOUNT_EUR=PL11']);
    assert.ok(defaults.indexOf('BANK_URL=https://bank.example.test') < defaults.indexOf('WEBHOOK_URL=https://hook.example.test'));
  });
});

test('a heading with the name of another one in its group is refused in Add and Rename, and so are bad names and notes', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page }) => {
    await openTree(page, 'Integrations', 'emSzmal API');
    const toasts = (n) => page.$$eval('.toast', (nodes) => nodes.map((t) => t.textContent)).then((all) => all.slice(-n));
    await groupMenu(page, 'emSzmal API', 'Add heading');
    await typeName(page, 'New heading in Integrations / emSzmal API', LOGIN);
    assert.match((await toasts(1))[0], /Cannot apply Add heading .*already exists/);
    assert.deepEqual(await queueNames(page), []);
    assert.ok(await page.$('input[aria-label="New heading in Integrations / emSzmal API"]'), 'the field stays open');
    await page.keyboard.press('Escape');

    await markMenu(page, await headingSel(page, ACCOUNTS), 'Rename');
    await page.waitForSelector(`input[aria-label="Name of heading ${ACCOUNTS}"]`);
    await page.$eval(`input[aria-label="Name of heading ${ACCOUNTS}"]`, (n, value) => { n.value = value; }, LOGIN);
    await page.keyboard.press('Enter');
    assert.match((await toasts(1))[0], /Cannot apply Rename heading .*already exists/);
    assert.deepEqual(await queueNames(page), []);
    await page.keyboard.press('Escape');

    // names follow the server's rules
    await groupMenu(page, 'emSzmal API', 'Add heading');
    await typeName(page, 'New heading in Integrations / emSzmal API', 'A == B');
    assert.match((await toasts(1))[0], /heading name/);
    assert.deepEqual(await queueNames(page), []);
    await page.keyboard.press('Escape');

    // a note must follow the limits of group notes
    await markMenu(page, await headingSel(page, LOGIN), 'Edit note');
    const selector = `textarea[aria-label="Note of Integrations / emSzmal API / ${LOGIN}"]`;
    await page.waitForSelector(selector);
    await setText(page, selector, '#### Banner ####\n'.repeat(1));
    await page.keyboard.down('Control');
    await page.keyboard.press('Enter');
    await page.keyboard.up('Control');
    assert.match(await page.$eval('.field-error:not([hidden])', (n) => n.textContent), /banner/);
    assert.deepEqual(await queueNames(page), []);
  });
});

test('a heading cannot be moved into a group that has one with its name', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page }) => {
    await openTree(page, 'Integrations', 'emSzmal API', 'Webhooks');
    await groupMenu(page, 'Webhooks', 'Add heading');
    await typeName(page, 'New heading in Integrations / Webhooks', ACCOUNTS);
    await markMenu(page, (await headingSel(page, ACCOUNTS)), 'Move to…'); // the first one in tree order is the one of emSzmal API
    await page.waitForSelector('select[aria-label="Destination group"]');
    await page.select('select[aria-label="Destination group"]', await page.$$eval('select[aria-label="Destination group"] option', (n) => n.find((o) => o.textContent === 'Integrations / Webhooks').value));
    await page.click('#modal-body button[type=submit]');
    assert.match(await page.$$eval('.toast', (nodes) => nodes.at(-1).textContent), /Cannot apply Move heading .*already exists in "Integrations \/ Webhooks"/);
    assert.deepEqual(await queueNames(page), ['Add heading ' + ACCOUNTS]);
    assert.equal(await page.$eval('#modal-title', (n) => n.textContent), 'Move heading ' + ACCOUNTS, 'the dialog stays open');
  });
});

test('a subsection never moves above the headings and keys of its section: dropped among them it becomes a heading', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page }) => {
    await openTree(page, 'Integrations');
    await dragItem(page, await groupSel(page, 'emSzmal API'), itemSel('key:INTEGRATIONS_MODE'), 0.25);
    assert.deepEqual(await queueNames(page), ['Make emSzmal API a heading in Integrations'], 'a level change, see regroup.test.mjs');
    // dropped on the first key of the own items (inside a run) it snaps to the end of that run, before the next subsection
    assert.deepEqual((await treeText(page)).slice(0, 4), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'EMSZMAL_API_ID'], 'a heading, not a subsection above the keys');
    await page.click('#queue-list button');
    assert.deepEqual((await treeText(page)).slice(0, 4), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'Webhooks']);
    const disabled = await page.evaluate((selector) => [...document.querySelectorAll(selector + ' .action-popover button')].filter((b) => b.disabled).map((b) => b.textContent), await groupSel(page, 'emSzmal API'));
    assert.deepEqual(disabled, ['Remove empty group', 'Move up'], 'the first subsection has no Move up, the section keys are no peers');
  });
});

test('the keyboard reaches headings and separators, and Move to… opens with M', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page }) => {
    await openTree(page, 'Integrations', 'emSzmal API', 'Mail');
    await page.focus(itemSel('key:EMSZMAL_API_KEY'));
    await page.keyboard.press('ArrowDown');
    const focused = () => page.evaluate(() => ({ role: document.activeElement.getAttribute('role'), text: document.activeElement.querySelector('.tree-label')?.textContent, tab: document.activeElement.tabIndex }));
    assert.deepEqual(await focused(), { role: 'treeitem', text: LOGIN, tab: 0 });
    assert.equal(await page.$$eval('#structure-tree [role=treeitem][tabindex="0"]', (n) => n.length), 1);
    await page.keyboard.press('Space'); // no selection of a heading
    assert.equal(await page.$eval('#selection-status', (n) => n.textContent), '');
    await page.keyboard.press('ArrowDown');
    assert.equal((await focused()).text, 'BANK_LOGIN');
    await page.focus(itemSel('key:MAIL_PORT'));
    await page.keyboard.press('ArrowDown');
    assert.deepEqual(await focused(), { role: 'treeitem', text: 'separator', tab: 0 });
    await page.keyboard.press('m');
    await page.waitForSelector('select[aria-label="Destination group"]');
    assert.equal(await page.$eval('#modal-title', (n) => n.textContent), 'Move separator');
    await page.keyboard.press('Escape');
    await page.focus(await headingSel(page, LOGIN));
    await page.keyboard.down('Shift');
    await page.keyboard.press('F10');
    await page.keyboard.up('Shift');
    await page.waitForFunction(() => !!document.querySelector('#structure-tree .action-popover:popover-open'));
    assert.deepEqual(await page.$$eval('#structure-tree .action-popover:popover-open button', (n) => n.map((b) => b.textContent)), ['Rename', 'Edit note', 'Move to…', 'Make section', 'Make subsection of…', 'Remove heading']);
  });
});

test('find in Structure matches heading names and heading notes', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await page.click('#find-btn');
    await page.type('#find-input', 'kont bank');
    assert.equal(await page.$eval('#find-status', (n) => n.textContent), '1 of 1');
    assert.equal(await page.$eval('#structure-tree [aria-current=true] .tree-label', (n) => n.textContent), ACCOUNTS);
    assert.equal(await page.$eval('#structure-tree [aria-current=true] mark', (n) => n.textContent), 'Kont Bank');
    await page.$eval('#find-input', (n) => { n.value = ''; });
    await page.type('#find-input', 'sync');
    assert.equal(await page.$eval('#find-status', (n) => n.textContent), '1 of 1');
    assert.equal(await page.$eval('#structure-tree [aria-current=true] .tree-label', (n) => n.textContent), LOGIN, 'matched by its note');
    assert.ok(await page.$('#structure-tree [role=treeitem].heading'), 'the heading is revealed in its collapsed groups');
    await shot(page, 'headings-find');
  });
});

test('the variables of a heading run can be filtered in Variables without orphan headings', { skip }, async () => {
  await withEditor(emszmalVault, size, async ({ page }) => {
    await page.type('#filter', 'ACCOUNT_PLN');
    assert.equal(await page.$$eval('tr.heading-row, tr.separator-row', (n) => n.length), 0, 'a filter shows keys only');
    assert.equal(await page.$$eval('th.name[data-name]', (n) => n.length), 1);
  });
});
