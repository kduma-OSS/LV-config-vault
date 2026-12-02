// Fictional vaults for the browser tests. Every generator writes into an existing, empty directory.
import fs from 'node:fs';
import path from 'node:path';

const ENVIRONMENTS = ['development', 'production', 'production.ftp', 'production.worker', 'staging', 'testing'];
const SUFFIXES = [
  ['HOST', 'Service host'], ['PORT', 'Connection port'], ['TIMEOUT', 'Request timeout'], ['RETRIES', 'Maximum retries'],
  ['USER', 'Account name'], ['REGION', 'Deployment region'], ['MODE', 'Operating mode'], ['LIMIT', 'Rate limit'],
];

function write(dir, layout, defaults, environmentLines = {}) {
  fs.writeFileSync(path.join(dir, 'layout.json'), JSON.stringify(layout, null, 2));
  fs.writeFileSync(path.join(dir, 'default.env'), defaults.join('\n') + '\n');
  for (const env of ENVIRONMENTS) fs.writeFileSync(path.join(dir, env + '.env'), environmentLines[env] ?? '');
  fs.writeFileSync(path.join(dir, '.gitignore'), '*.decrypt.key\n*.bak\n.vault-*\n');
}

/** A subsection with `count` generated keys PREFIX_HOST, PREFIX_PORT, ... */
function family(prefix, group, count, defaults) {
  const items = SUFFIXES.slice(0, count).map(([suffix, description]) => {
    const key = prefix + '_' + suffix;
    defaults.push('# ' + description, key + '=' + (suffix === 'HOST' ? prefix.toLowerCase() + '.example.test' : '30'));
    return { key, description };
  });
  return { group, items };
}

function loose(key, description, defaults) {
  defaults.push('# ' + description, key + '=on');
  return { key, description };
}

/** 40 variables x 7 layers in three sections with subsections: the density fixture. */
export function densityVault(dir) {
  const families = { Storage: ['IMAGES', 'EXPORTS', 'IMPORTS', 'BACKUPS'], Mail: ['DELIVERY', 'BOUNCE', 'DIGEST'], Workers: ['IMPORT', 'EXPORT', 'REPORT'] };
  const sections = [];
  const lines = [];
  for (const [name, groups] of Object.entries(families)) {
    const items = [];
    for (const group of groups) {
      const members = [];
      for (const [suffix, description, value] of [['HOST', 'Service host', group.toLowerCase() + '.example.test'], ['PORT', 'Connection port', '443'], ['TIMEOUT', 'Request timeout', '30'], ['RETRIES', 'Maximum retries', '3']]) {
        const key = group + '_' + suffix;
        members.push({ key, description });
        lines.push('# ' + description, key + '=' + value);
      }
      items.push({ group, items: members });
    }
    sections.push({ name, items });
  }
  write(dir, { version: 1, sections }, lines, {
    production: '# Local image storage\nIMAGES_HOST=media.example.test\n#~ IMAGES_PORT=8080\n\n',
  });
}

/**
 * About 150 variables: seven sections, most with subsections. Billing has a section-level key before and one after its
 * subsections, Auth too. LEGACY_FLAG, OLD_ENDPOINT, SCRATCH_VALUE and TMP_DEBUG are defined but not in layout.json (Unassigned).
 */
export function largeVault(dir) {
  const defaults = [];
  const sections = [
    { name: 'Billing', items: [loose('BILLING_CURRENCY', 'Currency code', defaults), family('GATEWAY', 'Gateway', 8, defaults), family('INVOICES', 'Invoices', 6, defaults), family('REFUNDS', 'Refunds', 6, defaults), loose('BILLING_TAX_MODE', 'Tax calculation mode', defaults)] },
    { name: 'Mail', items: [family('DELIVERY', 'Delivery', 8, defaults), family('BOUNCE', 'Bounce', 6, defaults), family('DIGEST', 'Digest', 6, defaults)] },
    { name: 'Storage', items: [family('IMAGES', 'Images', 8, defaults), family('EXPORTS', 'Exports', 6, defaults), family('IMPORTS', 'Imports', 6, defaults), family('BACKUPS', 'Backups', 6, defaults)] },
    { name: 'Search', items: [family('INDEX', 'Index', 8, defaults), family('CACHE', 'Cache', 6, defaults), family('RANKING', 'Ranking', 6, defaults)] },
    { name: 'Observability', items: [family('LOGGING', 'Logging', 6, defaults), family('METRICS', 'Metrics', 6, defaults), family('TRACING', 'Tracing', 8, defaults)] },
    { name: 'Auth', items: [loose('AUTH_REALM', 'Realm name', defaults), family('SESSIONS', 'Sessions', 8, defaults), family('TOKENS', 'Tokens', 8, defaults), family('PROVIDERS', 'Providers', 8, defaults), loose('AUTH_DEBUG', 'Verbose authentication logging', defaults)] },
    { name: 'Workers', items: [family('QUEUE', 'Queue', 8, defaults), family('SCHEDULE', 'Schedule', 6, defaults), family('REPORTS', 'Reports', 6, defaults)] },
  ];
  for (const key of ['LEGACY_FLAG', 'OLD_ENDPOINT', 'SCRATCH_VALUE', 'TMP_DEBUG']) defaults.push(key + '=1');
  write(dir, { version: 1, sections }, defaults, { production: 'GATEWAY_HOST=pay.example.test\n', development: 'GATEWAY_HOST=localhost\n' });
}

/** A small vault whose layout.json has an unknown field: the editor shows the layout but cannot write it. */
export function readOnlyVault(dir) {
  const defaults = [];
  const sections = [{ name: 'Mail', items: [family('DELIVERY', 'Delivery', 4, defaults), loose('MAIL_FROM', 'Sender address', defaults)] }];
  write(dir, { version: 1, sections, owner: 'platform-team' }, defaults);
}
