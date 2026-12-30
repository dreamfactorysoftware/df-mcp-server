import { dfHeaders } from './df-headers.js';
import { BY_TOOL_HEADER, isFinal, RequestFailed } from './refusal.js';
import { routineBody } from './routine-body.js';
import { collectRewrites, MASKING_REWRITES_HEADER, rewrittenColumns } from './masking-note.js';

export type DFAuthConfig = {
  sessionToken?: string; // Optional for API-key-only auth
  apiKey?: string; // Can be used alone when the app has a role assigned
};

export type FileContentResult =
  | { kind: 'text'; content: string }
  | { kind: 'image'; mimeType: string; data: string }
  | { kind: 'audio'; mimeType: string; data: string };

export type DFService = {
  name: string;
  label: string;
  type: string;
};

/**
 * Default timeout (in ms) for all HTTP requests to the DreamFactory API.
 *
 * 60s, not 30s: `GET {service}/_spec?model=true` (what get_data_model calls)
 * takes ~33s uncached against a 28-table MySQL service measured over loopback,
 * so a 30s ceiling aborted the call every time and no amount of routing or
 * caching changed that. The underlying spec call is still too slow and is
 * tracked separately.
 */
const REQUEST_TIMEOUT_MS = 60_000;

// Known DreamFactory database service types
const DATABASE_SERVICE_TYPES = new Set([
  'sqlite',
  'mysql',
  'mariadb',
  'pgsql',
  'sqlsrv',
  'oracle',
  'ibmdb2',
  'informix',
  'firebird',
  'mongodb',
  'couchdb',
  'dynamodb',
  'hana',
  'databricks',
  'salesforce_db',
  'aws_redshift',
  'snowflake',
]);

// Known DreamFactory file service types
const FILE_SERVICE_TYPES = new Set([
  'local_file',
  'aws_s3',
  'azure_blob',
  'rackspace_cloud_files',
  'openstack_object_storage',
  'ftp_file',
  'sftp_file',
  'webdav_file',
]);

/**
 * Endpoint opt-ins that change aggregate_data results. Both absent (the
 * default): exactly 1.4.1's behaviour.
 *  aliases: semantic_catalog - rename DreamFactory's FN_column keys to the caller's aliases.
 *  groupLimit: compact_results - cap grouped results at this many groups (1.4.1 pages up to 50,000).
 */
export type AggregateBehaviour = { aliases?: boolean; groupLimit?: number };

/** A server-side aggregate came back without its value. Never retried client-side: the rows read there are masked too. */
class AggregateNotCalculated extends Error {}

export class DreamFactoryService {
  /**
   * Get all available services from DreamFactory.
   * Call this with the base DreamFactory URL (e.g., http://localhost/api/v2)
   */
  static async getServices(baseUrl: string, auth: DFAuthConfig): Promise<DFService[]> {
    const url = `${baseUrl}/system/service`;
    console.log('[DreamFactoryService.getServices] Fetching from:', url);
    const response = await this.request('GET', url, auth) as { resource?: DFService[] };
    console.log('[DreamFactoryService.getServices] Full response:', JSON.stringify(response, null, 2));
    console.log('[DreamFactoryService.getServices] Response resource count:', response.resource?.length ?? 0);
    return response.resource ?? [];
  }

  /**
   * Get database services only (filtered by known database types)
   */
  static async getDatabaseServices(baseUrl: string, auth: DFAuthConfig): Promise<DFService[]> {
    const services = await this.getServices(baseUrl, auth);
    console.log('[DreamFactoryService.getDatabaseServices] All services with all fields:');
    services.forEach((s, i) => {
      console.log(`  [${i}] name="${s.name}" label="${s.label}" type="${s.type}"`);
    });
    const dbServices = services.filter(service => DATABASE_SERVICE_TYPES.has(service.type));
    console.log('[DreamFactoryService.getDatabaseServices] Filtered database services:', dbServices.map(s => `${s.name} (${s.type})`));
    return dbServices;
  }

