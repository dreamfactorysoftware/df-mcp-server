import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { createServer, parseAvailableServicesList, type ServerOptions } from '../utils/utils.js';
import { SessionService } from './session.service.js';
import { DreamFactoryService } from './dreamfactory.service.js';
import { handleError } from './tool-utils.js';
import { clearGlossaryCache } from './table-meanings.js';
import { mayGet, scopeDataModel, scopesFrom, type AccessRule } from './table-scope.js';

// Run: npm test (node --import tsx --test)
//
// Schema answers name the tables the caller's role reads, and with
// semantic_catalog carry the approved business terms of the table.

const get = (component: string, on = true): AccessRule => ({ component, get: on });
const LOAN_ONLY = [get('_table/loan/*'), get('_schema/loan/*'), get('_table/payment/*'), get('_schema/payment/*'), get('_spec')];

const relation = (name: string, ref_table: string, extra = {}) => ({
  name, type: 'belongs_to', field: `${ref_table}_id`, ref_service_id: 7, ref_table, ref_field: 'id', junction_service_id: null, junction_table: null, ...extra
});
const SCHEMA = {
  name: 'loan', alias: null, description: null, access: 1,
  field: [
    { name: 'id', type: 'id', ref_table: null, ref_field: null, description: null },
    { name: 'borrower_id', type: 'reference', is_foreign_key: true, ref_table: 'borrower', ref_field: 'id', description: null },
    { name: 'kind', type: 'string', ref_table: null, ref_field: null, description: null }
  ],
  related: [relation('borrower_by_borrower_id', 'borrower'), relation('payment_by_loan_id', 'payment'), relation('tag_by_loan_tag', 'payment', { junction_table: 'loan_tag' })],
  constraints: {
    fk_1: { constraint_type: 'f', referenced_table_schema: '', referenced_table_name: 'borrower' },
    fk_2: { constraint_type: 'f', referenced_table_schema: '', referenced_table_name: 'payment' }
  }
};
const MODEL = () => ({
  service: 'lending',
  tables: {
    loan: { columns: [{ name: 'id', type: 'id', pk: true }, { name: 'borrower_id', type: 'reference', fk: 'borrower.id' }, { name: 'payment_id', type: 'reference', fk: 'payment.id' }], row_count: 3 },
    payment: { columns: [{ name: 'id', type: 'id', pk: true }] }
  },
  relationships: { loan: [relation('borrower_by_borrower_id', 'borrower'), relation('payment_by_payment_id', 'payment')], payment: [relation('borrower_by_payer', 'borrower')] },
  patterns: { junction_tables: [{ table: 'loan', related_table: 'borrower', junction: 'co_signer', hint: 'join loan to borrower via co_signer' }], hierarchies: [{ table: 'loan' }] },
  query_templates: {
    join_loan: { tool: 'get_table_data', params: { table_name: 'loan', related: 'borrower_by_borrower_id,payment_by_payment_id', limit: 10 } },
    join_payment: { tool: 'get_table_data', params: { table_name: 'payment', related: 'borrower_by_payer', limit: 10 } },
    count_loan: { tool: 'get_table_data', params: { table_name: 'loan', count_only: true } }
  }
});
const SPEC = {
  openapi: '3.0.0',
  'x-dreamfactory-resources': { tables: ['borrower', 'loan'], count: 2 },
  'x-dreamfactory-relationships': { description: 'd', tables: { borrower: [relation('loan_by_borrower_id', 'loan')], loan: [relation('borrower_by_borrower_id', 'borrower'), relation('payment_by_loan_id', 'payment')] } }
};
const SEMANTICS = {
  glossary: [
    { term: 'SBA', meaning: 'Backed by the SBA', table: 'loan', field: 'kind', value: 'SBA' },
    { term: 'Loan kind', meaning: 'The lending program', table: 'loan', field: 'kind' },
    { term: 'Large loan', meaning: 'A million or more', table: 'loan', field: 'amount', filter: 'amount >= 1000000' },
    { term: 'Settled', table: 'payment', field: 'state', value: 1 }
  ]
};

let asked: string[] = [];
let semanticsFail = false;
beforeEach(() => {
  asked = [];
  semanticsFail = false;
  clearGlossaryCache();
  const df = DreamFactoryService as any;
  df.getTableSchema = async () => structuredClone(SCHEMA);
  df.getTableFields = async () => ({ resource: structuredClone(SCHEMA.field) });
  df.getTableRelationships = async () => ({ resource: structuredClone(SCHEMA.related) });
  df.getTableData = async () => ({ resource: [{ id: 1 }], meta: { schema: structuredClone(SCHEMA) } });
  df.getApiSpec = async (_url: string, _auth: unknown, options: any) => {
    asked.push(String(options.model ?? 'spec'));
    if (options.model === 'semantics') {
      if (semanticsFail) throw new Error('unavailable');
      return { service: 'lending', semantics: SEMANTICS };
    }
    return options.model ? MODEL() : structuredClone(SPEC);
  };
});

