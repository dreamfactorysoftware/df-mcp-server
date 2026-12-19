import { test } from 'node:test';
import assert from 'node:assert/strict';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { dfHeaders, HOP_HEADER, TRACE_HEADER } from './df-headers.js';
import { currentTraceContext, runWithContext } from './trace.service.js';
import { DreamFactoryService } from './dreamfactory.service.js';
import { SessionService } from './session.service.js';
import { registerGlobalTools } from './global-tools.service.js';
import { executeCustomToolRequest } from './custom-tools.service.js';
import { countOutgoingErrors, ledgerBump, noteOutgoingMessage, runWithResponse } from './ledger.js';

// Run: npm test (node --import tsx --test)
//
// Request statistics: PHP sends X-DreamFactory-Trace-Id, X-DreamFactory-Hop and
// X-Mcp-Base-Url with every proxied MCP request. The daemon forwards the trace
// id on every DreamFactory call and the hop only to the base URL's origin.
// Ledger counters rpc_errors / tool_errors carry the MCP outcome back to PHP.

const TRACE = 'trace-0123456789';
const HOP = 'v1.1767225600.mcp.7.AAAAAAAAAAAAAAAAAAAAAA';
const CTX = { traceId: TRACE, hop: HOP, baseUrl: 'http://127.0.0.1/api/v2' };

type Call = { url: string; method: string; headers: Record<string, string> };

function stubFetch(calls: Call[]) {
  const original = globalThis.fetch;
  globalThis.fetch = (async (input: any, init?: any) => {
    calls.push({ url: String(input), method: init?.method, headers: init?.headers ?? {} });
    return new Response(JSON.stringify({ resource: [] }), {
      status: 200,
      headers: { 'Content-Type': 'application/json' },
    });
  }) as typeof fetch;
  return () => { globalThis.fetch = original; };
}

test('dfHeaders sends the hop to the base URL origin and the trace id everywhere', () => {
  const same = dfHeaders({ sessionToken: 'jwt', apiKey: 'key' }, 'http://127.0.0.1/api/v2/db/_schema', CTX);
  assert.equal(same[TRACE_HEADER], TRACE);
  assert.equal(same[HOP_HEADER], HOP);
  assert.equal(same['X-DreamFactory-Session-Token'], 'jwt');
  assert.equal(same['X-DreamFactory-API-Key'], 'key');

  for (const other of [
    'http://example.com/api/v2/db/_schema',
    'http://127.0.0.1:8080/api/v2/db/_schema',
    'https://127.0.0.1/api/v2/db/_schema',
    'not a url',
  ]) {
    const h = dfHeaders({}, other, CTX);
    assert.equal(h[TRACE_HEADER], TRACE, other);
    assert.equal(h[HOP_HEADER], undefined, other);
  }
});

test('dfHeaders sends no hop without a base URL or a trace id', () => {
  assert.equal(dfHeaders({}, 'http://127.0.0.1/api/v2/db', { traceId: TRACE, hop: HOP })[HOP_HEADER], undefined);
  const none = dfHeaders({}, 'http://127.0.0.1/api/v2/db', { hop: HOP, baseUrl: CTX.baseUrl });
  assert.equal(none[HOP_HEADER], undefined);
  assert.equal(none[TRACE_HEADER], undefined);
});

test('runWithContext drops a hop with invalid characters and keeps nothing without a valid trace id', () => {
  runWithContext({ ...CTX, hop: 'v1.x\r\nX-Other: 1' }, () => {
    assert.deepEqual(currentTraceContext(), { traceId: TRACE, hop: undefined, baseUrl: CTX.baseUrl });
  });
  runWithContext({ ...CTX, traceId: 'bad id' }, () => {
    assert.deepEqual(currentTraceContext(), {});
  });
});