  /**
   * Get file services only (filtered by known file types)
   */
  static async getFileServices(baseUrl: string, auth: DFAuthConfig): Promise<DFService[]> {
    const services = await this.getServices(baseUrl, auth);
    const fileServices = services.filter(service => FILE_SERVICE_TYPES.has(service.type));
    console.log('[DreamFactoryService.getFileServices] Filtered file services:', fileServices.map(s => `${s.name} (${s.type})`));
    return fileServices;
  }

  // ============================================================================
  // File API Methods
  // ============================================================================

  /**
   * List files and folders in a container/path
   */
  static async listFiles(
    baseUrl: string,
    auth: DFAuthConfig,
    path: string = '',
    options: Record<string, unknown> = {}
  ): Promise<unknown> {
    const params = new URLSearchParams();
    if (options.include_files !== undefined) params.set('include_files', String(options.include_files));
    if (options.include_folders !== undefined) params.set('include_folders', String(options.include_folders));
    if (options.full_tree !== undefined) params.set('full_tree', String(options.full_tree));
    if (options.zip !== undefined) params.set('zip', String(options.zip));

    const encodedPath = path ? encodeURIComponent(path).replace(/%2F/g, '/') : '';
    return this.request('GET', `${baseUrl}/${encodedPath}`, auth, params);
  }

  /**
   * Get file content, returning typed results based on the response content type.
   */
  static async getFileContent(
    baseUrl: string,
    auth: DFAuthConfig,
    filePath: string
  ): Promise<FileContentResult> {
    const encodedPath = encodeURIComponent(filePath).replace(/%2F/g, '/');
    const url = `${baseUrl}/${encodedPath}`;

    const response = await this.requestRaw('GET', url, auth);
    const contentType = response.headers.get('content-type') ?? 'application/octet-stream';
    const mimeType = contentType.split(';')[0].trim();

    if (mimeType.startsWith('image/')) {
      const buffer = Buffer.from(await response.arrayBuffer());
      return { kind: 'image', mimeType, data: buffer.toString('base64') };
    }

    if (mimeType.startsWith('audio/')) {
      const buffer = Buffer.from(await response.arrayBuffer());
      return { kind: 'audio', mimeType, data: buffer.toString('base64') };
    }

    // Text-like types: text/*, application/json, application/xml, etc.
    const text = await response.text();
    return { kind: 'text', content: text };
  }

  /**
   * Create a folder
   */
  static async createFolder(
    baseUrl: string,
    auth: DFAuthConfig,
    folderPath: string
  ): Promise<unknown> {
    const encodedPath = encodeURIComponent(folderPath).replace(/%2F/g, '/');
    const url = `${baseUrl}/${encodedPath}/`;
    return this.request('POST', url, auth, undefined, { folder: { name: folderPath.split('/').pop() } });
  }

  /**
   * Delete a file or folder
   */
  static async deleteFile(
    baseUrl: string,
    auth: DFAuthConfig,
    path: string,
    options: Record<string, unknown> = {}
  ): Promise<unknown> {
    const params = new URLSearchParams();
    if (options.force !== undefined) params.set('force', String(options.force));

    const encodedPath = encodeURIComponent(path).replace(/%2F/g, '/');
    return this.request('DELETE', `${baseUrl}/${encodedPath}`, auth, params);
  }

  /**
   * Get file/folder properties
   */
  static async getFileProperties(
    baseUrl: string,
    auth: DFAuthConfig,
    path: string
  ): Promise<unknown> {
    const params = new URLSearchParams();
    params.set('include_properties', 'true');

    const encodedPath = encodeURIComponent(path).replace(/%2F/g, '/');
    return this.request('GET', `${baseUrl}/${encodedPath}`, auth, params);
  }

  /**
   * Create a file with the given content
   */
  static async createFile(
    baseUrl: string,
    auth: DFAuthConfig,
    filePath: string,
    content: string
  ): Promise<unknown> {
    const encodedPath = encodeURIComponent(filePath).replace(/%2F/g, '/');
    return this.request('POST', `${baseUrl}/${encodedPath}`, auth, undefined, content);
  }

