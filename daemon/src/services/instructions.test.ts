import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { previewCatalog } from './catalog-preview.service.js';
import { DATA_NOTICE } from './instructions.js';

// Run: npm test (node --import tsx --test)
//
// The text a client gets at initialize: facts, notice, own text, guide. That
// nothing changes while none of the three settings is used is held by
// tools.snapshot.test.ts against the 1.4.1 baseline.

const baseline = (JSON.parse(readFileSync(new URL('./tools.baseline-1.4.1.json', import.meta.url), 'utf8')) as any[]);
const db = { name: 'shop', type: 'mysql', category: 'database' };
const told = async (config: Record<string, unknown>, services: unknown[] = [db]) =>
  (await previewCatalog({ serviceName: 'snap', _mcpConfig: { tool_style: 'merged', ...config }, _mcpAvailableServices: services })).instructions;

// The one difference to 1.4.1: where tools are shared, the example names a tool that is there.
const recorded = (shape: any): string => shape.style === 'merged'
  ? shape.instructions.replace(/ — e\.g\. `call_tool\("\w+_get_data_model", \{\}\)` — where `\w+` is the API name shown above\./, ', e.g. `call_tool("get_data_model", {})`.')
  : shape.instructions;

test('nothing set: facts and guide together are the 1.4.1 text, for every recorded shape', async () => {
  for (const shape of baseline) {
    const i = await told({ tool_style: shape.style, lazy_mode: shape.lazy, allow_writes: shape.writes }, shape.apis);
    assert.equal(i.sent, recorded(shape), shape.name);
    assert.equal(`${i.facts}\n${i.guide}`, i.sent, shape.name);
    assert.match(i.guide, /^## Getting Started\n/);
    assert.equal(i.own, '');
    assert.equal(i.notice, DATA_NOTICE, 'shown although it is not sent');
  }
});

test('the parts are sent in one order, with an empty line between them', async () => {
  const i = await told({ instructions: 'Amounts are in euros.', data_notice: true, standard_instructions: true });
  assert.equal(i.sent, [i.facts, DATA_NOTICE, 'Amounts are in euros.', i.guide].join('\n\n'));
  assert.equal((await told({ data_notice: true })).sent, [i.facts, DATA_NOTICE, i.guide].join('\n\n'));
  assert.equal((await told({ instructions: 'Amounts are in euros.' })).sent, [i.facts, 'Amounts are in euros.', i.guide].join('\n\n'));
});

test('the guide can be left out, the facts cannot', async () => {
  const off = await told({ standard_instructions: false, allow_writes: false });
  assert.equal(off.sent, off.facts);
  assert.match(off.facts, /^You are connected to the DreamFactory service "snap"\.\nTHIS SERVER IS READ-ONLY/);
  assert.match(off.facts, /\nAvailable database APIs: shop$/);
  assert.match(off.guide, /^## Getting Started/, 'still there to be looked at and copied');
  assert.equal((await told({ standard_instructions: 0 })).sent, (await told({ standard_instructions: 'false' })).sent);
  assert.equal((await told({ standard_instructions: null })).sent, (await told({})).sent);
});

test('the own text goes out as written, also where it names tools that are off', async () => {
  const own = 'Ask get_data_model first; then get_tables (see get_table_schema).\n\n1. `get_tables` - first\n  größer als 5 €  ';
  const i = await told({ instructions: own, disabled_tools: ['get_data_model', 'get_tables', 'get_table_schema'], standard_instructions: false });
  assert.equal(i.own, own);
  assert.equal(i.sent, `${i.facts}\n\n${own}`);
  assert.doesNotMatch(i.guide, /get_data_model/);
  assert.equal(i.bytes, new TextEncoder().encode(i.sent).length);
  assert.ok(i.bytes > i.sent.length, 'bytes, not characters');
});

test('settings of another kind count as not set', async () => {
  const plain = await told({});
  for (const config of [{ instructions: null }, { instructions: 7 }, { instructions: '' }, { data_notice: null }, { data_notice: 0 }]) {
    assert.equal((await told(config)).sent, plain.sent, JSON.stringify(config));
  }
});

test('where tools are shared, the example of the guide is a tool the server has', async () => {
  const preview = await previewCatalog({ serviceName: 'snap', _mcpConfig: { tool_style: 'merged', lazy_mode: 'on' }, _mcpAvailableServices: [db] });
  const example = /call_tool\("(\w+)"/.exec(preview.instructions.guide)?.[1];
  assert.ok(preview.tools.some(t => t.name === example), example);
});
