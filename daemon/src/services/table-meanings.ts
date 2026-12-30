import { DreamFactoryService, type DFAuthConfig } from './dreamfactory.service.js';
import { authKey } from './df-headers.js';
import type { ApiConfig } from '../types.js';

/**
 * semantic_catalog: the approved business terms of one table, put where a
 * model reads the table definition (get_table_schema, get_table_fields), so the meaning of a
 * column or of a coded value does not depend on get_semantics being called
 * first. Read with the caller's own credentials and kept for 30 s.
 */

const TTL_MS = 30_000;
/** A definition is not held up longer than this for its meanings. */
const TIMEOUT_MS = 3_000;
const MAX = 500;
const cache = new Map<string, { at: number; glossary: any[] }>();

/** Approved glossary of a database; empty when there is none, or it cannot be read now. */
export async function glossaryOf(api: ApiConfig, auth: DFAuthConfig): Promise<any[]> {
  // A role without the API description has no catalog either: do not ask.
  if (api.scope && !api.scope.mayGet('_spec')) return [];
  const key = authKey(api.baseUrl, auth);
  const hit = cache.get(key);
  if (hit && Date.now() - hit.at < TTL_MS) return hit.glossary;
  let glossary: any[] = [];
  let timer: ReturnType<typeof setTimeout> | undefined;
  try {
    const data = await Promise.race([
      DreamFactoryService.getApiSpec(api.baseUrl, auth, { model: 'semantics' }) as Promise<any>,
      new Promise<never>((_, reject) => { timer = setTimeout(() => reject(new Error('timed out')), TIMEOUT_MS); }),
    ]);
    if (Array.isArray(data?.semantics?.glossary)) glossary = data.semantics.glossary;
  } catch (e) {
    console.warn(`[table-meanings] ${api.name}: no meanings for now (${e instanceof Error ? e.message : e})`);
  } finally {
    clearTimeout(timer);
  }
  cache.delete(key);
  while (cache.size >= MAX) cache.delete(cache.keys().next().value as string);
  cache.set(key, { at: Date.now(), glossary });
  return glossary;
}

/** Test hook. */
export const clearGlossaryCache = (): void => cache.clear();

const sentence = (t: any): string => t.meaning ? `${t.term}: ${t.meaning}` : String(t.term);

/**
 * Adds to a table definition: `meaning` and `value_meanings` (stored value =>
 * what it stands for) on a column, `business_terms` for terms that cover the
 * table or a condition on it.
 */
export function withMeanings(schema: any, glossary: any[]): any {
  if (!schema || typeof schema !== 'object' || !Array.isArray(schema.field)) return schema;
  const table = schema.alias || schema.name;
  const about = glossary.filter(t => t?.term && t.table === table);
  if (about.length === 0) return schema;

  const columns = new Map<string, { meaning: string[]; values: Record<string, string> }>();
  const names = new Set(schema.field.map((f: any) => f?.alias || f?.name));
  const terms: Array<Record<string, unknown>> = [];
  for (const t of about) {
    if (!names.has(t.field) || (t.filter && !('value' in t))) {
      terms.push({ term: t.term, meaning: t.meaning, field: t.field, filter: t.filter });
      continue;
    }
    const column = columns.get(t.field) ?? { meaning: [], values: {} };
    if ('value' in t) column.values[String(t.value)] = sentence(t);
    else column.meaning.push(sentence(t));
    columns.set(t.field, column);
  }

  const field = schema.field.map((f: any) => {
    const column = columns.get(f?.alias || f?.name);
    if (!column) return f;
    return {
      ...f,
      ...(column.meaning.length ? { meaning: column.meaning.join('; ') } : {}),
      ...(Object.keys(column.values).length ? { value_meanings: column.values } : {}),
    };
  });
  return { ...schema, field, ...(terms.length ? { business_terms: terms } : {}) };
}

/** The same for the column list of a table (get_table_fields): its keys stay, the meanings are added. */
export function withFieldMeanings(data: any, table: string, glossary: any[]): any {
  if (!Array.isArray(data?.resource)) return data;
  const { field, business_terms } = withMeanings({ name: table, field: data.resource }, glossary);
  return { ...data, resource: field, ...(business_terms ? { business_terms } : {}) };
}

/** Without the keys that say nothing (null), at any depth. */
export function withoutNulls(data: any): any {
  if (Array.isArray(data)) return data.map(withoutNulls);
  if (!data || typeof data !== 'object') return data;
  return Object.fromEntries(Object.entries(data).filter(([, v]) => v !== null && v !== undefined).map(([k, v]) => [k, withoutNulls(v)]));
}
