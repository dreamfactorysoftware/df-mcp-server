import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { createServer, parseMcpConfig } from '../utils/utils.js';
import { SessionService } from './session.service.js';
import { handleError, WRITE_VERBS } from './tool-utils.js';
import type { ApiConfig, ToolStyle, CustomToolDefinition } from '../types.js';
import type { LazyMode } from './lazy.service.js';

// These tests exercise function custom tools, which are opt-in (see function-tools.test.ts).
process.env.MCP_ALLOW_FUNCTION_TOOLS = 'true';

// Run: npm test (node --import tsx --test)
//
// Server-wide writes switch (issue #67): with allow_writes=false the daemon
// never registers a write verb — prefixed or merged style, database or file —
// so tools/list cannot advertise one and the lazy facade's call_tool cannot
// reach one. Reads, list_apis and the all_* aggregators are untouched.
// Separately, a DreamFactory role denial must surface as a permission error,
// never as an authentication error.

const db = (name: string): ApiConfig => ({ name, baseUrl: `http://df/api/v2/${name}`, category: 'database', type: 'mysql' });
const file = (name: string): ApiConfig => ({ name, baseUrl: `http://df/api/v2/${name}`, category: 'file', type: 'local_file' });

async function connect(apiConfigs: ApiConfig[], opts: { style?: ToolStyle; lazy?: LazyMode; writes?: boolean; sessions?: SessionService; agent?: boolean } = {}) {
  const server = createServer('svc', apiConfigs, opts.sessions ?? new SessionService(), undefined, undefined, opts.lazy ?? 'off', opts.style ?? 'prefixed', opts.writes ?? true, { callerIsAgent: opts.agent });
  const client = new Client({ name: 'claude-code', version: '1' });
  const [a, b] = InMemoryTransport.createLinkedPair();
  await server.connect(a);
  await client.connect(b);
  return client;
}

const text = (r: any) => r.content[0].text as string;
const names = async (c: Client) => (await c.listTools()).tools.map(t => t.name);
const isWrite = (name: string) => [...WRITE_VERBS].some(v => name === v || name.endsWith(`_${v}`));

test('prefixed style: allow_writes=false drops every write verb, keeps reads and aggregators', async () => {
  const apis = [db('sales'), db('orders'), file('docs'), file('media')];
  const withWrites = await names(await connect(apis));
  const readOnly = await names(await connect(apis, { writes: false }));

  assert.ok(withWrites.some(isWrite), 'default advertises write verbs');
  assert.equal(readOnly.filter(isWrite).length, 0, `read-only must advertise no write verb, got ${readOnly.filter(isWrite)}`);
  for (const v of WRITE_VERBS) {
    assert.ok(!readOnly.includes(`sales_${v}`) && !readOnly.includes(`docs_${v}`), v);
  }
  // Everything that is not a write verb is still there.
  assert.deepEqual(readOnly.sort(), withWrites.filter(n => !isWrite(n)).sort());
  for (const keep of ['list_apis', 'all_get_tables', 'all_list_files', 'sales_get_table_data', 'sales_aggregate_data', 'docs_list_files', 'docs_get_file']) {
    assert.ok(readOnly.includes(keep), keep);
  }
});

test('merged style: allow_writes=false drops the shared write verbs', async () => {
  const apis = [db('sales'), db('orders')];
  const withWrites = await names(await connect(apis, { style: 'merged' }));
  const readOnly = await names(await connect(apis, { style: 'merged', writes: false }));

  assert.ok(withWrites.includes('delete_records'));
  assert.equal(readOnly.filter(isWrite).length, 0, `got ${readOnly.filter(isWrite)}`);
  assert.deepEqual(readOnly.sort(), withWrites.filter(n => !isWrite(n)).sort());
  assert.ok(readOnly.includes('get_table_data') && readOnly.includes('list_apis'));
});

test('lazy facade: call_tool / describe_tool / search_tools cannot reach a write verb', async () => {
  const client = await connect([db('sales'), file('docs')], { lazy: 'on', writes: false });
  assert.deepEqual((await names(client)).sort(), ['call_tool', 'describe_tool', 'fetch_more', 'list_tools', 'search_tools']);

  const call = await client.callTool({ name: 'call_tool', arguments: { name: 'sales_delete_records', arguments: { tableName: 't', ids: ['1'] } } });
  assert.equal(call.isError, true);
  assert.match(text(call), /unknown tool sales_delete_records/);

  const describe = await client.callTool({ name: 'describe_tool', arguments: { name: 'docs_delete_file' } });
  assert.equal(describe.isError, true);

  const hits = JSON.parse(text(await client.callTool({ name: 'search_tools', arguments: { query: 'create update delete records file folder procedure', limit: 50 } })));
  assert.ok(hits.tools.length > 0);
  assert.ok(hits.tools.every((t: any) => !isWrite(t.name)), `facade leaked ${hits.tools.map((t: any) => t.name)}`);

  // Reads still work through the facade.
  const ok = await client.callTool({ name: 'describe_tool', arguments: { name: 'sales_get_tables' } });
  assert.notEqual(ok.isError, true);
});

