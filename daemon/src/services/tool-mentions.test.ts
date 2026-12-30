import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { createServer } from '../utils/utils.js';
import { SessionService } from './session.service.js';
import { withoutTools } from './tool-mentions.js';
import { baseTools, realExampleDates, adaptQueryTemplates } from './tools.service.js';
import { FILE_TOOL_NAMES } from './file-api.tools.js';
import type { ApiConfig, CustomToolDefinition, ToolStyle } from '../types.js';

// Run: npm test (node --import tsx --test)
//
// What a client reads about a tool names only tools it has: with some switched
// off (disabled_tools), descriptions, arguments and instructions leave them out.

const db = (name: string): ApiConfig => ({ name, baseUrl: `http://df/api/v2/${name}`, category: 'database', type: 'mysql' });
const file = (name: string): ApiConfig => ({ name, baseUrl: `http://df/api/v2/${name}`, category: 'file', type: 'local_file' });

async function read(apis: ApiConfig[], disabled: string[], style: ToolStyle = 'prefixed', custom?: CustomToolDefinition[], semanticCatalog = true) {
  const server = createServer('svc', apis, new SessionService(), new Set(disabled), custom, 'off', style, true, { semanticCatalog, compactResults: true });
  const client = new Client({ name: 'claude-code', version: '1' });
  const [a, b] = InMemoryTransport.createLinkedPair();
  await server.connect(a);
  await client.connect(b);
  const tools = (await client.listTools()).tools;
  const instructions = client.getInstructions() ?? '';
  await client.close();
  return { tools, instructions };
}

type Tool = Awaited<ReturnType<typeof read>>['tools'][number];
const args = (tool: Tool) => Object.values((tool.inputSchema as any).properties ?? {}).map((p: any) => p.description as string);
const texts = (tool: Tool) => [tool.description ?? '', ...args(tool)];
const find = (tools: Tool[], name: string) => tools.find(t => t.name === name)!;
const names = (text: string, verb: string) => new RegExp(`(?<![a-z])${verb}(?![a-z_])`, 'i').test(text);

test('arguments name the tools that are on', async () => {
  const { tools } = await read([db('lending')], ['lending_get_tables', 'lending_get_table_schema']);
  const props = (find(tools, 'lending_get_table_data').inputSchema as any).properties;
  assert.equal(props.table_name.description, 'Exact table name from get_data_model.');
  assert.equal(props.include_schema.description, 'Append the table schema to the response (adds size).');
  assert.deepEqual((find(tools, 'lending_get_table_data').inputSchema as any).required, ['table_name']);
});

test('without both sources of a table name none is named', async () => {
  const { tools } = await read([db('lending')], ['lending_get_tables', 'lending_get_data_model']);
  assert.equal((find(tools, 'lending_get_table_data').inputSchema as any).properties.table_name.description, 'Exact table name.');
});

test('every single tool switched off: named nowhere, and every text is still there', async () => {
  const verbs = [...baseTools({ semanticCatalog: true, compactResults: true }).map(t => t.name)];
  for (const [verb, prefix] of [...verbs.map(v => [v, 'lending']), ...FILE_TOOL_NAMES.map(v => [v, 'docs']), ['list_apis', ''], ['discover_services', ''], ['all_get_tables', '']]) {
    for (const style of ['prefixed', 'merged'] as const) {
      const { tools, instructions } = await read([db('lending'), file('docs')], [prefix ? `${prefix}_${verb}` : verb], style);
      for (const tool of tools) {
        for (const text of texts(tool)) {
          assert.ok(!names(text ?? '', verb), `${style}: ${tool.name} names ${verb}: ${text}`);
          assert.ok((text ?? '').replace(/^\[\w+\]/, '').trim().length > 5, `${tool.name} without ${verb}: "${text}"`);
        }
      }
      for (const line of instructions.split('\n')) {
        assert.ok(!names(line.replace(/_get_table_data\)\.$/, ''), verb) || !line.includes('`'), `${style} instructions name ${verb}: ${line}`);
      }
    }
  }
});

