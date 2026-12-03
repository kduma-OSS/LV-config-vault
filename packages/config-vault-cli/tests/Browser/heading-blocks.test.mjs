// A heading moves together with its run (the keys after it up to the next heading, separator or group end), lands only at run
// boundaries, and its row keeps the note link and the menu next to the label. See "Web editor" in packages/config-vault-cli/README.md.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
  skipReason, withEditor, setView, groupSel, groupMenu, headingSel, separatorSel, itemSel, treeItems, previewReady, saveAndWait, beginDrag, dragItem, shot,
} from './harness.mjs';
import { banner } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };
const BAR = '#'.repeat(60);
const heading = (title) => banner(title, false)[1];
const LOGIN = 'Dane logowania do banku';
const ACCOUNTS = 'Numery Kont Bankowych';
const lines = (dir, file) => fs.readFileSync(path.join(dir, file), 'utf8').split('\n');
const queueNames = (page) => page.$$eval('#queue-list .q-name', (nodes) => nodes.map((n) => n.textContent));
const treeText = (page) => treeItems(page).then((items) => items.map((i) => i.text));
const layer = (...parts) => parts.join('\n') + '\n';

const START = ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'EMSZMAL_API_ID', 'EMSZMAL_API_KEY', LOGIN, 'BANK_LOGIN', 'BANK_PASSWORD', 'BANK_PIN', 'BANK_TOKEN', 'BANK_URL',
  ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR', 'Webhooks', 'Mail'];

/** emSzmal API with two runs (five keys and two) and a sublayer that has only some keys of them; Webhooks; Mail with a separator. */
function blockVault(dir) {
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
    'MAIL_HOST=smtp.example.test', '',
    BAR, '',
    'MAIL_USER=user',
  ));
  fs.writeFileSync(path.join(dir, 'production.env'), layer(
    ...banner('Integrations', true), '',
    ...banner('emSzmal API', false), '',
    heading(LOGIN), '',
    'BANK_LOGIN=prod', 'BANK_PIN=9999', '',
    heading(ACCOUNTS),
    'ACCOUNT_PLN=PL99',
  ));
}

async function openTree(page, ...groups) {
  await setView(page, 'structure');
  for (const group of groups) await page.click(await groupSel(page, group));
}

const classes = (page, selector) => page.$eval(selector, (n) => [...n.classList]);

test('a heading moves with its whole run, one queue entry, one Undo; a sublayer with only some of the keys follows', { skip }, async () => {
  await withEditor(blockVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'emSzmal API');
    assert.deepEqual(await treeText(page), START);
    const drag = await beginDrag(page, await headingSel(page, LOGIN));
    // every row of the block is dragged, the label says so
    assert.equal(await page.$eval('.drag-label', (n) => n.textContent), LOGIN + ' + 5 variables');
    const dragging = await page.$$eval('#structure-tree .dragging', (nodes) => nodes.map((n) => n.dataset.id));
    assert.deepEqual(dragging.slice(1), ['key:BANK_LOGIN', 'key:BANK_PASSWORD', 'key:BANK_PIN', 'key:BANK_TOKEN', 'key:BANK_URL']);
    assert.equal(dragging.length, 6);
    // in the middle of the other run: the line snaps to the end of that run
    await drag.over(itemSel('key:ACCOUNT_PLN'), 0.25);
    assert.ok((await classes(page, itemSel('key:ACCOUNT_EUR'))).includes('drop-after'), 'the line is drawn under the last key of the run');
    assert.ok(!(await classes(page, itemSel('key:ACCOUNT_PLN'))).includes('drop-before'));
    await shot(page, 'heading-block-drag');
    await drag.drop(itemSel('key:ACCOUNT_PLN'), 0.25);
    assert.deepEqual(await queueNames(page), ['Move heading ' + LOGIN + ' (5 variables)']);
    assert.deepEqual(await treeText(page), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'EMSZMAL_API_ID', 'EMSZMAL_API_KEY', ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR', LOGIN,
      'BANK_LOGIN', 'BANK_PASSWORD', 'BANK_PIN', 'BANK_TOKEN', 'BANK_URL', 'Webhooks', 'Mail']);

    // the preview lists the heading and its keys
    await page.click('#preview-btn');
    await page.waitForFunction(() => document.querySelector('#modal').open && !document.querySelector('#modal-save').hidden);
    const summary = await page.$eval('#modal-body', (n) => n.textContent);
    assert.match(summary, new RegExp('Move heading ' + LOGIN + ' with 5 variables.*BANK_LOGIN, BANK_PASSWORD, BANK_PIN, BANK_TOKEN, BANK_URL'));
    await page.click('#modal-close');

    // one Undo
    await page.click('#queue-list button');
    assert.deepEqual(await treeText(page), START);
    await dragItem(page, await headingSel(page, LOGIN), itemSel('key:ACCOUNT_EUR'), 0.75);
    await previewReady(page);
    await saveAndWait(page);

    const defaults = lines(dir, 'default.env');
    const accounts = defaults.indexOf(heading(ACCOUNTS));
    assert.deepEqual(defaults.slice(accounts, accounts + 3), [heading(ACCOUNTS), 'ACCOUNT_PLN=PL00', 'ACCOUNT_EUR=PL11']);
    const login = defaults.indexOf(heading(LOGIN));
    assert.ok(login > accounts);
    assert.deepEqual(defaults.slice(login + 1, login + 9), ['# Credentials used by the **bank** sync', '', 'BANK_LOGIN=jan', 'BANK_PASSWORD=pw', 'BANK_PIN=1234', 'BANK_TOKEN=tok', 'BANK_URL=https://bank.example.test', '']);
    const production = lines(dir, 'production.env');
    const at = (title) => production.indexOf(heading(title));
    assert.ok(at(ACCOUNTS) >= 0 && at(LOGIN) > at(ACCOUNTS), 'the sublayer follows: ' + production.join('|'));
    assert.deepEqual(production.slice(at(LOGIN) + 1).filter((line) => /^[A-Z_]+=/.test(line)), ['BANK_LOGIN=prod', 'BANK_PIN=9999']);
    assert.ok(production.indexOf('ACCOUNT_PLN=PL99') > at(ACCOUNTS) && production.indexOf('ACCOUNT_PLN=PL99') < at(LOGIN));
  });
});