test('custom tools: allow_writes=false keeps GET api tools, hides non-GET api tools and function tools', async () => {
  const custom: CustomToolDefinition[] = [
    { name: 'ping_status', description: 'GET status', tool_type: 'api', http_method: 'GET', url: 'http://x/status', parameters: [] },
    { name: 'post_order', description: 'POST order', tool_type: 'api', http_method: 'POST', url: 'http://x/order', parameters: [] },
    { name: 'add_numbers', description: 'fn', tool_type: 'function', parameters: [], function: 'return 1;' },
  ];
  const build = (writes: boolean) => createServer('svc', [db('sales')], new SessionService(), undefined, custom, 'off', 'prefixed', writes);
  const open = async (server: any) => {
    const client = new Client({ name: 'claude-code', version: '1' });
    const [a, b] = InMemoryTransport.createLinkedPair();
    await server.connect(a);
    await client.connect(b);
    return client;
  };

  const on = await open(build(true));
  const onNames = await names(on);
  assert.ok(['ping_status', 'post_order', 'add_numbers'].every(n => onNames.includes(n)), 'default registers all custom tools');
  assert.doesNotMatch(on.getInstructions() ?? '', /hidden because writes are off/);

  const off = await open(build(false));
  const offNames = await names(off);
  assert.ok(offNames.includes('ping_status'), 'GET api tool kept');
  assert.ok(!offNames.includes('post_order'), 'POST api tool hidden');
  assert.ok(!offNames.includes('add_numbers'), 'function tool hidden');
  const instr = off.getInstructions() ?? '';
  assert.match(instr, /2 custom tools hidden because writes are off/);
  assert.match(instr, /custom tools are available: ping_status\./);
  assert.doesNotMatch(instr, /post_order|add_numbers/);
});

test('server instructions say the server is read-only only when writes are off', async () => {
  const on = await connect([db('sales'), file('docs')]);
  const off = await connect([db('sales'), file('docs')], { writes: false });
  assert.doesNotMatch(on.getInstructions() ?? '', /READ-ONLY/);
  assert.match(off.getInstructions() ?? '', /THIS SERVER IS READ-ONLY/);
  assert.doesNotMatch(off.getInstructions() ?? '', /create_records|call_stored_procedure|create_folder|delete_file/);
});

test('handleError: DF role denials are refusals, never authentication errors', () => {
  const denied401 = new Error('{"error":{"code":401,"message":"User is not authenticated.","status_code":401}}');
  const denied403 = new Error('{"error":{"code":403,"message":"Access Forbidden.","status_code":403}}');
  for (const e of [denied401, denied403]) {
    const msg = handleError(e, 'sales_delete_records');
    assert.equal(msg, 'Not allowed. Do not retry.');
    assert.doesNotMatch(msg, /Authentication Error/);
  }
  // A genuinely bad credential is still an authentication error.
  assert.match(handleError(new Error('{"error":{"code":401,"message":"Invalid token."}}'), 'x'), /^Authentication Error/);
});

test('caller_is_agent: only an explicit false counts', () => {
  assert.equal(parseMcpConfig({}).callerIsAgent, true);
  assert.equal(parseMcpConfig(undefined).callerIsAgent, true);
  assert.equal(parseMcpConfig({ caller_is_agent: true }).callerIsAgent, true);
  assert.equal(parseMcpConfig({ caller_is_agent: false }).callerIsAgent, false);
});

test('request_access is offered to agents only', async () => {
  for (const lazy of ['off', 'on'] as LazyMode[]) {
    const all = await names(await connect([db('sales')], { lazy, agent: true }));
    const others = await names(await connect([db('sales')], { lazy, agent: false }));
    if (lazy === 'off') assert.ok(all.includes('request_access'));
    assert.deepEqual(others, all.filter(n => n !== 'request_access'), lazy);
  }
  const client = await connect([db('sales')], { agent: false });
  const { tools } = await client.listTools();
  assert.doesNotMatch(JSON.stringify(tools) + client.getInstructions(), /request_access/);
});

test('a key-backed call denied by role reaches the client as isError', async () => {
  const original = globalThis.fetch;
  globalThis.fetch = (async () => new Response(
    JSON.stringify({ error: { code: 401, message: 'User is not authenticated.', status_code: 401 } }),
    { status: 401, headers: { 'Content-Type': 'application/json' } }
  )) as typeof fetch;
  try {
    const sessions = new SessionService();
    sessions.setDefaultConfig({ url: 'http://df/api/v2', apiKey: 'a'.repeat(64), apiConfigs: [db('sales')] });
    const client = await connect([db('sales')], { sessions });
    const r = await client.callTool({ name: 'sales_delete_records', arguments: { tableName: 'orders', ids: ['1'] } });
    assert.equal(r.isError, true);
    assert.equal(text(r), 'Not allowed. Do not retry. To ask an administrator, call request_access.');
    assert.doesNotMatch(text(r), /Authentication Error/);
    // Only agents have request_access: other keys are told whom to ask.
    for (const lazy of ['off', 'on'] as LazyMode[]) {
      for (const agent of [true, false]) {
        const c = await connect([db('sales')], { sessions, lazy, agent });
        const args = { tableName: 'orders', ids: ['1'] };
        const answer = await c.callTool(lazy === 'on'
          ? { name: 'call_tool', arguments: { name: 'sales_delete_records', arguments: args } }
          : { name: 'sales_delete_records', arguments: args });
        assert.equal(text(answer), `Not allowed. Do not retry.${agent ? ' To ask an administrator, call request_access.' : ' To get access, tell the person you work for: an administrator can allow it.'}`, `${lazy} ${agent}`);
      }
    }
  } finally {
    globalThis.fetch = original;
  }
});
