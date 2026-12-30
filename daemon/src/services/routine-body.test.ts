import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createServer as createHttp } from 'node:http';
import type { AddressInfo } from 'node:net';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { createServer } from '../utils/utils.js';
import { routineBody } from './routine-body.js';
import { SessionService } from './session.service.js';

// Run: npm test (node --import tsx --test)

test('parameters go into params, each with its name and value', () => {
  assert.deepEqual(routineBody({ customer: 7, since: '2030-01-01', note: null, open: false }), {
    params: [{ name: 'customer', value: 7 }, { name: 'since', value: '2030-01-01' }, { name: 'note', value: null }, { name: 'open', value: false }],
  });
});

test('a list or an object as a value goes as JSON text', () => {
  assert.deepEqual(routineBody({ ids: [1, 2], filter: { a: 1 } }), { params: [{ name: 'ids', value: '[1,2]' }, { name: 'filter', value: '{"a":1}' }] });
});

test('no parameters: an empty body', () => {
  assert.deepEqual(routineBody(), {});
  assert.deepEqual(routineBody({}), {});
});

test('a body with params is sent as it is', () => {
  for (const body of [{ params: { a: 1 } }, { params: [{ name: 'a', value: 1 }], schema: { total: 'integer' } }, { params: '1,2', returns: 'integer', wrapper: 'rows' }]) {
    assert.equal(routineBody(body), body);
  }
});

test('params beside other parameters is one of them', () => {
  assert.deepEqual(routineBody({ params: 'x', id: 1 }), { params: [{ name: 'params', value: 'x' }, { name: 'id', value: 1 }] });
});

test('a parameter called wrapper or returns is a parameter', () => {
  assert.deepEqual(routineBody({ returns: 1 }), { params: [{ name: 'returns', value: 1 }] });
});

test('call_stored_procedure and call_stored_function send that body to DreamFactory', async t => {
  const seen: { url: string; body: unknown }[] = [];
  const http = createHttp((req, res) => {
    let raw = '';
    req.on('data', chunk => (raw += chunk));
    req.on('end', () => {
      seen.push({ url: `${req.method} ${req.url}`, body: JSON.parse(raw) });
      res.setHeader('Content-Type', 'application/json');
      res.end(req.url!.endsWith('/latest_of') ? '' : '[]');
    });
  });
  await new Promise<void>(done => http.listen(0, '127.0.0.1', done));
  t.after(() => http.close());
  const baseUrl = `http://127.0.0.1:${(http.address() as AddressInfo).port}/api/v2/shop`;
  const sessions = new SessionService();
  sessions.setDefaultConfig({ serviceName: 'svc', apiKey: 'k' } as never);
  const server = createServer('svc', [{ name: 'shop', baseUrl, category: 'database', type: 'pgsql' }], sessions, undefined, undefined, 'off', 'prefixed', true);
  const client = new Client({ name: 'test', version: '1' });
  const [a, b] = InMemoryTransport.createLinkedPair();
  await server.connect(a);
  await client.connect(b);
  await client.callTool({ name: 'shop_call_stored_procedure', arguments: { procedure_name: 'close_order', parameters: { id: 3 }, wrapper: 'rows' } });
  await client.callTool({ name: 'shop_call_stored_function', arguments: { function_name: 'total_of', parameters: { id: 3 }, returns: 'integer' } });
  await client.callTool({ name: 'shop_call_stored_procedure', arguments: { procedure_name: 'nightly' } });
  await client.callTool({ name: 'shop_call_stored_function', arguments: { function_name: 'total_of', parameters: { params: { id: 3 } } } });
  assert.deepEqual(seen.splice(0), [
    { url: 'POST /api/v2/shop/_proc/close_order?wrapper=rows', body: { params: [{ name: 'id', value: 3 }] } },
    { url: 'POST /api/v2/shop/_func/total_of?returns=integer', body: { params: [{ name: 'id', value: 3 }] } },
    { url: 'POST /api/v2/shop/_proc/nightly', body: {} },
    { url: 'POST /api/v2/shop/_func/total_of', body: { params: { id: 3 } } },
  ]);
  // The answer has no body when the function gives null.
  const none = await client.callTool({ name: 'shop_call_stored_function', arguments: { function_name: 'latest_of', parameters: { id: 3 } } });
  assert.ok(!none.isError);
  assert.match(JSON.stringify(none.content), /null/);
});