  static async getTables(baseUrl: string, auth: DFAuthConfig): Promise<unknown> {
    return this.request('GET', `${baseUrl}/_schema`, auth);
  }

  static async getTableSchema(tableName: string, baseUrl: string, auth: DFAuthConfig): Promise<unknown> {
    return this.request('GET', `${baseUrl}/_schema/${encodeURIComponent(tableName)}`, auth);
  }

  /** `rewrites` collects what Data Masking changed in the request (see masking-note.ts). */
  static async getTableData(
    baseUrl: string,
    auth: DFAuthConfig,
    options: Record<string, unknown> = {},
    rewrites?: Set<string>,
    byTool = false
  ): Promise<unknown> {
    const params = new URLSearchParams();
    const append = (key: string, value?: unknown) => {
      if (value === undefined || value === null || value === '') {
        return;
      }
      if (Array.isArray(value)) {
        params.set(key, value.join(','));
      } else {
        params.set(key, String(value));
      }
    };

    append('fields', options.fields);
    append('filter', options.filter);
    append('offset', options.offset);
    append('limit', options.limit);
    append('order', options.order);
    append('group', options.group);
    append('continue', options.continue);
    append('related', options.related);
    append('count_only', options.count_only);
    append('include_count', options.include_count);
    append('include_schema', options.include_schema);
    append('ids', options.ids);

    const url = `${baseUrl}/_table/${encodeURIComponent(String(options.table_name ?? ''))}`;
    return this.request('GET', url, auth, params, undefined, rewrites, byTool ? { [BY_TOOL_HEADER]: '1' } : undefined);
  }

  static async createRecords(
    tableName: string,
    baseUrl: string,
    auth: DFAuthConfig,
    records: Record<string, unknown>[],
    options: Record<string, unknown> = {}
  ): Promise<unknown> {
    return this.request('POST', `${baseUrl}/_table/${encodeURIComponent(tableName)}`, auth, this.buildParams(options), {
      resource: records
    });
  }

  static async updateRecords(
    tableName: string,
    baseUrl: string,
    auth: DFAuthConfig,
    records: Record<string, unknown>[],
    options: Record<string, unknown> = {}
  ): Promise<unknown> {
    return this.request('PATCH', `${baseUrl}/_table/${encodeURIComponent(tableName)}`, auth, this.buildParams(options), {
      resource: records
    });
  }

  static async deleteRecords(
    tableName: string,
    baseUrl: string,
    auth: DFAuthConfig,
    options: Record<string, unknown> = {}
  ): Promise<unknown> {
    return this.request('DELETE', `${baseUrl}/_table/${encodeURIComponent(tableName)}`, auth, this.buildParams(options));
  }

  static async getTableFields(tableName: string, baseUrl: string, auth: DFAuthConfig, refresh?: boolean): Promise<unknown> {
    const params = new URLSearchParams();
    if (refresh !== undefined) {
      params.set('refresh', String(refresh));
    }
    return this.request('GET', `${baseUrl}/_schema/${encodeURIComponent(tableName)}/_field`, auth, params);
  }

  static async getTableRelationships(
    tableName: string,
    baseUrl: string,
    auth: DFAuthConfig,
    refresh?: boolean
  ): Promise<unknown> {
    const params = new URLSearchParams();
    if (refresh !== undefined) {
      params.set('refresh', String(refresh));
    }
    return this.request('GET', `${baseUrl}/_schema/${encodeURIComponent(tableName)}/_related`, auth, params);
  }

  static async getStoredProcedures(baseUrl: string, auth: DFAuthConfig): Promise<unknown> {
    return this.request('GET', `${baseUrl}/_proc`, auth);
  }