async function call(name: string, args: Record<string, unknown>, access: AccessRule[] | undefined, options: ServerOptions = {}): Promise<any> {
  const apis = parseAvailableServicesList([{ id: 7, name: 'lending', type: 'mysql', category: 'database', ...(access ? { access } : {}) }], 'http://df/api/v2')!;
  const sessions = new SessionService();
  sessions.setDefaultConfig({ url: 'http://df', apiKey: 'k', apiConfigs: apis });
  const server = createServer('agent', apis, sessions, undefined, undefined, 'off', 'merged', true, options);
  const client = new Client({ name: 't', version: '0' });
  const [a, b] = InMemoryTransport.createLinkedPair();
  await server.connect(a);
  await client.connect(b);
  const result = await client.callTool({ name, arguments: args }) as any;
  await client.close();
  return JSON.parse(result.content[0].text);
}

test('rules decide as DreamFactory does: the most specific kind of rule, rules of one kind added up', () => {
  const cases: Array<[AccessRule[], string, boolean]> = [
    [[get('_table/loan/*')], '_table/loan', true],
    [[get('_table/loan/*')], '_table/loan_tag', false],
    [[get('_table/LOAN/*')], '_table/loan', true],
    [[get('_table/loan')], '_table/loan', true],
    [[get('_table/*')], '_table/loan', true],
    [[get('*'), get('_table/loan/*', false)], '_table/loan', false],
    [[get('*'), get('_table/loan/*', false)], '_table/payment', true],
    [[get('_table/*', false), get('_table/loan/*')], '_table/loan', true],
    [[get('_table/loan', false), get('_table/loan/*')], '_table/loan', false],
    [[get('')], '_table/loan', false],
    [[{ component: '*', get: true, all: true }], '_table/loan', true],
    [[{ component: '*', get: true, all: true }, get('*', false)], '_table/loan', false],
    [[{ component: '_table/loan', get: true, all: true }], '_table/loan', false],
    [[], '_table/loan', false]
  ];
  for (const [rules, component, expected] of cases) assert.equal(mayGet(rules, component), expected, JSON.stringify([rules, component]));
});

test('a table of another service is judged by the rules of that service', () => {
  const [scope] = scopesFrom([{ id: 7, access: [get('*')] }, { id: 8, access: [get('_table/member/*')] }]);
  assert.equal(scope!.readsTable('member', 8), true);
  assert.equal(scope!.readsTable('claim', 8), false);
  assert.equal(scope!.readsTable('claim', 9), false, 'a service outside this connection');
  assert.equal(scope!.readsTable('claim', 7), true);
  assert.deepEqual(scopesFrom([{ id: 7 }]), [undefined]);
});

test('get_data_model names only the tables it lists', async () => {
  const model = await call('get_data_model', {}, LOAN_ONLY);
  assert.doesNotMatch(JSON.stringify(model).replaceAll('"borrower_id"', ''), /borrower|co_signer/);
  assert.deepEqual(model.relationships.loan.map((r: any) => r.name), ['payment_by_payment_id']);
  assert.equal(model.relationships.payment, undefined);
  assert.equal(model.tables.loan.columns[2].fk, 'payment.id');
  assert.deepEqual(model.patterns, { hierarchies: [{ table: 'loan' }] });
  assert.equal(model.query_templates.join_loan.params.related, 'payment_by_payment_id');
  assert.equal(model.query_templates.join_payment, undefined);
  assert.ok(model.query_templates.count_loan);
});

test('a renamed table is known by both names', () => {
  const scope = scopesFrom([{ id: 7, access: [get('_table/*')] }])[0];
  const model = { tables: { customers: { table: 'borrower', columns: [] }, loan: { columns: [{ name: 'b', fk: 'borrower.id' }] } }, relationships: [] };
  assert.deepEqual(scopeDataModel(model, scope), model);
});

test('an administrator gets every answer as DreamFactory gave it', async () => {
  assert.deepEqual(await call('get_data_model', {}, undefined), MODEL());
  assert.deepEqual(await call('get_table_schema', { table_name: 'loan' }, undefined), SCHEMA);
  assert.deepEqual(await call('get_api_spec', {}, undefined), SPEC);
});

test('the definition of a table keeps its columns and fields, without references to tables outside the role', async () => {
  const schema = await call('get_table_schema', { table_name: 'loan' }, LOAN_ONLY);
  assert.deepEqual(Object.keys(schema), Object.keys(SCHEMA));
  assert.deepEqual(schema.field.map((f: any) => f.name), ['id', 'borrower_id', 'kind']);
  assert.equal(schema.field[1].ref_table, null);
  assert.equal(schema.field[1].is_foreign_key, true);
  assert.deepEqual(schema.related.map((r: any) => r.name), ['payment_by_loan_id']);
  assert.deepEqual(Object.keys(schema.constraints), ['fk_2']);

  const fields = await call('get_table_fields', { table_name: 'loan' }, LOAN_ONLY);
  assert.deepEqual(fields.resource, schema.field);
  const relations = await call('get_table_relationships', { table_name: 'loan' }, LOAN_ONLY);
  assert.deepEqual(relations.resource, schema.related);
  const rows = await call('get_table_data', { table_name: 'loan', include_schema: true }, LOAN_ONLY);
  assert.deepEqual(rows.meta.schema, schema);
  assert.deepEqual(rows.resource, [{ id: 1 }]);
});

