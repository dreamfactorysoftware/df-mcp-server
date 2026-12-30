import test from 'node:test';
import assert from 'node:assert/strict';
import { DreamFactoryService } from './dreamfactory.service.js';
import { BY_TOOL_HEADER, forAgents, isFinal, RequestFailed } from './refusal.js';
import { handleError } from './tool-utils.js';

const json = (message: string, code: number) => JSON.stringify({ error: { code, message, status_code: code } });
const KEY = (path: string, verb = 'GET') => `Access forbidden. This API key's role does not allow ${verb} on ${path}. An administrator can change the role, or the call can add the session token of a user who has access (X-DreamFactory-Session-Token request header).`;
const said = (message: string, code = 401, canAsk: boolean | 'person' = true) => handleError(new RequestFailed(json(message, code), code), 'lending_get_table_data', canAsk);
const ASK = ' To ask an administrator, call request_access.';

test('a refusal names what is not allowed and what to do', () => {
  assert.equal(said(KEY('lending/_table/borrower')), `Not allowed: borrower. Do not retry.${ASK}`);
  assert.equal(said(KEY('lending/_table/borrower').replace("'", '&#039;')), `Not allowed: borrower. Do not retry.${ASK}`);
  assert.equal(said(KEY('lending/_table/dbo.borrower/5')), `Not allowed: dbo.borrower. Do not retry.${ASK}`);
  assert.equal(said(KEY('lending/_table/borrower', 'DELETE'), 403), `Not allowed: DELETE on borrower. Do not retry.${ASK}`);
  assert.equal(said(KEY('lending')), `Not allowed: lending. Do not retry.${ASK}`);
  assert.equal(said("Access Forbidden. GET access to component '_schema/borrower' of service 'lending' is not allowed by this user's role.", 403), `Not allowed: borrower. Do not retry.${ASK}`);
  assert.equal(said("Access Forbidden. Post access to service 'lending' is not allowed by this user's role.", 403), `Not allowed: POST on lending. Do not retry.${ASK}`);
  assert.equal(said('User is not authenticated.'), `Not allowed. Do not retry.${ASK}`);
});

test('request_access is named only where it is on', () => {
  assert.equal(said(KEY('lending/_table/borrower'), 401, false), 'Not allowed: borrower. Do not retry.');
});

test('a caller that the tool does not answer is told whom to ask', () => {
  const words = said(KEY('lending/_table/borrower'), 401, 'person');
  assert.equal(words, 'Not allowed: borrower. Do not retry. To get access, tell the person you work for: an administrator can allow it.');
  assert.doesNotMatch(words, /request_access/);
});

test('a refusal for another reason keeps the reason', () => {
  assert.equal(said("Access Forbidden. This API key's role is switched off. An administrator can switch it on again.", 403),
    "Not allowed. Do not retry. DreamFactory said: This API key's role is switched off. An administrator can switch it on again.");
  assert.equal(said('AI sessions cannot change Data Masking settings.', 403), 'Not allowed. Do not retry. DreamFactory said: AI sessions cannot change Data Masking settings.');
});

test('errors do not ask an agent for a session token', () => {
  const none = "No session token (JWT) provided. Please provide a valid JWT using X-DreamFactory-Session-Token request header or 'session_token' url query parameter. Ask an administrator for a role.";
  assert.equal(forAgents(json(none, 400)), 'Ask an administrator for a role.');
  for (const message of [KEY('lending/_table/borrower'), KEY('lending'), none]) assert.doesNotMatch(said(message, 400), /session.token/i);
  const other = json('Field "x" not found.', 400);
  assert.equal(forAgents(other), other);
});

test('an error with 403 somewhere in its text is no refusal when its status says so', () => {
  assert.match(handleError(new RequestFailed(json("Record with identifier '403' not found.", 404), 404), 'get_table_data'), /^Resource Error/);
});

type Answer = { status?: number; body: unknown };
async function aggregate(answers: Answer[]): Promise<{ result?: any; error?: Error; sent: Headers[] }> {
  const original = globalThis.fetch;
  const sent: Headers[] = [];
  globalThis.fetch = (async (_url: unknown, init: RequestInit) => {
    const { status = 200, body } = answers[Math.min(sent.length, answers.length - 1)];
    sent.push(new Headers(init.headers));
    return new Response(JSON.stringify(body), { status });
  }) as typeof fetch;
  try {
    return { result: await DreamFactoryService.aggregateData('http://df/api/v2/lending', { apiKey: 'k' }, { table_name: 'borrower', aggregates: [{ function: 'COUNT', field: '*' }] }), sent };
  } catch (error) {
    return { error: error as Error, sent };
  } finally {
    globalThis.fetch = original;
  }
}

test('aggregate_data ends with a refusal and does not read the rows', async () => {
  for (const status of [401, 403, 429, 404]) {
    const { error, sent } = await aggregate([{ status, body: { error: { message: KEY('lending/_table/borrower') } } }]);
    assert.equal(sent.length, 1, `${status}: one request`);
    assert.ok(isFinal(error));
  }
  const gone = await aggregate([{ status: 500, body: { error: { message: "Table 'borrower' does not exist in the database." } } }]);
  assert.equal(gone.sent.length, 1);
  assert.match(gone.error!.message, /does not exist/);
});

test('aggregate_data reads the rows where the database does not calculate, and says that it does', async () => {
  const { result, sent } = await aggregate([{ status: 400, body: { error: { message: 'Aggregates are not supported.' } } }, { body: { resource: [{ id: 1 }, { id: 2 }] } }]);
  assert.equal(result.mode, 'client-side-fallback');
  assert.deepEqual(result.results, [{ 'COUNT_*': 2 }]);
  assert.deepEqual(sent.map(h => h.get(BY_TOOL_HEADER)), [null, '1']);
});