  static async callStoredProcedure(
    procedureName: string,
    baseUrl: string,
    auth: DFAuthConfig,
    parameters?: Record<string, unknown>,
    wrapper?: string,
    returns?: string
  ): Promise<unknown> {
    const params = new URLSearchParams();
    if (wrapper) params.set('wrapper', wrapper);
    if (returns) params.set('returns', returns);
    return this.request('POST', `${baseUrl}/_proc/${encodeURIComponent(procedureName)}`, auth, params, routineBody(parameters));
  }

  static async getStoredFunctions(baseUrl: string, auth: DFAuthConfig): Promise<unknown> {
    return this.request('GET', `${baseUrl}/_func`, auth);
  }

  static async callStoredFunction(
    functionName: string,
    baseUrl: string,
    auth: DFAuthConfig,
    parameters?: Record<string, unknown>,
    returns?: string
  ): Promise<unknown> {
    const params = new URLSearchParams();
    if (returns) params.set('returns', returns);
    return this.request('POST', `${baseUrl}/_func/${encodeURIComponent(functionName)}`, auth, params, routineBody(parameters));
  }

  static async getDatabaseResources(
    baseUrl: string,
    auth: DFAuthConfig,
    options: Record<string, unknown> = {}
  ): Promise<unknown> {
    return this.request('GET', baseUrl, auth, this.buildParams(options));
  }