test('get_api_spec lists the readable tables and their relationships', async () => {
  const spec = await call('get_api_spec', { tables: true }, LOAN_ONLY);
  assert.deepEqual(spec['x-dreamfactory-resources'], { tables: ['loan'], count: 1 });
  assert.deepEqual(Object.keys(spec['x-dreamfactory-relationships'].tables), ['loan']);
  assert.deepEqual(spec['x-dreamfactory-relationships'].tables.loan.map((r: any) => r.name), ['payment_by_loan_id']);
});

test('a table asked for by name that is not in the model is answered with a note', async () => {
  const model = await call('get_data_model', { tables: ['loan', 'borrower'] }, LOAN_ONLY, { compactResults: true });
  assert.deepEqual(model.tables_not_found, ['borrower']);
  assert.match(model.note, /borrower.*no such table, or your role may not read it/);
});

test('get_table_schema carries the approved meanings of the table and leaves out empty keys', async () => {
  const schema = await call('get_table_schema', { table_name: 'loan' }, LOAN_ONLY, { semanticCatalog: true });
  assert.doesNotMatch(JSON.stringify(schema), /null/);
  assert.deepEqual(schema.field[2], {
    name: 'kind', type: 'string', meaning: 'Loan kind: The lending program', value_meanings: { SBA: 'SBA: Backed by the SBA' }
  });
  assert.deepEqual(schema.business_terms, [{ term: 'Large loan', meaning: 'A million or more', field: 'amount', filter: 'amount >= 1000000' }]);
  assert.doesNotMatch(JSON.stringify(schema), /Settled/);
  await call('get_table_schema', { table_name: 'loan' }, LOAN_ONLY, { semanticCatalog: true });
  assert.deepEqual(asked, ['semantics'], 'read once in 30 s');
});

test('get_table_fields carries the same meanings and keeps every key', async () => {
  const fields = await call('get_table_fields', { table_name: 'loan' }, LOAN_ONLY, { semanticCatalog: true });
  assert.deepEqual(fields.resource[2], {
    ...SCHEMA.field[2], meaning: 'Loan kind: The lending program', value_meanings: { SBA: 'SBA: Backed by the SBA' }
  });
  assert.deepEqual(fields.resource[0], SCHEMA.field[0]);
  assert.equal(fields.resource[1].ref_table, null, 'and names only tables the role reads');
  assert.deepEqual(fields.business_terms, [{ term: 'Large loan', meaning: 'A million or more', field: 'amount', filter: 'amount >= 1000000' }]);
  await call('get_table_schema', { table_name: 'loan' }, LOAN_ONLY, { semanticCatalog: true });
  assert.deepEqual(asked, ['semantics'], 'both read the catalog once in 30 s');
});

test('get_table_fields without the catalog, or when it cannot be read, is as before', async () => {
  assert.deepEqual(await call('get_table_fields', { table_name: 'loan' }, undefined), { resource: SCHEMA.field });
  assert.deepEqual(asked, []);
  semanticsFail = true;
  assert.deepEqual(await call('get_table_fields', { table_name: 'loan' }, undefined, { semanticCatalog: true }), { resource: SCHEMA.field });
});

test('without the catalog, or when it cannot be read, the definition is answered all the same', async () => {
  assert.equal((await call('get_table_schema', { table_name: 'loan' }, LOAN_ONLY)).field[2].description, null);
  assert.deepEqual(asked, []);
  semanticsFail = true;
  assert.equal((await call('get_table_schema', { table_name: 'loan' }, LOAN_ONLY, { semanticCatalog: true })).field[2].meaning, undefined);
  clearGlossaryCache();
  asked = [];
  await call('get_table_schema', { table_name: 'loan' }, LOAN_ONLY.filter(r => r.component !== '_spec'), { semanticCatalog: true });
  assert.deepEqual(asked, [], 'a role without the API description has no catalog to ask for');
});

test('a refusal names the table that was refused', () => {
  const said = (path: string) => handleError(new Error(`{"error":{"message":"This API key's role does not allow GET on lending/${path}."}}`), 'get_table_data');
  assert.equal(said('_table/borrower'), 'Not allowed: borrower. Do not retry.');
  assert.equal(said('_table/dbo.borrower/5'), 'Not allowed: dbo.borrower. Do not retry.');
  assert.equal(handleError(new Error('403 Access forbidden'), 'get_table_data').startsWith('Not allowed. Do not retry.'), true);
});
