// Shared helpers of the browser tests: a real `config-vault edit` server plus headless Chrome (puppeteer-core).
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

export const cliDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const CHROME_CANDIDATES = [
  process.env.CHROME_PATH,
  '/usr/bin/google-chrome',
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
].filter(Boolean);

export const chromePath = CHROME_CANDIDATES.find((candidate) => fs.existsSync(candidate)) ?? null;

/** A reason to skip the browser tests, or false when everything needed is there. In CI a missing tool is an error. */
export function skipReason() {
  let reason = false;
  if (!chromePath) reason = 'Google Chrome not found (set CHROME_PATH)';
  else if (!process.env.EDITOR_BINARY && !fs.existsSync(path.join(cliDir, 'vendor/autoload.php'))) {
    reason = 'packages/config-vault-cli/vendor is missing (run composer install there)';
  }
  if (reason && process.env.CI) throw new Error('Browser tests cannot run in CI: ' + reason);
  return reason;
}

export function tempDir(prefix = 'vault-editor-') {
  return fs.mkdtempSync(path.join(os.tmpdir(), prefix));
}

/** Starts `config-vault edit` on a random port and resolves with the one-time URL. */
export async function startEditor(vaultDir) {
  const args = ['edit', '--vault-dir=' + vaultDir, '--port=0'];
  const [command, full] = process.env.EDITOR_BINARY
    ? [process.env.EDITOR_BINARY, args]
    : [process.env.PHP || 'php', [path.join(cliDir, 'config-vault'), ...args]];
  const child = spawn(command, full, { cwd: cliDir, stdio: ['ignore', 'pipe', 'pipe'] });
  let output = '';
  const url = await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('editor did not print its URL:\n' + output)), 20_000);
    const onData = (chunk) => {
      output += chunk;
      const found = output.match(/http:\/\/127\.0\.0\.1:\d+\/\?token=[\w-]+/);
      if (found) { clearTimeout(timer); resolve(found[0]); }
    };
    child.stdout.on('data', onData);
    child.stderr.on('data', onData);
    child.once('exit', () => { clearTimeout(timer); reject(new Error('editor ended early:\n' + output)); });
  });
  return { url, stop: () => child.kill() };
}

/**
 * Starts an editor on the vault and opens it in Chrome.
 * `requests.preview` / `requests.save` collect the JSON bodies posted to /api/preview and /api/save.
 */
export async function openEditor(vaultDir, { width = 1680, height = 950 } = {}) {
  const { default: puppeteer } = await import('puppeteer-core');
  const server = await startEditor(vaultDir);
  let browser;
  try {
    browser = await puppeteer.launch({ executablePath: chromePath, args: ['--no-sandbox'] });
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const requests = { preview: [], save: [] };
    page.on('request', (request) => {
      const kind = { '/api/preview': 'preview', '/api/save': 'save' }[new URL(request.url()).pathname];
      if (kind && request.method() === 'POST') requests[kind].push(JSON.parse(request.postData()));
    });
    await page.setViewport({ width, height });
    await page.goto(server.url);
    await page.waitForSelector('th.name[scope=row]');
    return {
      page, requests, errors,
      close: async () => { await browser.close(); server.stop(); },
    };
  } catch (error) {
    await browser?.close();
    server.stop();
    throw error;
  }
}

/** Runs body with an open editor and always cleans up (browser, server, vault directory). */
export async function withEditor(makeVault, options, body) {
  const dir = tempDir();
  makeVault(dir);
  const editor = await openEditor(dir, options);
  try {
    await body({ ...editor, dir });
    if (editor.errors.length) throw new Error('page errors: ' + editor.errors.join('; '));
  } finally {
    await editor.close();
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

// ---------- page helpers ----------
export async function tab(page, title) {
  await page.evaluate((wanted) => {
    [...document.querySelectorAll('#section-tabs button')].find((b) => b.textContent.startsWith(wanted)).click();
  }, title);
}

export async function setView(page, name) {
  await page.click(name === 'structure' ? '#view-structure' : '#view-variables');
  await page.waitForFunction((n) => document.querySelector(n === 'structure' ? '#structure-wrap' : '#grid-wrap').hidden === false, {}, name);
}

/** Visible tree items in order: {id, level, text, expanded}. */
export function treeItems(page) {
  return page.$$eval('#structure-tree [role=treeitem]', (nodes) => nodes.map((n) => ({
    id: n.dataset.id,
    level: Number(n.getAttribute('aria-level')),
    text: n.querySelector('.tree-label').textContent,
    expanded: n.hasAttribute('aria-expanded') ? n.getAttribute('aria-expanded') === 'true' : null,
  })));
}

/** Clicks an item of a row's action menu in the matrix. */
export async function rowMenu(page, name, itemText) {
  await page.click(`th.name[data-name="${name}"] .menu-trigger`);
  await page.waitForFunction((n) => !!document.querySelector(`th.name[data-name="${n}"] .action-popover:popover-open`), {}, name);
  await page.evaluate((n, text) => {
    const button = [...document.querySelectorAll(`th.name[data-name="${n}"] .action-popover button`)].find((b) => b.textContent === text);
    button.click();
  }, name, itemText);
}

export function activeCell(page) {
  return page.evaluate(() => {
    const td = document.activeElement?.closest('td[data-name]');
    return td ? { name: td.dataset.name, col: td.dataset.col } : null;
  });
}

/** Opens the Visible layers dialog and hides the layer of this file. */
export async function hideLayer(page, file) {
  await page.click('#vault-menu .menu-trigger');
  await page.evaluate(() => [...document.querySelectorAll('#vault-menu .action-popover button')].find((b) => b.textContent === 'Visible layers…').click());
  await page.evaluate((f) => {
    const label = [...document.querySelectorAll('#modal-body label.layer-choice')].find((l) => l.textContent === f);
    label.querySelector('input').click();
  }, file);
  await page.click('#modal-close');
}