  /**
   * Server-side aggregation via DreamFactory's GROUP BY + aggregate fields support.
   * Pushes SUM/COUNT/AVG/MIN/MAX down to the database in a single API call.
   * Falls back to client-side pagination if the server doesn't support aggregate fields;
   * a call that was refused, or is about a table that is not there, ends with that answer.
   */
  static async aggregateData(
    baseUrl: string,
    auth: DFAuthConfig,
    options: {
      table_name: string;
      aggregates: Array<{ function: string; field: string; alias?: string }>;
      filter?: string;
      group_by?: string[];
      limit?: number;
    },
    behaviour: AggregateBehaviour = {},
    rewrites: Set<string> = new Set()
  ): Promise<unknown> {
    const { table_name: tableName, aggregates, filter, group_by: groupBy } = options;
    // compact_results: a grouping on a high-cardinality column used to page
    // through 50,000 groups (3.6 MB seen in production logs). Cap it; the
    // caller can raise the limit or narrow with a filter. Off: 1.4.1 paging.
    const groupLimit = behaviour.groupLimit === undefined
      ? undefined
      : Math.max(1, Math.min(5000, Math.floor(behaviour.groupLimit)));
    const alias = (rows: Record<string, unknown>[]) => behaviour.aliases ? applyAggregateAliases(rows, aggregates, groupBy) : rows;

    // Build fields list: group-by columns + aggregate expressions
    const fields: string[] = [];
    if (groupBy) {
      fields.push(...groupBy);
    }
    for (const agg of aggregates) {
      const fn = (agg.function || '').toUpperCase();
      const field = agg.field || '*';
      fields.push(`${fn}(${field})`);
    }

    // Try server-side aggregation first (single API call). DreamFactory accepts
    // aggregate fields with or without GROUP BY, so whole-table MIN/MAX/COUNT
    // also push down instead of paging the table through the 100k-row fallback.
    {
      const read = async (params: Record<string, unknown>): Promise<Record<string, unknown>[]> => {
        const data = await this.getTableData(baseUrl, auth, params, rewrites) as Record<string, unknown>;
        const rows = (data?.resource ?? []) as Record<string, unknown>[];
        assertCalculated(rows[0], aggregates, rewrites);
        return rows;
      };
      try {
        const params: Record<string, unknown> = { table_name: tableName, fields };
        if (filter) {
          params.filter = filter;
        }
        if (!groupBy || groupBy.length === 0) {
          // Whole-table aggregate: exactly one row.
          return { results: alias(await read({ ...params, limit: 1 })), mode: 'server-side' };
        }
        // Grouped: DreamFactory caps every response at the service's max_records
        // (commonly 1000), so page through the groups. Ordering by the group
        // columns makes offset paging deterministic (no missing or duplicate groups).
        params.group = groupBy.join(',');
        // DreamFactory splits the order clause on spaces, so a group column whose
        // name contains one cannot be ordered by: leave the order out and check
        // for repeated groups instead (a repeat means the pages shifted).
        const ordered = !groupBy.some(g => /\s/.test(g));
        if (ordered) params.order = groupBy.join(',');
        const checkPages = (rows: Record<string, unknown>[]) => {
          if (ordered || rows.length <= PAGE) return;
          if (new Set(rows.map(r => JSON.stringify(groupBy.map(g => r[g])))).size !== rows.length) {
            throw new Error('groups repeated across unordered pages');
          }
        };
        const PAGE = 1000;
        if (groupLimit === undefined) {
          const MAX_GROUPS = 50000;
          const rows: Record<string, unknown>[] = [];
          let truncated = false;
          for (let offset = 0; ; offset += PAGE) {
            const page = await read({ ...params, limit: PAGE, offset });
            rows.push(...page);
            if (page.length < PAGE) break;
            if (rows.length >= MAX_GROUPS) { truncated = true; break; }
          }
          checkPages(rows);
          const results = alias(rows);
          return truncated
            ? { results, mode: 'server-side', groups: results.length, truncated: true, note: `Stopped at ${MAX_GROUPS} groups; add a filter to narrow the grouping.` }
            : { results, mode: 'server-side', groups: results.length };
        }
        // Fetch one group past the limit so we know whether there are more.
        const rows: Record<string, unknown>[] = [];
        for (let offset = 0; rows.length <= groupLimit; offset += PAGE) {
          const want = Math.min(PAGE, groupLimit + 1 - rows.length);
          const page = await read({ ...params, limit: want, offset });
          rows.push(...page);
          if (page.length < want) break;
        }
        checkPages(rows);
        const truncated = rows.length > groupLimit;
        const results = alias(rows.slice(0, groupLimit));
        return truncated
          ? { results, mode: 'server-side', groups: results.length, truncated: true, note: `Showing the first ${groupLimit} groups; more exist. Narrow with a filter or raise limit (max 5000).` }
          : { results, mode: 'server-side', groups: results.length };
      } catch (serverErr) {
        // Reading the rows instead is for databases that do not calculate, not for calls that were refused.
        if (serverErr instanceof AggregateNotCalculated || isFinal(serverErr)) throw serverErr;
        console.warn('[aggregateData] Server-side aggregation failed, falling back to client-side:', serverErr instanceof Error ? serverErr.message : serverErr);
      }
    }

    // Fallback: client-side aggregation (paginated fetch + JS compute)
    const PAGE_SIZE = 1000;
    const neededFields = new Set<string>();
    for (const agg of aggregates) {
      if (agg.field && agg.field !== '*') neededFields.add(agg.field);
    }
    if (groupBy) {
      for (const g of groupBy) neededFields.add(g);
    }
    const fieldsParam = neededFields.size > 0 ? Array.from(neededFields) : undefined;

    let allRows: Record<string, unknown>[] = [];
    let offset = 0;
    let totalCount: number | null = null;

    while (true) {
      const params: Record<string, unknown> = { table_name: tableName, limit: PAGE_SIZE, offset };
      if (fieldsParam) params.fields = fieldsParam;
      if (filter) params.filter = filter;
      if (offset === 0) params.include_count = true;

      const data = await this.getTableData(baseUrl, auth, params, rewrites, true) as Record<string, unknown>;
      const rows = (data?.resource ?? []) as Record<string, unknown>[];
      if (totalCount === null && (data?.meta as Record<string, unknown>)?.count !== undefined) {
        totalCount = (data.meta as Record<string, unknown>).count as number;
      }
      allRows = allRows.concat(rows);
      if (rows.length < PAGE_SIZE) break;
      offset += PAGE_SIZE;
      if (offset >= 100000) break;
    }

    const computeAgg = (rows: Record<string, unknown>[], aggs: typeof aggregates) => {
      const result: Record<string, unknown> = {};
      for (const agg of aggs) {
        const fn = (agg.function || '').toUpperCase();
        const field = agg.field || '*';
        let alias = agg.alias || `${fn}_${field}`;
        // semantic_catalog: an alias that would overwrite a group column or an
        // earlier result keeps DreamFactory's server-side key, as applyAggregateAliases does.
        if (behaviour.aliases && agg.alias && (groupBy?.includes(alias) || alias in result)) alias = serverAggregateKey(agg);
        if (fn === 'COUNT') {
          result[alias] = field === '*' ? rows.length : rows.filter(r => r[field] != null).length;
        } else if ((fn === 'MIN' || fn === 'MAX') && rows.some(r => r[field] != null && !isNumeric(r[field]))) {
          // Dates and text: parseFloat would reduce 2026-02-11 to 2026. ISO dates sort as text.
          const texts = rows.filter(r => r[field] != null).map(r => String(r[field]));
          result[alias] = texts.reduce((a, b) => ((fn === 'MIN' ? b < a : b > a) ? b : a));
        } else {
          const values = rows.map(r => parseFloat(String(r[field]))).filter(v => !isNaN(v));
          if (values.length === 0) { result[alias] = null; continue; }
          if (fn === 'SUM') result[alias] = Math.round(values.reduce((a, b) => a + b, 0) * 100) / 100;
          else if (fn === 'AVG') result[alias] = Math.round((values.reduce((a, b) => a + b, 0) / values.length) * 100) / 100;
          else if (fn === 'MIN') result[alias] = Math.min(...values);
          else if (fn === 'MAX') result[alias] = Math.max(...values);
          else result[alias] = null;
        }
      }
      return result;
    };

    if (groupBy && groupBy.length > 0) {
      const groups: Record<string, { _key: Record<string, unknown>; _rows: Record<string, unknown>[] }> = {};
      for (const row of allRows) {
        const key = groupBy.map(g => String(row[g] ?? 'NULL')).join('|');
        if (!groups[key]) {
          groups[key] = { _key: {}, _rows: [] };
          for (const g of groupBy) groups[key]._key[g] = row[g];
        }
        groups[key]._rows.push(row);
      }
      const all = Object.values(groups).map(g => ({ ...g._key, ...computeAgg(g._rows, aggregates) }));
      if (groupLimit === undefined || all.length <= groupLimit) {
        return { results: all, rows_scanned: allRows.length, total_count: totalCount, mode: 'client-side-fallback' };
      }
      // Grouping order here is object-key order (integer-like keys first), not
      // anything meaningful; sort like the server-side ORDER BY group_by so the
      // groups kept are the first ones in that order, and say so.
      const cmp = (a: unknown, b: unknown): number => {
        if (a === b) return 0;
        if (a === null || a === undefined) return -1;
        if (b === null || b === undefined) return 1;
        if (typeof a === 'number' && typeof b === 'number') return a - b;
        if (typeof a === 'number') return -1;
        if (typeof b === 'number') return 1;
        return String(a) < String(b) ? -1 : 1;
      };
      all.sort((x, y) => {
        for (const g of groupBy) {
          const c = cmp((x as Record<string, unknown>)[g], (y as Record<string, unknown>)[g]);
          if (c !== 0) return c;
        }
        return 0;
      });
      const results = all.slice(0, groupLimit);
      return { results, groups: all.length, truncated: true, note: `Showing the first ${groupLimit} of ${all.length} groups, ordered by ${groupBy.join(', ')}. Narrow with a filter or raise limit (max 5000).`, rows_scanned: allRows.length, total_count: totalCount, mode: 'client-side-fallback' };
    }

    return { results: [computeAgg(allRows, aggregates)], rows_scanned: allRows.length, total_count: totalCount, mode: 'client-side-fallback' };
  }

