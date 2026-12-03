// Fictional vaults for the browser tests. Every generator writes into an existing, empty directory. The structure (sections,
// subsections, notes, descriptions) lives in the layer files as banners, exactly as the editor writes it: default.env carries
// the whole skeleton, every other layer only the groups where it has keys.
import fs from 'node:fs';
import path from 'node:path';

const ENVIRONMENTS = ['development', 'production', 'production.ftp', 'production.worker', 'staging', 'testing'];
const SUFFIXES = [
  ['HOST', 'Service host'], ['PORT', 'Connection port'], ['TIMEOUT', 'Request timeout'], ['RETRIES', 'Maximum retries'],
  ['USER', 'Account name'], ['REGION', 'Deployment region'], ['MODE', 'Operating mode'], ['LIMIT', 'Rate limit'],
];

/** The banner of a header: 60 characters wide, 5 lines for a section, 3 for a subsection (see StructureWriter::banner()). */
export function banner(title, section) {
  const full = '#'.repeat(60);
  const space = Math.max(6, 60 - [...title].length - 2);
  const left = Math.floor(space / 2);
  const line = '#'.repeat(left) + ' ' + title + ' ' + '#'.repeat(space - left);
  return section ? [full, full, line, full, full] : [full, line, full];
}

/** One layer file in the canonical form. `values`: key -> value or {value, disabled: true}; `full`: every group, even empty ones. */
export function renderLayer(sections, unassigned, values, full) {
  const out = [];
  const blank = (count) => {
    if (!out.length) return;
    let have = 0;
    while (have < out.length && out[out.length - 1 - have] === '') have++;
    for (; have < count; have++) out.push('');
  };
  const present = (item) => values[item.key] !== undefined;
  const entries = (items) => {
    for (const item of items.filter(present)) {
      const spec = values[item.key];
      const disabled = typeof spec === 'object' && spec.disabled;
      const value = typeof spec === 'object' ? spec.value : spec;
      for (const line of (item.description ?? '').split('\n').filter(Boolean)) out.push('# ' + line);
      out.push((disabled ? '#~ ' : '') + item.key + '=' + value);
    }
  };
  entries(unassigned);
  for (const section of sections) {
    const own = section.items.filter((item) => item.key);
    const groups = section.items.filter((item) => item.group);
    if (full || own.some(present) || groups.some((group) => group.items.some(present))) {
      blank(2);
      out.push(...banner(section.name, true));
      if (section.note) out.push(...section.note.split('\n').map((line) => ('# ' + line).trimEnd()), '');
      entries(own);
    }
    for (const group of groups) {
      if (!full && !group.items.some(present)) continue;
      blank(1);
      out.push(...banner(group.group, false));
      if (group.note) out.push(...group.note.split('\n').map((line) => ('# ' + line).trimEnd()), '');
      entries(group.items);
    }
  }
  return out.length ? out.join('\n') + '\n' : '';
}

/** `layers`: environment -> {key: value}; the values of default.env come from the items. */
function write(dir, sections, unassigned, layers = {}) {
  const everything = [...unassigned, ...sections.flatMap((s) => s.items.flatMap((i) => i.items ?? [i]))];
  const defaults = Object.fromEntries(everything.map((item) => [item.key, item.value]));
  fs.writeFileSync(path.join(dir, 'default.env'), renderLayer(sections, unassigned, defaults, true));
  for (const env of ENVIRONMENTS) fs.writeFileSync(path.join(dir, env + '.env'), renderLayer(sections, unassigned, layers[env] ?? {}, false));
  fs.writeFileSync(path.join(dir, '.gitignore'), '*.decrypt.key\n*.bak\n.vault-*\n');
}

/** A subsection with `count` generated keys PREFIX_HOST, PREFIX_PORT, ... */
function family(prefix, group, count) {
  const items = SUFFIXES.slice(0, count).map(([suffix, description]) => ({
    key: prefix + '_' + suffix,
    description,
    value: suffix === 'HOST' ? prefix.toLowerCase() + '.example.test' : '30',
  }));
  return { group, items };
}