test('a heading block dropped inside a run or at the start of a group snaps to a run boundary', { skip }, async () => {
  await withEditor(blockVault, size, async ({ page }) => {
    await openTree(page, 'Integrations', 'emSzmal API');
    const drag = await beginDrag(page, await headingSel(page, ACCOUNTS));
    // the start of the group has keys without a heading: the block goes before the first heading instead
    await drag.over(itemSel('key:EMSZMAL_API_ID'), 0.25);
    assert.ok((await classes(page, await headingSel(page, LOGIN))).includes('drop-before'));
    // inside the run of the bank login
    await drag.over(itemSel('key:BANK_PIN'), 0.75);
    assert.ok((await classes(page, itemSel('key:BANK_URL'))).includes('drop-after'));
    await drag.over(itemSel('key:EMSZMAL_API_KEY'), 0.75);
    assert.ok((await classes(page, await headingSel(page, LOGIN))).includes('drop-before'));
    await drag.drop(itemSel('key:EMSZMAL_API_ID'), 0.25);
    assert.deepEqual(await queueNames(page), ['Move heading ' + ACCOUNTS + ' (2 variables)']);
    assert.deepEqual(await treeText(page), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'EMSZMAL_API_ID', 'EMSZMAL_API_KEY', ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR', LOGIN,
      'BANK_LOGIN', 'BANK_PASSWORD', 'BANK_PIN', 'BANK_TOKEN', 'BANK_URL', 'Webhooks', 'Mail']);
  });
});

test('a heading block goes into another subsection; a name that is taken there blocks it', { skip }, async () => {
  await withEditor(blockVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'emSzmal API', 'Webhooks');
    await groupMenu(page, 'Webhooks', 'Add heading');
    await page.waitForSelector('input[aria-label="New heading in Integrations / Webhooks"]');
    await page.focus('input[aria-label="New heading in Integrations / Webhooks"]');
    await page.keyboard.type(LOGIN);
    await page.keyboard.press('Enter');
    assert.deepEqual(await queueNames(page), ['Add heading ' + LOGIN]);
    await dragItem(page, await headingSel(page, LOGIN), await groupSel(page, 'Webhooks'));
    assert.match(await page.$$eval('.toast', (nodes) => nodes.at(-1).textContent), /Cannot apply Move heading .*already exists in "Integrations \/ Webhooks"/);
    assert.deepEqual(await queueNames(page), ['Add heading ' + LOGIN], 'nothing was queued');

    // another name is fine: the block lands at the end of the group, its keys with it
    await dragItem(page, (await page.$$eval('#structure-tree [role=treeitem].heading', (n) => n.map((x) => x.dataset.id))).map((id) => itemSel(id))[1], await groupSel(page, 'Webhooks'));
    assert.deepEqual((await queueNames(page)).at(-1), 'Move heading ' + ACCOUNTS + ' (2 variables)');
    assert.deepEqual((await treeText(page)).slice(-8), ['Webhooks', 'WEBHOOK_URL', 'WEBHOOK_SECRET', LOGIN, ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR', 'Mail']);
    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    assert.deepEqual(defaults.slice(defaults.indexOf(heading(ACCOUNTS)), defaults.indexOf(heading(ACCOUNTS)) + 3), [heading(ACCOUNTS), 'ACCOUNT_PLN=PL00', 'ACCOUNT_EUR=PL11']);
    assert.ok(defaults.indexOf(heading(ACCOUNTS)) > defaults.indexOf('WEBHOOK_SECRET=s3'));
  });
});