  /**
   * Get the OpenAPI spec for this service via _spec endpoint.
   * Supports compact mode, resource filtering, and model mode.
   */
  static async getApiSpec(
    baseUrl: string,
    auth: DFAuthConfig,
    options: {
      compact?: boolean;
      resource_name?: string;
      tables?: boolean;
      model?: boolean | 'semantics';
      refresh?: boolean;
      format?: string;
      /** semantic_catalog: ask df-core for the enriched model (?model=true&enrich=true). */
      enrich?: boolean;
    } = {}
  ): Promise<unknown> {
    const params = new URLSearchParams();
    if (options.compact) params.set('compact', 'true');
    if (options.resource_name) params.set('resource_name', options.resource_name);
    if (options.tables) params.set('tables', 'true');
    if (options.model) params.set('model', options.model === 'semantics' ? 'semantics' : 'true');
    if (options.enrich) params.set('enrich', 'true');
    if (options.refresh) params.set('refresh', 'true');
    if (options.format) params.set('format', options.format);
    return this.request('GET', `${baseUrl}/_spec`, auth, params);
  }

  private static buildParams(options: Record<string, unknown>): URLSearchParams {
    const params = new URLSearchParams();
    Object.entries(options).forEach(([key, value]) => {
      if (value === undefined || value === null) {
        return;
      }
      if (Array.isArray(value)) {
        params.set(key, value.join(','));
      } else {
        params.set(key, String(value));
      }
    });
    return params;
  }

