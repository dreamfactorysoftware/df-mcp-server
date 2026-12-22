import { test } from 'node:test';
import assert from 'node:assert/strict';
import { baseTools } from './tools.service.js';
import type { ApiConfig } from '../types.js';

// Run: npm test (node --import tsx --test)
//
// What Data Masking changed in a read (X-DreamFactory-Masking-Rewrites) reaches
// the agent, and an aggregate it dropped is an error, not a row id.

const hr: ApiConfig = { name: 'hr', baseUrl: 'http://df/api/v2/hr', category: 'database', type: 'mysql' };
const realFetch = globalThis.fetch;
test.after(() => { globalThis.fetch = realFetch; });

let requests = 0;
function answer(body: unknown, rewrites?: string, status = 200): void {
  requests = 0;
  globalThis.fetch = (async () => {
    requests++;
    return new Response(JSON.stringify(body), { status, headers: rewrites ? { 'X-DreamFactory-Masking-Rewrites': rewrites } : {} });
  }) as typeof fetch;
}
const run = async (tool: string, args: object) => {
  const r = await baseTools({ semanticCatalog: true }).find(t => t.name === tool)!.handler({ table_name: 't', ...args }, {}, hr, { apiKey: 'k' }, {});
  return JSON.parse((r.content[0] as any).text);
};
const count = { aggregates: [{ function: 'COUNT', field: '*', alias: 'n' }] };
const max = { aggregates: [{ function: 'MAX', field: 'ssn', alias: 'm' }] };

test('no header: results are exactly what they were', async () => {
  answer({ resource: [{ COUNT_ALL: 0 }] });
  assert.deepEqual(await run('aggregate_data', count), { results: [{ n: 0 }], mode: 'server-side' });
  answer({ resource: [] });
  assert.deepEqual(await run('get_table_data', {}), { resource: [] });
  answer(7);
  assert.equal(await run('get_table_data', { count_only: true }), 7);
});

test('a filter on a masked column: the note names it and says the result is not zero', async () => {
  answer({ resource: [{ COUNT_ALL: 0 }] }, 'filter:full%20name, filter:ssn');
  const agg = await run('aggregate_data', count);
  assert.deepEqual(agg.results, [{ n: 0 }]);
  assert.equal(Object.keys(agg)[0], 'masking_note');
  assert.match(agg.masking_note, /not applied.*full name, ssn\..*do not report it as zero/);

  answer({ resource: [] }, 'filter:ssn');
  assert.match((await run('get_table_data', { filter: 'ssn like 1%' })).masking_note, /ssn/);
  answer(0, 'filter:*');
  const counted = await run('get_table_data', { count_only: true });
  assert.equal(counted.result, 0);
  assert.match(counted.masking_note, /could not check.*do not report it as zero/);
  answer({ resource: [] }, 'filter:ssn, +4 more');
  assert.match((await run('get_table_data', {})).masking_note, /\+4 more/);
});

test('a dropped grouping or sort is named, without the zero warning', async () => {
  answer({ resource: [{ COUNT_ALL: 600 }] }, 'order:ssn, group:ssn');
  const { masking_note, results } = await run('aggregate_data', { ...count, group_by: ['ssn'] });
  assert.deepEqual(results, [{ n: 600 }]);
  assert.equal(masking_note, 'Grouping on masked columns was left out: ssn.');
  answer({ resource: [{ id: 1 }] }, 'order:ssn');
  assert.equal((await run('get_table_data', { order: 'ssn' })).masking_note, 'Sort on masked columns was left out: ssn.');
});

test('an aggregate masking dropped is an error, and is not computed client-side', async () => {
  for (const extra of [{}, { group_by: ['plan'] }]) {
    answer({ resource: [{ member_id: 1 }, { member_id: 2 }] }, 'fields:ssn');
    await assert.rejects(run('aggregate_data', { ...max, ...extra }), /^Error: MAX\(ssn\) was not calculated\. The column is probably masked/);
    assert.equal(requests, 1, 'no second, client-side attempt');
  }
  // One of two dropped; and dropped with no rows at all to show it.
  answer({ resource: [{ COUNT_ALL: 5 }] }, 'fields:ssn');
  await assert.rejects(run('aggregate_data', { aggregates: [...count.aggregates, ...max.aggregates] }), /^Error: MAX\(ssn\) was not/);
  answer({ resource: [] }, 'fields:ssn');
  await assert.rejects(run('aggregate_data', max), /MAX\(ssn\) was not/);
});

test('aggregate keys a database folds, cuts at its identifier limit or writes per byte still count', async () => {
  const long = 'c'.repeat(80);
  for (const [field, key] of [['ssn', 'max_ssn'], [long, `max_${long}`.slice(0, 63)], [long, `MAX_${long}`.slice(0, 30)], ['pr\u00e9nom', 'MAX_pr__nom']]) {
    answer({ resource: [{ [key]: 5 }] });
    assert.equal((await run('aggregate_data', { aggregates: [{ function: 'MAX', field }] })).results[0][key], 5, key);
  }
  // No groups is a result.
  answer({ resource: [] });
  assert.deepEqual((await run('aggregate_data', { ...max, group_by: ['plan'] })).results, []);
});

test('a service that ignores aggregate fields has them worked out from its rows', async () => {
  answer({ resource: [{ ssn: 3 }, { ssn: 7 }] });
  const { results, mode } = await run('aggregate_data', max);
  assert.equal(mode, 'client-side-fallback');
  assert.equal(Object.values(results[0])[0], 7);
});
