// Signing in the web editor, inside the redesigned UI: the banner under the toolbar (Variables and Structure), the offer after a save,
// and what counts as a change worth signing (a value or a parked definition) and what does not (the layout).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import {
  cliDir, skipReason, withEditor, tab, setView, groupMenu, fullTree, previewReady, saveAndWait, shot,
} from './harness.mjs';
import { densityVault } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };

// An Ed25519 signing key made here: the seed and the public key, both base64 (the formats of VAULT_SIGNING_KEY and VAULT_SIGNING_PUBLIC_KEYS).
function signingKey() {
  const seed = crypto.randomBytes(32);
  const pkcs8 = Buffer.concat([Buffer.from('302e020100300506032b657004220420', 'hex'), seed]);
  const spki = crypto.createPublicKey(crypto.createPrivateKey({ key: pkcs8, format: 'der', type: 'pkcs8' })).export({ format: 'der', type: 'spki' });

  return { seed: seed.toString('base64'), publicKey: spki.subarray(spki.length - 32).toString('base64') };
}

/** Runs a body with the editor of a vault whose environments are all signed and whose editor has the key (and the trust anchor). */
async function withSignedVault(body) {
  const key = signingKey();
  const saved = { key: process.env.VAULT_SIGNING_KEY, anchor: process.env.VAULT_SIGNING_PUBLIC_KEYS };
  process.env.VAULT_SIGNING_KEY = key.seed;
  process.env.VAULT_SIGNING_PUBLIC_KEYS = key.publicKey;
  const make = (dir) => {
    densityVault(dir);
    execFileSync(process.env.PHP || 'php', [path.join(cliDir, 'config-vault'), 'sign', '--all', '--force', '--vault-dir=' + dir], { cwd: cliDir, env: process.env, stdio: 'pipe' });
  };
  try {
    await withEditor(make, size, body);
  } finally {
    for (const [name, value] of [['VAULT_SIGNING_KEY', saved.key], ['VAULT_SIGNING_PUBLIC_KEYS', saved.anchor]]) {
      if (value === undefined) delete process.env[name]; else process.env[name] = value;
    }
  }
}

const read = (dir, file) => fs.readFileSync(path.join(dir, file), 'utf8');
const bannerText = (page) => page.$eval('#sign-banner', (n) => (n.hidden ? null : n.textContent));
const dialogOpen = (page) => page.$eval('#sign-dialog', (n) => n.open);

async function setValue(page, name, column, value) {
  await tab(page, 'All');
  await page.click(`td[data-name="${name}"][data-col="${column}"] .val`);
  await page.waitForSelector('input[aria-label^="Value of"]');
  await page.$eval('input[aria-label^="Value of"]', (n) => n.select());
  await page.type('input[aria-label^="Value of"]', value);
  await page.keyboard.press('Enter');
}

async function setText(page, selector, text) {
  await page.$eval(selector, (node, value) => {
    node.value = value;
    node.dispatchEvent(new Event('input', { bubbles: true }));
  }, text);
}

test('a signed vault shows no banner, and a layout-only save in Structure keeps it that way', { skip }, async () => {
  await withSignedVault(async ({ page, dir }) => {
    assert.equal(await bannerText(page), null);
    await setView(page, 'structure');
    await fullTree(page);
    await groupMenu(page, 'IMAGES', 'Edit note');
    await page.waitForSelector('textarea[aria-label="Note of Storage / IMAGES"]');
    await setText(page, 'textarea[aria-label="Note of Storage / IMAGES"]', 'Only presentation');
    await page.keyboard.down('Control');
    await page.keyboard.press('Enter');
    await page.keyboard.up('Control');
    await previewReady(page);
    await saveAndWait(page);

    assert.match(read(dir, 'default.env'), /Only presentation/);
    assert.equal(await dialogOpen(page), false);
    assert.equal(await bannerText(page), null);
    await shot(page, 'sign-layout-only-structure');
  });
});

test('a value save offers to sign, the banner follows in both views, and Sign signs what the save made unsigned', { skip }, async () => {
  await withSignedVault(async ({ page, dir }) => {
    await setValue(page, 'IMAGES_HOST', 'production', 'media2.example.test');
    await previewReady(page);
    await saveAndWait(page);

    await page.waitForFunction(() => document.querySelector('#sign-dialog').open);
    assert.match(await page.$eval('#sign-body', (n) => n.textContent), /production/);
    await shot(page, 'sign-offer');
    await page.click('#sign-later');
    await page.waitForFunction(() => !document.querySelector('#sign-dialog').open);

    // the banner stays, under the toolbar, in Variables and in Structure; Sign is a primary button like Preview
    const text = await bannerText(page);
    assert.match(text, /Unsigned: production/);
    assert.equal(await page.$eval('#sign-btn', (n) => n.disabled), false);
    await shot(page, 'sign-banner-variables');
    await setView(page, 'structure');
    assert.match(await bannerText(page), /Unsigned: production/);
    await shot(page, 'sign-banner-structure');
    await setView(page, 'variables');

    // pending changes block Sign
    await setValue(page, 'IMAGES_PORT', 'default', '444');
    assert.equal(await page.$eval('#sign-btn', (n) => n.disabled), true);
    await page.click('#discard-btn');
    await page.waitForFunction(() => !document.querySelector('#sign-btn').disabled);

    await page.evaluate(() => document.querySelectorAll('.toast').forEach((n) => n.remove()));
    await page.click('#sign-btn');
    await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((t) => t.textContent.startsWith('Signed production')));
    assert.equal(await bannerText(page), null);
    assert.ok(fs.existsSync(path.join(dir, 'production.sig')));
  });
});

test('restoring a disabled definition makes the environment unsigned: it is loaded now', { skip }, async () => {
  await withSignedVault(async ({ page, dir }) => {
    await tab(page, 'All');
    await page.click('td[data-name="IMAGES_PORT"][data-col="production"] .menu-trigger');
    await page.waitForFunction(() => !!document.querySelector('td[data-name="IMAGES_PORT"][data-col="production"] .action-popover:popover-open'));
    await page.$$eval('td[data-name="IMAGES_PORT"][data-col="production"] .action-popover button', (buttons) => buttons.find((b) => b.textContent === 'Enable definition').click());
    await previewReady(page);
    await saveAndWait(page);

    assert.match(read(dir, 'production.env'), /^IMAGES_PORT=8080$/m);
    await page.waitForFunction(() => document.querySelector('#sign-dialog').open);
    assert.match(await page.$eval('#sign-body', (n) => n.textContent), /production/);
  });
});