  private static async requestRaw(
    method: string,
    url: string,
    auth: DFAuthConfig,
    params?: URLSearchParams
  ): Promise<Response> {
    // Require at least one auth method (API-key-only works when the app has a role)
    if (!auth.sessionToken && !auth.apiKey) {
      throw new Error('Either session token or API key is required');
    }

    const target = new URL(url);
    if (params) {
      params.forEach((value, key) => target.searchParams.set(key, value));
    }

    const headers: Record<string, string> = dfHeaders(auth, target);

    console.log(`[DreamFactoryService.requestRaw] ${method} ${target.toString()}`);

    const response = await fetch(target, {
      method,
      headers,
      signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
    });

    console.log(`[DreamFactoryService.requestRaw] Response status: ${response.status} ${response.statusText}`);

    if (!response.ok) {
      const text = await response.text();
      console.error(`[DreamFactoryService.requestRaw] Error response:`, text);
      throw new RequestFailed(text || response.statusText, response.status);
    }

    return response;
  }

  private static async request(
    method: string,
    url: string,
    auth: DFAuthConfig,
    params?: URLSearchParams,
    body?: Record<string, unknown> | string,
    rewrites?: Set<string>,
    more?: Record<string, string>
  ): Promise<unknown> {
    // Require at least one auth method (API-key-only works when the app has a role)
    if (!auth.sessionToken && !auth.apiKey) {
      throw new Error('Either session token or API key is required');
    }

    const target = new URL(url);

    if (params) {
      params.forEach((value, key) => target.searchParams.set(key, value));
    }

    const headers: Record<string, string> = {
      Accept: 'application/json',
      ...dfHeaders(auth, target),
      ...more,
    };

    if (body) {
      headers['Content-Type'] = typeof body === 'string' ? 'text/plain' : 'application/json';
    }

    console.log(`[DreamFactoryService.request] ${method} ${target.toString()}`);

    const response = await fetch(target, {
      method,
      headers,
      body: body ? (typeof body === 'string' ? body : JSON.stringify(body)) : undefined,
      signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
    });

    console.log(`[DreamFactoryService.request] Response status: ${response.status} ${response.statusText}`);

    if (!response.ok) {
      const text = await response.text();
      console.error(`[DreamFactoryService.request] Error response:`, text);
      throw new RequestFailed(text || response.statusText, response.status);
    }

    if (rewrites) collectRewrites(response.headers.get(MASKING_REWRITES_HEADER), rewrites);

    // A function that gives null answers 200 without a body.
    const text = await response.text();
    return text.trim() === '' ? null : JSON.parse(text);
  }
}