test('the steps of the instructions count on without a gap', async () => {
  const { instructions } = await read([db('lending')], ['lending_get_api_spec', 'lending_get_table_schema', 'lending_get_stored_procedures', 'lending_call_stored_procedure'], 'prefixed', undefined, false);
  const steps = instructions.split('\n').filter(l => /^\d+\. `/.test(l));
  assert.deepEqual(steps.map(l => l.split('.')[0]), steps.map((_, i) => String(i + 1)));
  assert.ok(!instructions.includes('get_api_spec'));
  assert.ok(steps.length >= 4);
});

test('off for one database only: named for the other, and by a merged tool', async () => {
  const apis = [db('hr'), db('crm')];
  const prefixed = (await read(apis, ['hr_get_tables'])).tools;
  assert.match(args(find(prefixed, 'crm_get_table_data'))[0], /get_tables or get_data_model/);
  assert.doesNotMatch(args(find(prefixed, 'hr_get_table_data'))[0], /get_tables/);
  const merged = (await read(apis, ['hr_get_tables'], 'merged')).tools;
  assert.match(args(find(merged, 'get_table_data'))[0], /get_tables or get_data_model/);
});

test('what an administrator wrote about a custom tool stays', async () => {
  const custom = [{ name: 'open_cases', description: 'Open cases; get_tables lists more.', tool_type: 'api', http_method: 'GET', url: 'http://x/', parameters: [] }] as unknown as CustomToolDefinition[];
  const { tools } = await read([db('hr')], ['hr_get_tables'], 'prefixed', custom);
  assert.equal(find(tools, 'open_cases').description, 'Open cases; get_tables lists more.');
});

test('the first part of a sentence takes the rest along, a later part goes alone', () => {
  const off = (w: string) => w === 'get_x';
  assert.equal(withoutTools('Good. Do not use get_x for this; use it for rows instead. End.', off), 'Good. End.');
  assert.equal(withoutTools('Names only; get_x returns more.', off), 'Names only.');
  assert.equal(withoutTools('Nothing to see.', off), 'Nothing to see.');
});

const model = (rows: unknown[] | undefined, column = 'opened_on') => ({
  tables: { loan: { columns: [], ...(rows ? { sample_data: rows } : {}) } },
  query_templates: {
    filter_loan_by_date: { tool: 'get_table_data', params: { table_name: 'loan', filter: `${column} BETWEEN 2004-01-01 AND 2004-12-31` }, note: 'Adjust date range as needed.' },
    top_loan_by_amount: { tool: 'get_table_data', params: { table_name: 'loan', order: 'amount DESC' } },
  },
});

test('example dates are years the column has', () => {
  const t = realExampleDates(model([{ opened_on: '2025-03-01' }, { opened_on: '2024-07-09 10:00:00' }, { opened_on: null }])).query_templates;
  assert.equal(t.filter_loan_by_date.params.filter, 'opened_on BETWEEN 2024-01-01 AND 2025-12-31');
  assert.equal(t.filter_loan_by_date.note, 'Adjust date range as needed.');
  assert.equal(t.top_loan_by_amount.params.order, 'amount DESC');
});

test('no readable date in the samples: no example; no samples: the example says so', () => {
  assert.deepEqual(Object.keys(realExampleDates(model([{ opened_on: '2024' }])).query_templates), ['top_loan_by_amount']);
  assert.match(realExampleDates(model(undefined)).query_templates.filter_loan_by_date.note, /only an example/);
  assert.equal(realExampleDates('raw'), 'raw');
});

test('query templates call only tools that are on', () => {
  const t = adaptQueryTemplates({ query_templates: { a: { tool: 'aggregate_data', params: {} }, b: { tool: 'get_table_data', params: {} }, c: { steps: [] } } }, { prefix: 'hr', isOn: v => v !== 'aggregate_data' }).query_templates;
  assert.deepEqual(Object.keys(t), ['b', 'c']);
  assert.equal(t.b.tool, 'hr_get_table_data');
});
