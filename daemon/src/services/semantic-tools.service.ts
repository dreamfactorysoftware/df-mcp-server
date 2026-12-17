import * as z from 'zod/v4';
import { createHash } from 'node:crypto';
import type { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { DreamFactoryService, type DFAuthConfig } from './dreamfactory.service.js';
import { SessionService } from './session.service.js';
import { baseTools, DEFAULT_GROUP_LIMIT, MAX_GROUP_LIMIT } from './tools.service.js';
import { type CallStyle, createToolRegistrar, getAuth, respondError, sanitizeApiName } from './tool-utils.js';
import { lazyStateFor } from './lazy.service.js';
import type { ApiConfig, ToolStyle } from '../types.js';

/**
 * Named semantic tools (endpoint opt-in: mcp_server_config.semantic_tools,
 * with semantic_catalog on as well).
 *
 * Every approved metric and verified query in df-semantic's catalog becomes
 * its own tool (`metric_<name>`, `query_<name>`), with one typed argument per
 * declared parameter. Models call a named tool far more reliably than they
 * copy `run_with` arguments out of get_semantics. The tool runs the stored
 * definition through the normal aggregate_data / get_table_data handler, so
 * role scoping, record filters, logging and the aggregate alias handling are
 * exactly those of a hand-written call.
 *
 * The list is read per request with the caller's own credentials (the
 * semantics block is already scoped to what that role can see) and cached per
 * credential for 30 s, so tools/list shows an approval, edit or deletion up to
 * that much later. A call does not wait for it: the definition is checked
 * again first when the cached copy is more than 2 s old, and refused if it is
 * no longer approved or has changed.
 */

export type SemanticParam = { name: string; type?: string; required?: boolean; description?: string };

export type SemanticRunnable = {
  kind: 'metric' | 'query';
  service: string;
  name: string;
  description?: string;
  question?: string;
  unit?: string;
  examples?: string[];
  params?: SemanticParam[];
  tool: string;
  arguments: Record<string, unknown>;
};

const CACHE_TTL_MS = 30_000;
/** A failed or timed-out load is remembered this long, so a slow DreamFactory does not add the fetch timeout to every request. */
const NEGATIVE_TTL_MS = 10_000;
const FETCH_TIMEOUT_MS = 10_000;
/** A tool call trusts a cached definition this long, and waits this long for a fresh one. */
const RECHECK_AFTER_MS = 2_000;
const RECHECK_TIMEOUT_MS = 3_000;
/** One entry per credential and database; bounded so a stream of one-off keys cannot grow it without limit. */
const CACHE_MAX = 500;
const MAX_NAME = 64;
/** The only verbs a named tool may run: reads. A catalog entry naming anything else is ignored. */
export const SEMANTIC_BASE_TOOLS = new Set(['get_table_data', 'aggregate_data']);
const cache = new Map<string, { at: number; ttl: number; value: SemanticRunnable[] }>();

function cacheGet(key: string): SemanticRunnable[] | undefined {
  const hit = cache.get(key);
  return hit && Date.now() - hit.at < hit.ttl ? hit.value : undefined;
}

function cachePut(key: string, value: SemanticRunnable[], ttl: number): void {
  cache.delete(key);
  if (cache.size >= CACHE_MAX) {
    const now = Date.now();
    for (const [k, e] of cache) if (now - e.at >= e.ttl) cache.delete(k);
  }
  // Map iterates in insertion order: the first key is the oldest entry.
  while (cache.size >= CACHE_MAX) cache.delete(cache.keys().next().value as string);
  cache.set(key, { at: Date.now(), ttl, value });
}

/** Metrics and verified queries in one service's semantics block, as runnable specs. */
export function runnablesFrom(service: string, semantics: any): SemanticRunnable[] {
  if (!semantics || typeof semantics !== 'object') return [];
  const out: SemanticRunnable[] = [];
  const lists: Array<['metric' | 'query', unknown]> = [['metric', semantics.metrics], ['query', semantics.verified_queries]];
  for (const [kind, list] of lists) {
    if (!Array.isArray(list)) continue;
    for (const e of list) {
      const run = e?.run_with;
      if (!e?.name || !run || typeof run.tool !== 'string' || !run.arguments || typeof run.arguments !== 'object') continue;
      const params = checkedParams(service, String(e.name), Array.isArray(e.params) ? e.params : undefined, run.arguments.filter);
      if (params === null) continue;
      out.push({
        kind,
        service,
        name: String(e.name),
        description: e.description,
        question: e.question,
        unit: e.unit,
        examples: Array.isArray(e.examples) ? e.examples.map(String) : undefined,
        params,
        tool: run.tool,
        arguments: run.arguments,
      });
    }
  }
  return out;
}

/** limit / offset are the query tools' own paging arguments. */
const RESERVED_PARAMS = new Set(['limit', 'offset']);

/**
 * Params as a named tool can use them. Placeholders are filled only in
 * `filter`, so a declared param the filter never uses is dropped (with a
 * warning) rather than advertised as an argument that does nothing. null
 * (skip the entry): a param named limit/offset (df-semantic rejects those
 * too) or a placeholder with no declared param, which could never be filled.
 */
function checkedParams(service: string, name: string, params: SemanticParam[] | undefined, filter: unknown): SemanticParam[] | undefined | null {
  const used = new Set<string>();
  if (typeof filter === 'string') for (const m of filter.matchAll(/\{([A-Za-z_][A-Za-z0-9_]*)\}/g)) used.add(m[1]);
  const declared = (params ?? []).filter(p => p && typeof p.name === 'string');
  const reserved = declared.filter(p => RESERVED_PARAMS.has(p.name));
  if (reserved.length) {
    console.warn(`[semantic-tools] ${service}: "${name}" declares ${reserved.map(p => p.name).join(', ')}, which collide with the paging arguments; skipped`);
    return null;
  }
  const undeclared = [...used].filter(u => !declared.some(p => p.name === u));
  if (undeclared.length) {
    console.warn(`[semantic-tools] ${service}: "${name}" filter uses ${undeclared.map(u => `{${u}}`).join(', ')} with no declared param; skipped`);
    return null;
  }
  const unused = declared.filter(p => !used.has(p.name));
  if (unused.length) {
    console.warn(`[semantic-tools] ${service}: "${name}" declares ${unused.map(p => p.name).join(', ')} but its filter never uses them; ignored`);
  }
  const kept = declared.filter(p => used.has(p.name));
  return params === undefined && kept.length === 0 ? undefined : kept;
}

const bareSlug = (name: string): string => name.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');

/** Lowercase snake_case slug of an entry name. */
export function slug(name: string): string {
  return bareSlug(name) || 'entry';
}

/**
 * Tool name for a runnable: `metric_<slug>` / `query_<slug>`, prefixed with the
 * service when the endpoint uses prefixed tools or exposes several databases
 * (so two databases with a "revenue" metric never collide). Capped at 64.
 * When the name alone does not identify the entry (nothing left of it, cut at
 * 64, or `shared` with another entry) a short hash of the entry is appended, so
 * the same tool name never comes to mean another entry as the catalog changes.
 */
export function toolNameFor(r: SemanticRunnable, withService: boolean, shared = false): string {
  const base = `${r.kind}_${slug(r.name)}`;
  const name = withService ? `${sanitizeApiName(r.service)}_${base}` : base;
  if (!shared && name.length <= MAX_NAME && bareSlug(r.name) !== '') return name;
  const hash = createHash('sha256').update(`${r.service}\n${r.kind}\n${r.name}`).digest('hex').slice(0, 8);
  return `${name.slice(0, MAX_NAME - hash.length - 1).replace(/_+$/, '')}_${hash}`;
}

/** Tool name of every runnable, in the same order. */
export function semanticToolNames(runnables: SemanticRunnable[], apiConfigs: ApiConfig[], toolStyle: ToolStyle): string[] {
  const withService = toolStyle !== 'merged' || apiConfigs.filter(c => c.category === 'database').length > 1;
  const names = runnables.map(r => toolNameFor(r, withService));
  return names.map((n, i) => names.some((other, j) => j !== i && other === n) ? toolNameFor(runnables[i], withService, true) : n);
}

function paramField(p: SemanticParam): z.ZodTypeAny {
  let f: z.ZodTypeAny;
  switch (p.type) {
    case 'integer': f = z.number().int(); break;
    case 'number': f = z.number(); break;
    case 'boolean': f = z.boolean(); break;
    case 'date': f = z.string().describe(`${p.description ? p.description + '. ' : ''}Date, YYYY-MM-DD.`); break;
    default: f = z.string();
  }
  if (p.description && p.type !== 'date') f = f.describe(p.description);
  // Always required: a declared param fills a placeholder in the filter, which cannot run without it.
  return f;
}

/** Input schema: one argument per declared parameter; queries also take limit/offset, and grouped metrics limit when groups are capped (compact_results). */
export function schemaFor(r: SemanticRunnable, compactResults = false): z.ZodObject<any> {
  const shape: Record<string, z.ZodTypeAny> = {};
  for (const p of r.params ?? []) shape[p.name] = paramField(p);
  if (r.kind === 'query') {
    if (!shape.limit) shape.limit = z.number().int().min(1).max(1000).optional().describe('Override the row limit (max 1000).');
    if (!shape.offset) shape.offset = z.number().int().min(0).optional().describe('Rows to skip, to page through results.');
  } else if (compactResults && Array.isArray(r.arguments.group_by) && r.arguments.group_by.length > 0) {
    shape.limit = z.number().int().min(1).max(MAX_GROUP_LIMIT).optional().describe(`Max groups to return (default ${DEFAULT_GROUP_LIMIT}, max ${MAX_GROUP_LIMIT}).`);
  }
  return z.object(shape);
}

const DATE_RE = /^\d{4}-\d{2}-\d{2}([ T]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?)?$/;

/** The shape above, and a day that exists (2025-02-30 does not; as PHP's checkdate, nor does year 0000). */
function isDate(s: string): boolean {
  if (!DATE_RE.test(s) || s.startsWith('0000')) return false;
  const day = s.slice(0, 10);
  const at = new Date(`${day}T00:00:00Z`);
  return !Number.isNaN(at.getTime()) && at.toISOString().slice(0, 10) === day;
}

// DreamFactory's filter parser splits on ") OR (" / ") AND (" even inside
// quotes and has no escape for a quote, so these can never ride in a value.
const UNSAFE_CHARS = /[()'"\\\u0000-\u001f]/;
// What PHP's trim() leaves empty, and what its is_numeric() accepts.
const BLANK = /^[ \t\n\r\0\x0B]*$/;
const NUMERIC = /^\s*[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?\s*$/i;
const PLACEHOLDER = /^\{([A-Za-z_][A-Za-z0-9_]*)\}/;

/**
 * The filter text for one placeholder value. df-semantic's Placeholders is the
 * reference for which values are accepted; keep the two in step. Missing, null
 * and blank values are errors. Numbers: finite decimal numbers (no hex, no
 * booleans), and whole ones for integer. Booleans: true / false, as a boolean
 * or as that text. Dates: YYYY-MM-DD[ HH:MM[:SS]]
 * text, naming a day and time that exist. Strings (and untyped):
 * text or a number, with no ( ) ' " \ or control characters, and no comma
 * inside an IN (...) list; quotes are never doubled. Inside a quoted literal
 * the value goes in raw; outside, strings and dates are single-quoted.
 */
function placeholderValue(name: string, value: unknown, type: string | undefined, inLiteral: boolean, inList: boolean): string {
  if (value === undefined || value === null || (typeof value === 'string' && BLANK.test(value))) {
    throw new Error(`missing value for parameter "${name}"`);
  }
  const reject = (why: string) => new Error(`parameter "${name}": ${why}`);
  if (type === 'integer' || type === 'number') {
    const n = typeof value === 'number' ? value : typeof value === 'string' && NUMERIC.test(value) ? Number(value) : NaN;
    if (!Number.isFinite(n)) throw reject(`expected a finite number, got ${JSON.stringify(value)}`);
    if (type === 'number') return String(n);
    if (!Number.isInteger(n)) throw reject(`expected an integer, got ${JSON.stringify(value)}`);
    // Digits as given where possible: a long integer does not survive Number().
    return typeof value === 'string' && /^\s*-?\d+\s*$/.test(value) ? BigInt(value).toString() : BigInt(n).toString();
  }
  if (type === 'boolean') {
    if (value === true || value === 'true') return 'true';
    if (value === false || value === 'false') return 'false';
    throw reject(`expected true or false, got ${JSON.stringify(value)}`);
  }
  if (typeof value !== 'string' && (type === 'date' || typeof value !== 'number')) {
    throw reject(type === 'date' ? 'expected a date, YYYY-MM-DD (optionally with HH:MM[:SS])' : 'expected text');
  }
  const s = String(value);
  if (type === 'date' && !isDate(s)) throw reject('expected a date, YYYY-MM-DD (optionally with HH:MM[:SS])');
  if (UNSAFE_CHARS.test(s)) throw reject('the value may not contain ( ) \' " \\ or control characters');
  if (inList && s.includes(',')) throw reject('a value inside an IN (...) list may not contain a comma; pass one value');
  return inLiteral ? s : `'${s}'`;
}

/**
 * Fill every {param} in a stored filter. Quote state comes from a left-to-right
 * scan (a placeholder is inside a literal when an odd number of unescaped
 * quotes precede it), not from the characters next to it; parentheses opened
 * right after `in` mark an IN list.
 */
export function fillFilter(filter: string, values: Record<string, unknown>, types: Map<string, string | undefined>): string {
  let out = '';
  let quote: string | null = null;
  const parens: boolean[] = [];
  for (let i = 0; i < filter.length;) {
    const ch = filter[i];
    if (ch === '\\') {
      out += filter.slice(i, i + 2);
      i += 2;
      continue;
    }
    if (ch === '{') {
      const m = PLACEHOLDER.exec(filter.slice(i));
      if (m) {
        out += placeholderValue(m[1], values[m[1]], types.get(m[1]), quote !== null, parens[parens.length - 1] === true);
        i += m[0].length;
        continue;
      }
    }
    if (quote !== null) {
      if (ch === quote) quote = null;
    } else if (ch === "'" || ch === '"') {
      quote = ch;
    } else if (ch === '(') {
      parens.push(/\bin\s*$/i.test(filter.slice(0, i)));
    } else if (ch === ')') {
      parens.pop();
    }
    out += ch;
    i++;
  }
  return out;
}

/**
 * Replace each {param} placeholder in the filter with the caller's value
 * (see fillFilter). A placeholder with no value is an error, never left in
 * the filter; so is a value that could break out of its literal.
 */
export function fillArguments(r: SemanticRunnable, values: Record<string, unknown>): Record<string, unknown> {
  const args: Record<string, unknown> = JSON.parse(JSON.stringify(r.arguments));
  const types = new Map((r.params ?? []).map(p => [p.name, p.type]));
  if (typeof args.filter === 'string') {
    args.filter = fillFilter(args.filter, values, types);
  }
  // Only the arguments schemaFor() offers get here: both for queries, limit for grouped metrics.
  if (values.limit !== undefined) args.limit = values.limit;
  if (r.kind === 'query' && values.offset !== undefined) args.offset = values.offset;
  return args;
}

function describe(r: SemanticRunnable, label: string): string {
  const what = r.kind === 'metric' ? 'Approved metric' : 'Verified query';
  const parts = [`[${label}] ${what} "${r.name}".`];
  if (r.question) parts.push(`Answers: ${r.question}`);
  if (r.description) parts.push(r.description);
  if (r.unit) parts.push(`Unit: ${r.unit}.`);
  if (r.examples?.length) parts.push(`Example questions: ${r.examples.slice(0, 3).join(' | ')}`);
  parts.push('Runs the definition the data owners approved; prefer it over composing the query yourself.');
  return parts.join(' ');
}

function authKey(baseUrl: string, auth: DFAuthConfig): string {
  return createHash('sha256').update(`${baseUrl}\n${auth.sessionToken ?? ''}\n${auth.apiKey ?? ''}`).digest('hex');
}

/** One database's approved metrics and queries, read now with the caller's credentials and cached. Throws when it cannot. */
async function fetchRunnables(c: ApiConfig, auth: DFAuthConfig, timeoutMs: number): Promise<SemanticRunnable[]> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  try {
    const data = await Promise.race([
      DreamFactoryService.getApiSpec(c.baseUrl, auth, { model: 'semantics' }) as Promise<{ semantics?: unknown } | null>,
      new Promise<never>((_, reject) => { timer = setTimeout(() => reject(new Error('timed out')), timeoutMs); }),
    ]);
    const value = runnablesFrom(c.name, data?.semantics);
    cachePut(authKey(c.baseUrl, auth), value, CACHE_TTL_MS);
    return value;
  } finally {
    clearTimeout(timer);
  }
}

const sameRunnable = (a: SemanticRunnable, b: SemanticRunnable): boolean => JSON.stringify(a) === JSON.stringify(b);

/**
 * Why a listed definition may no longer run, or undefined when it may. When the
 * catalog cannot be read the call goes ahead: it was approved when listed, and
 * the role still applies to the read itself.
 */
async function withdrawn(r: SemanticRunnable, c: ApiConfig, auth: DFAuthConfig): Promise<string | undefined> {
  const hit = cache.get(authKey(c.baseUrl, auth));
  let current: SemanticRunnable[];
  if (hit && hit.ttl === CACHE_TTL_MS && Date.now() - hit.at < RECHECK_AFTER_MS) {
    current = hit.value;
  } else {
    try {
      current = await fetchRunnables(c, auth, RECHECK_TIMEOUT_MS);
    } catch (e) {
      console.warn(`[semantic-tools] ${c.name}: "${r.name}" not checked again before the call (${e instanceof Error ? e.message : e})`);
      return undefined;
    }
  }
  const now = current.find(x => x.kind === r.kind && x.name === r.name);
  if (!now) return `the ${r.kind} "${r.name}" is no longer approved, so it was not run.`;
  if (!sameRunnable(now, r)) return `the definition of "${r.name}" has changed since this tool was listed, so it was not run. List the tools again (or reconnect) and call it with the current definition.`;
  return undefined;
}

/** Approved metrics and queries for every database the caller can see, cached 30 s per credential. */
export async function loadSemanticRunnables(apiConfigs: ApiConfig[], auth: DFAuthConfig): Promise<SemanticRunnable[]> {
  const dbs = apiConfigs.filter(c => c.category === 'database');
  const lists = await Promise.all(dbs.map(async c => {
    const key = authKey(c.baseUrl, auth);
    const hit = cacheGet(key);
    if (hit) return hit;
    try {
      const value = await fetchRunnables(c, auth, FETCH_TIMEOUT_MS);
      // Logged once per load (every 30 s per credential at most), not per request.
      if (value.length) console.log(`[semantic-tools] ${c.name}: ${value.length} approved definition(s) loaded: ${value.map(r => `${r.kind}:${r.name}`).join(', ')}`);
      return value;
    } catch (e) {
      console.warn(`[semantic-tools] ${c.name}: semantics not loaded (${e instanceof Error ? e.message : e}); no named tools for it for ${NEGATIVE_TTL_MS / 1000} s`);
      cachePut(key, [], NEGATIVE_TTL_MS);
      return [];
    }
  }));
  return lists.flat();
}

/** Test hook. */
export function clearSemanticCache(): void {
  cache.clear();
}

/** Test hook. */
export function semanticCacheSize(): number {
  return cache.size;
}

/** The named tools registered on one server, by entry. */
export type NamedTools = Map<string, { tool: string; runnable: SemanticRunnable }>;

const entryKey = (r: SemanticRunnable): string => `${r.service}\n${r.kind}\n${r.name}`;

const PARAM_PLACEHOLDER: Record<string, string> = {
  integer: '<integer>', number: '<number>', boolean: '<true or false>', date: '<YYYY-MM-DD>'
};

/**
 * run_with for a catalog entry that is registered as a named tool: that tool
 * and its own arguments. undefined (keep the long form) when it is not, or when
 * the registered tool still runs an earlier definition.
 */
export function namedRunWith(tools: NamedTools): NonNullable<CallStyle['runWith']> {
  return (service, kind, entry) => {
    if (tools.size === 0) return undefined;
    const [r] = runnablesFrom(service, kind === 'metric' ? { metrics: [entry] } : { verified_queries: [entry] });
    const hit = r && tools.get(entryKey(r));
    if (!hit || !sameRunnable(hit.runnable, r)) return undefined;
    return { tool: hit.tool, arguments: Object.fromEntries((r.params ?? []).map(p => [p.name, PARAM_PLACEHOLDER[p.type ?? ''] ?? '<text>'])) };
  };
}

/**
 * Register one tool per runnable. Pinned: under the lazy facade they stay in
 * tools/list (they are the point of opting in), and they never count against
 * the catalog size that switches the facade on.
 */
export function registerSemanticTools(
  server: McpServer,
  sessionManager: SessionService,
  apiConfigs: ApiConfig[],
  runnables: SemanticRunnable[],
  toolStyle: ToolStyle,
  disabledTools?: Set<string>,
  features: { compactResults?: boolean; namedTools?: NamedTools } = {}
): string[] {
  if (runnables.length === 0) return [];
  const registerTool = createToolRegistrar(server, disabledTools);
  const byName = new Map(apiConfigs.map(c => [c.name, c]));
  const toolNames = semanticToolNames(runnables, apiConfigs, toolStyle);
  // A metric's alias is part of its approved definition, so named tools always
  // apply aggregate aliases (semanticCatalog: true here touches only that; the
  // tools themselves exist only under the semantic_tools opt-in).
  const handlers = new Map(
    baseTools({ semanticCatalog: true, compactResults: features.compactResults })
      .filter(t => SEMANTIC_BASE_TOOLS.has(t.name))
      .map(t => [t.name, t])
  );
  const names: string[] = [];
  // ponytail: _registeredTools is SDK-private (same trick as installArgNormalizer); the lazy catalog is the fallback.
  const registered = (server as any)._registeredTools as Record<string, unknown> | undefined;
  const taken = (name: string) => (registered !== undefined && name in registered) || lazyStateFor(server)?.catalog.has(name) === true;

  for (const [i, r] of runnables.entries()) {
    const apiConfig = byName.get(r.service);
    const base = handlers.get(r.tool);
    if (!apiConfig || !base) {
      if (apiConfig && !SEMANTIC_BASE_TOOLS.has(r.tool)) console.warn(`[semantic-tools] ${r.service}: "${r.name}" runs ${r.tool}; only ${[...SEMANTIC_BASE_TOOLS].join(' / ')} can be named tools, skipped`);
      continue;
    }
    // Mirror disabled_tools for the verb the entry runs: prefixed per service
    // (hr_aggregate_data) or by bare name (aggregate_data), as registerMergedTools does.
    if (disabledTools?.has(r.tool) || disabledTools?.has(`${sanitizeApiName(r.service)}_${r.tool}`)) continue;
    const name = toolNames[i];
    // The SDK throws on a duplicate name, which would fail the whole request.
    // Anything registered before us (built-in, custom, function tool) wins.
    if (taken(name)) {
      console.warn(`[semantic-tools] ${r.service}: "${r.name}" would be ${name}, which is already registered; skipped`);
      continue;
    }
    names.push(name);
    if (!disabledTools?.has(name)) features.namedTools?.set(entryKey(r), { tool: name, runnable: r });
    registerTool(
      name,
      r.question ?? r.name,
      describe(r, apiConfig.name),
      schemaFor(r, features.compactResults),
      async (params, context) => {
        const auth = getAuth(sessionManager, context.sessionId);
        const why = await withdrawn(r, apiConfig, auth);
        if (why) return respondError(`${name}: ${why}`);
        let args: Record<string, unknown>;
        try {
          args = fillArguments(r, params ?? {});
        } catch (e) {
          return respondError(`${name}: ${e instanceof Error ? e.message : e}`);
        }
        return base.handler(args, context, apiConfig, auth, {});
      },
      { annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false }, pinned: true }
    );
  }
  return names;
}