/** A number, or text that is a number from end to end (databases return decimals as text). */
function isNumeric(v: unknown): boolean {
  return typeof v === 'number' || (typeof v === 'string' && v.trim() !== '' && Number.isFinite(Number(v)));
}

/** DreamFactory's key for a server-side aggregate column: FN_column, COUNT(*) is COUNT_ALL. */
function serverAggregateKey(agg: { function: string; field: string }): string {
  const fn = (agg.function || '').toUpperCase();
  const field = agg.field || '*';
  return field === '*' ? `${fn}_ALL` : `${fn}_${field.replace(/[^a-zA-Z0-9_]/g, '_')}`;
}

/**
 * Throws when a server-side aggregate is missing from the rows. Data Masking
 * drops SUM/AVG/MIN/MAX of a masked column from the request; with nothing else
 * asked for, DreamFactory then returns plain key columns, which would read as
 * the value. Databases may fold a key's case or cut it at their identifier
 * limit (30 at the least), so both still count as present.
 */
function assertCalculated(
  row: Record<string, unknown> | undefined,
  aggregates: Array<{ function: string; field: string }>,
  rewrites: Set<string>
): void {
  // Repeated underscores: DreamFactory writes one per byte of a non-ASCII character, serverAggregateKey one per character.
  const plain = (key: string) => key.toLowerCase().replace(/_+/g, '_');
  const keys = row && Object.keys(row).map(k => ({ key: plain(k), cut: k.length >= 30 }));
  const dropped = rewrittenColumns(rewrites, 'fields').map(c => c.toLowerCase());
  const missing = (aggregates ?? []).filter(agg => {
    // COUNT of a masked column is allowed, so it is never the dropped one.
    if (agg.function?.toUpperCase() !== 'COUNT' && dropped.includes((agg.field || '*').toLowerCase())) return true;
    const want = plain(serverAggregateKey(agg));
    return keys !== undefined && !keys.some(({ key, cut }) => key === want || (cut && want.startsWith(key)));
  });
  if (missing.length === 0) return;
  // Masking touched nothing: this service just does not calculate. The caller works it out from the rows instead.
  if (rewrites.size === 0) throw new Error('the service returned rows without the aggregate');
  const what = missing.map(agg => `${agg.function.toUpperCase()}(${agg.field || '*'})`).join(', ');
  throw new AggregateNotCalculated(`${what} was not calculated. ` + (missing.some(agg => agg.field && agg.field !== '*')
    ? 'The column is probably masked for this role. There is no value to report.'
    : 'The service returned rows without it. There is no value to report.'));
}

/**
 * DreamFactory names a server-side aggregate column FN_column (COUNT(*) is
 * COUNT_ALL) and ignores any alias, so a metric asking for `revenue` came back
 * as SUM_total_amount. Apply the caller's aliases to the rows here (only under
 * semantic_catalog or a named semantic tool). An alias never overwrites a
 * group_by column or a key already in the row (another column or an earlier
 * alias): that aggregate keeps DreamFactory's key instead. The key is matched
 * case-insensitively, because some databases (PostgreSQL) return it folded to
 * lower case.
 */
export function applyAggregateAliases(
  rows: Record<string, unknown>[],
  aggregates: Array<{ function: string; field: string; alias?: string }>,
  groupBy: string[] = []
): Record<string, unknown>[] {
  const renames: Array<[string, string]> = [];
  for (const agg of aggregates ?? []) {
    if (!agg?.alias) continue;
    renames.push([serverAggregateKey(agg), agg.alias]);
  }
  if (renames.length === 0) return rows;
  return rows.map(row => {
    const out: Record<string, unknown> = { ...row };
    for (const [from, to] of renames) {
      const keys = Object.keys(out).filter(k => !groupBy.includes(k));
      const key = keys.includes(from) ? from : keys.find(k => k.toLowerCase() === from.toLowerCase());
      if (key === undefined || groupBy.includes(to) || to in out) continue;
      out[to] = out[key];
      delete out[key];
    }
    return out;
  });
}