test('a group dropped in the middle of a run becomes a heading after that run and takes none of its keys', { skip }, async () => {
  await withEditor(blockVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'emSzmal API');
    await dragItem(page, await groupSel(page, 'Webhooks'), itemSel('key:BANK_PIN'), 0.25);
    assert.deepEqual(await queueNames(page), ['Make Webhooks a heading in Integrations / emSzmal API']);
    assert.deepEqual(await treeText(page), ['Integrations', 'INTEGRATIONS_MODE', 'emSzmal API', 'EMSZMAL_API_ID', 'EMSZMAL_API_KEY', LOGIN, 'BANK_LOGIN', 'BANK_PASSWORD', 'BANK_PIN', 'BANK_TOKEN',
      'BANK_URL', 'Webhooks', 'WEBHOOK_URL', 'WEBHOOK_SECRET', ACCOUNTS, 'ACCOUNT_PLN', 'ACCOUNT_EUR', 'Mail']);
    await previewReady(page);
    await saveAndWait(page);
    const defaults = lines(dir, 'default.env');
    const login = defaults.indexOf(heading(LOGIN));
    assert.deepEqual(defaults.slice(login + 3, login + 8), ['BANK_LOGIN=jan', 'BANK_PASSWORD=pw', 'BANK_PIN=1234', 'BANK_TOKEN=tok', 'BANK_URL=https://bank.example.test']);
    assert.deepEqual(defaults.slice(defaults.indexOf(heading('Webhooks')) + 1, defaults.indexOf(heading('Webhooks')) + 3), ['WEBHOOK_URL=https://hook.example.test', 'WEBHOOK_SECRET=s3']);
  });
});

test('a heading move is skipped with a named reason when a key of its run moved on disk', { skip }, async () => {
  await withEditor(blockVault, size, async ({ page, dir }) => {
    await openTree(page, 'Integrations', 'emSzmal API');
    await dragItem(page, await headingSel(page, LOGIN), itemSel('key:ACCOUNT_EUR'), 0.75);
    assert.deepEqual(await queueNames(page), ['Move heading ' + LOGIN + ' (5 variables)']);
    // another session moves BANK_PIN out of the run, into Webhooks
    const file = path.join(dir, 'default.env');
    const text = fs.readFileSync(file, 'utf8').replace('BANK_PIN=1234\n', '').replace('WEBHOOK_SECRET=s3\n', 'WEBHOOK_SECRET=s3\nBANK_PIN=1234\n');
    fs.writeFileSync(file, text);
    await page.click('#preview-btn');
    await page.waitForFunction(() => document.querySelector('#modal-title').textContent === 'Conflict');
    await page.click('#modal-reload');
    await page.waitForFunction(() => !document.querySelector('#modal').open);
    assert.deepEqual(await queueNames(page), []);
    const notice = await page.$eval('#problems .skipped-notice', (n) => n.textContent);
    assert.match(notice, new RegExp('Move heading ' + LOGIN));
    assert.match(notice, /BANK_PIN is no longer under it/);
  });
});

for (const scheme of ['light', 'dark']) {
  test('heading and separator rows keep their note link and menu next to the content (' + scheme + ')', { skip }, async () => {
    await withEditor(blockVault, size, async ({ page }) => {
      await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: scheme }]);
      await openTree(page, 'Mail', 'Integrations', 'emSzmal API');
      const box = (selector, inside) => page.$eval(selector + ' ' + inside, (n) => { const r = n.getBoundingClientRect(); return { left: r.left, right: r.right }; });
      const row = await headingSel(page, LOGIN);
      const label = await box(row, '.heading-label');
      const note = await box(row, '.note-edit');
      const trigger = await box(row, '.menu-trigger');
      assert.ok(note.left - label.right < 400, 'the note link follows the heading: ' + (note.left - label.right));
      assert.ok(trigger.left - label.right < 400 && trigger.left > note.right - 1, 'the menu follows the note link: ' + (trigger.left - label.right));
      const mark = await separatorSel(page, 0);
      const start = await page.$eval(mark, (n) => n.getBoundingClientRect().left);
      const sep = await box(mark, '.menu-trigger');
      assert.ok(sep.left - start < 120, 'the separator menu sits near the start of its row: ' + (sep.left - start));
    });
  });
}