test('DreamFactoryService calls carry trace and hop to the base URL origin', async () => {
  const calls: Call[] = [];
  const restore = stubFetch(calls);
  try {
    await runWithContext(CTX, () => DreamFactoryService.getTables('http://127.0.0.1/api/v2/db', { apiKey: 'key' }));
    await runWithContext(CTX, () => DreamFactoryService.getTables('http://elsewhere.test/api/v2/db', { apiKey: 'key' }));
  } finally {
    restore();
  }
  assert.equal(calls.length, 2);
  assert.equal(calls[0].headers[TRACE_HEADER], TRACE);
  assert.equal(calls[0].headers[HOP_HEADER], HOP);
  assert.equal(calls[1].headers[TRACE_HEADER], TRACE);
  assert.equal(calls[1].headers[HOP_HEADER], undefined);
});

test('global tools forward the trace id and the hop', async () => {
  const sessions = new SessionService();
  sessions.setDefaultConfig({ url: 'http://127.0.0.1/api/v2', apiKey: 'key', sessionToken: 'jwt' });
  const server = new McpServer({ name: 'svc', version: '1' });
  registerGlobalTools(server, sessions);
  const client = new Client({ name: 'test', version: '1' });
  const [a, b] = InMemoryTransport.createLinkedPair();
  await server.connect(a);
  await client.connect(b);

  const calls: Call[] = [];
  const restore = stubFetch(calls);
  try {
    // The in-memory transport keeps the async context of the call, as the
    // daemon's request middleware does for a proxied request.
    const result: any = await runWithContext(CTX, () => client.callTool({ name: 'discover_services', arguments: {} }));
    assert.ok(!result.isError);
  } finally {
    restore();
  }
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'http://127.0.0.1/api/v2/agent/catalog');
  assert.equal(calls[0].headers[TRACE_HEADER], TRACE);
  assert.equal(calls[0].headers[HOP_HEADER], HOP);
});

test('custom api tools never receive the hop, even on the base URL origin', async () => {
  const calls: Call[] = [];
  const restore = stubFetch(calls);
  try {
    await runWithContext(CTX, () => executeCustomToolRequest(
      { name: 'own', description: 'd', tool_type: 'api', http_method: 'GET', url: 'http://127.0.0.1/api/v2/db/_table/t', parameters: [] } as any,
      {},
      { apiKey: 'key' }
    ));
  } finally {
    restore();
  }
  assert.equal(calls.length, 1);
  assert.equal(calls[0].headers[HOP_HEADER], undefined);
});

function fakeResponse() {
  const headers: Record<string, string> = {};
  return {
    headers,
    res: { headersSent: false, setHeader: (k: string, v: string) => { headers[k] = v; } } as any,
  };
}

test('ledger counts JSON-RPC errors and tool results with isError', () => {
  const r = fakeResponse();
  runWithResponse(r.res, () => {
    noteOutgoingMessage({ jsonrpc: '2.0', id: 1, result: { content: [] } });
    noteOutgoingMessage({ jsonrpc: '2.0', id: 2, result: { content: [], isError: true } });
    noteOutgoingMessage({ jsonrpc: '2.0', id: 3, error: { code: -32602, message: 'bad' } });
    noteOutgoingMessage({ jsonrpc: '2.0', id: 4, result: { content: [], isError: true } });
    noteOutgoingMessage({ jsonrpc: '2.0', method: 'notifications/message', params: {} });
    ledgerBump({ arg_errors: 1 });
  });
  assert.deepEqual(JSON.parse(r.headers['X-Mcp-Ledger']), { tool_errors: 2, rpc_errors: 1, arg_errors: 1 });
});

test('countOutgoingErrors counts before the message is sent', async () => {
  const r = fakeResponse();
  const sent: unknown[] = [];
  const transport = countOutgoingErrors({
    send: async (m: unknown) => {
      sent.push({ m, ledger: r.headers['X-Mcp-Ledger'] });
    },
  });
  await runWithResponse(r.res, () => transport.send({ jsonrpc: '2.0', id: 9, error: { code: -32601, message: 'x' } }));
  assert.equal(sent.length, 1);
  assert.deepEqual(JSON.parse((sent[0] as any).ledger), { rpc_errors: 1 });
});