const loose = (key, description) => ({ key, description, value: 'on' });

/** 40 variables x 7 layers in three sections with subsections: the density fixture. */
export function densityVault(dir) {
  const families = { Storage: ['IMAGES', 'EXPORTS', 'IMPORTS', 'BACKUPS'], Mail: ['DELIVERY', 'BOUNCE', 'DIGEST'], Workers: ['IMPORT', 'EXPORT', 'REPORT'] };
  const sections = Object.entries(families).map(([name, groups]) => ({
    name,
    items: groups.map((group) => ({
      group,
      items: [['HOST', 'Service host', group.toLowerCase() + '.example.test'], ['PORT', 'Connection port', '443'], ['TIMEOUT', 'Request timeout', '30'], ['RETRIES', 'Maximum retries', '3']]
        .map(([suffix, description, value]) => ({ key: group + '_' + suffix, description, value })),
    })),
  }));
  write(dir, sections, [], { production: { IMAGES_HOST: 'media.example.test', IMAGES_PORT: { value: '8080', disabled: true } } });
}

/**
 * About 150 variables: seven sections, most with subsections. Billing has two section-level keys before its subsections, Auth too (a
 * section's own keys always come before its subsections). LEGACY_FLAG, OLD_ENDPOINT, SCRATCH_VALUE and TMP_DEBUG are defined but in no
 * group (Unassigned).
 */
export function largeVault(dir) {
  const sections = [
    { name: 'Billing', items: [loose('BILLING_CURRENCY', 'Currency code'), loose('BILLING_TAX_MODE', 'Tax calculation mode'), family('GATEWAY', 'Gateway', 8), family('INVOICES', 'Invoices', 6), family('REFUNDS', 'Refunds', 6)] },
    { name: 'Mail', items: [family('DELIVERY', 'Delivery', 8), family('BOUNCE', 'Bounce', 6), family('DIGEST', 'Digest', 6)] },
    { name: 'Storage', items: [family('IMAGES', 'Images', 8), family('EXPORTS', 'Exports', 6), family('IMPORTS', 'Imports', 6), family('BACKUPS', 'Backups', 6)] },
    { name: 'Search', items: [family('INDEX', 'Index', 8), family('CACHE', 'Cache', 6), family('RANKING', 'Ranking', 6)] },
    { name: 'Observability', items: [family('LOGGING', 'Logging', 6), family('METRICS', 'Metrics', 6), family('TRACING', 'Tracing', 8)] },
    { name: 'Auth', items: [loose('AUTH_REALM', 'Realm name'), loose('AUTH_DEBUG', 'Verbose authentication logging'), family('SESSIONS', 'Sessions', 8), family('TOKENS', 'Tokens', 8), family('PROVIDERS', 'Providers', 8)] },
    { name: 'Workers', items: [family('QUEUE', 'Queue', 8), family('SCHEDULE', 'Schedule', 6), family('REPORTS', 'Reports', 6)] },
  ];
  const unassigned = ['LEGACY_FLAG', 'OLD_ENDPOINT', 'SCRATCH_VALUE', 'TMP_DEBUG'].map((key) => ({ key, value: '1' }));
  write(dir, sections, unassigned, { production: { GATEWAY_HOST: 'pay.example.test' }, development: { GATEWAY_HOST: 'localhost' } });
}

/** A small vault whose production.env has a value on several lines: the editor shows the structure but cannot write it. */
export function readOnlyVault(dir) {
  const sections = [{ name: 'Mail', items: [family('DELIVERY', 'Delivery', 4), loose('MAIL_FROM', 'Sender address')] }];
  write(dir, sections, [], {});
  fs.writeFileSync(path.join(dir, 'production.env'), banner('Mail', true).join('\n') + '\nMAIL_SIGNATURE="line one\nline two"\n');
}
