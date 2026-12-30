/**
 * What the caller's role may read in one database, and the schema answers cut
 * to it.
 *
 * A tool answer should hand a model only what it can go on to use, so
 * references to tables outside the role are left out here: relationships,
 * foreign key targets, constraints, patterns and the query templates built on
 * them.
 *
 * PHP sends the role's rules with the service list (AvailableServices), so
 * this costs no request. No rules = an administrator, who reads everything:
 * the answers are then returned as they came.
 */

/** One access rule of the role for a service. `all`: the rule is for every service. */
export type AccessRule = { component: string; get: boolean; all?: boolean };

export type TableScope = {
  /** GET on a component of the service, e.g. `_spec`. */
  mayGet: (component: string) => boolean;
  /** Whether the role reads a table; with a service id, a table of that service. */
  readsTable: (table: string, serviceId?: unknown) => boolean;
};

/** The GET bit of df-core's Session::getServicePermissions(): the most specific kind of rule decides, rules of one kind add up. */
export function mayGet(rules: AccessRule[], component: string): boolean {
  const wanted = component.toLowerCase();
  const found: { exact?: boolean; part?: boolean; service?: boolean; all?: boolean } = {};
  for (const rule of rules) {
    const own = rule.component.toLowerCase();
    let kind: keyof typeof found;
    if (rule.all) {
      if (own !== '*') continue;
      kind = 'all';
    } else if (own === wanted) {
      kind = 'exact';
    } else if (own === '*') {
      kind = 'service';
    } else {
      const star = own.indexOf('*');
      if (star < 0 || `${`${wanted}/`.slice(0, star)}*` !== own) continue;
      kind = 'part';
    }
    found[kind] = found[kind] || rule.get;
  }
  return found.exact ?? found.part ?? found.service ?? found.all ?? false;
}

/** Reads the `access` and `id` PHP adds to each entry of the service list; undefined where there are no rules. */
export function scopesFrom(services: Array<{ id?: unknown; access?: unknown }>): Array<TableScope | undefined> {
  const rules = services.map(s => Array.isArray(s.access)
    ? s.access.filter((r: any) => r && typeof r.component === 'string') as AccessRule[]
    : undefined);
  const byId = new Map(services.map((s, i) => [String(s.id), rules[i]]));
  return rules.map((own, i) => own && {
    mayGet: component => mayGet(own, component),
    readsTable: (table, serviceId) => {
      const known = serviceId === undefined || serviceId === null || String(serviceId) === String(services[i].id);
      const there = known ? own : byId.get(String(serviceId));
      return there !== undefined && (mayGet(there, `_table/${table}`) || mayGet(there, `_schema/${table}`));
    },
  });
}

type Reads = (table: string, serviceId?: unknown) => boolean;

const relationReadable = (r: any, reads: Reads): boolean =>
  (!r?.ref_table || reads(r.ref_table, r.ref_service_id)) && (!r?.junction_table || reads(r.junction_table, r.junction_service_id));

function scopeField(field: any, reads: Reads): any {
  if (!field?.ref_table || reads(field.ref_table)) return field;
  return { ...field, ref_table: null, ref_field: null };
}

function scopeConstraints(constraints: any, reads: Reads): any {
  if (!constraints || typeof constraints !== 'object') return constraints;
  const readable = (c: any) => {
    const table = c?.referenced_table_name;
    return !table || reads(table) || (!!c.referenced_table_schema && reads(`${c.referenced_table_schema}.${table}`));
  };
  return Array.isArray(constraints)
    ? constraints.filter(readable)
    : Object.fromEntries(Object.entries(constraints).filter(([, c]) => readable(c)));
}

/** A table definition as GET _schema/{table} answers it. */
export function scopeSchema(schema: any, scope?: TableScope): any {
  if (!scope || !schema || typeof schema !== 'object') return schema;
  const reads = scope.readsTable;
  const out = { ...schema };
  if (Array.isArray(out.field)) out.field = out.field.map((f: any) => scopeField(f, reads));
  if (Array.isArray(out.related)) out.related = out.related.filter((r: any) => relationReadable(r, reads));
  if (out.constraints) out.constraints = scopeConstraints(out.constraints, reads);
  return out;
}

/** The lists of GET _schema/{table}/_field and /_related. */
export function scopeSchemaList(data: any, scope?: TableScope): any {
  if (!scope || !Array.isArray(data?.resource)) return data;
  const reads = scope.readsTable;
  return {
    ...data,
    // Both kinds name another table in ref_table; only a relationship is about nothing else.
    resource: data.resource
      .filter((r: any) => !('ref_service_id' in (r ?? {})) || relationReadable(r, reads))
      .map((r: any) => 'ref_service_id' in (r ?? {}) ? r : scopeField(r, reads)),
  };
}

/** Records with the table definition attached (include_schema). */
export function scopeRecords(data: any, scope?: TableScope): any {
  return scope && data?.meta?.schema ? { ...data, meta: { ...data.meta, schema: scopeSchema(data.meta.schema, scope) } } : data;
}

function scopePatterns(patterns: any, reads: Reads): any {
  if (!patterns || typeof patterns !== 'object' || Array.isArray(patterns)) return patterns;
  const out = { ...patterns };
  const keep = (kind: string, tables: (p: any) => string[]) => {
    if (!Array.isArray(out[kind])) return;
    out[kind] = out[kind].filter((p: any) => tables(p).every(t => !t || reads(t)));
    if (out[kind].length === 0) delete out[kind];
  };
  keep('hierarchies', p => [p?.table]);
  keep('junction_tables', p => [p?.table, p?.related_table, p?.junction]);
  return out;
}

/** The OpenAPI document of GET _spec: its table list, relationships and patterns. */
export function scopeSpec(spec: any, scope?: TableScope): any {
  if (!scope || !spec || typeof spec !== 'object') return spec;
  const reads: Reads = table => scope.readsTable(table);
  const out = { ...spec };
  const listed = out['x-dreamfactory-resources'];
  if (Array.isArray(listed?.tables)) {
    const tables = listed.tables.filter((t: any) => reads(String(typeof t === 'object' ? t?.name : t)));
    out['x-dreamfactory-resources'] = { ...listed, tables, ...('count' in listed ? { count: tables.length } : {}) };
  }
  const relations = out['x-dreamfactory-relationships'];
  if (relations && typeof relations === 'object') {
    out['x-dreamfactory-relationships'] = {
      ...relations,
      ...(relations.tables ? { tables: scopeRelationships(relations.tables, reads) } : {}),
      ...(relations.patterns ? { patterns: scopePatterns(relations.patterns, reads) } : {}),
    };
  }
  return out;
}

function scopeRelationships(byTable: Record<string, any>, reads: Reads): Record<string, any> {
  return Object.fromEntries(Object.entries(byTable)
    .filter(([table]) => reads(table))
    .map(([table, list]) => [table, Array.isArray(list) ? list.filter(r => relationReadable(r, reads)) : list])
    .filter(([, list]) => !Array.isArray(list) || list.length > 0));
}

/**
 * The condensed data model. It lists exactly the tables the role reads, so a
 * table it does not list is one that is not named elsewhere in it either.
 */
export function scopeDataModel(model: any, scope?: TableScope): any {
  if (!scope || !model?.tables || typeof model.tables !== 'object') return model;
  const listed = new Set<string>();
  for (const [name, t] of Object.entries<any>(model.tables)) {
    listed.add(name);
    if (t?.table) listed.add(String(t.table));
  }
  const reads: Reads = table => listed.has(table);

  const out = { ...model };
  out.tables = Object.fromEntries(Object.entries<any>(model.tables).map(([name, t]) => [name, Array.isArray(t?.columns)
    ? { ...t, columns: t.columns.map((c: any) => {
        if (typeof c?.fk !== 'string' || reads(c.fk.slice(0, c.fk.lastIndexOf('.')))) return c;
        const { fk: _left, ...rest } = c;
        return rest;
      }) }
    : t]));

  const gone = new Map<string, Set<string>>();
  if (model.relationships && !Array.isArray(model.relationships)) {
    out.relationships = scopeRelationships(model.relationships, reads);
    for (const [table, list] of Object.entries<any>(model.relationships)) {
      if (Array.isArray(list)) gone.set(table, new Set(list.filter(r => !relationReadable(r, reads)).map(r => r?.name)));
    }
  }
  if (model.patterns) out.patterns = scopePatterns(model.patterns, reads);
  if (model.query_templates && typeof model.query_templates === 'object') {
    out.query_templates = Object.fromEntries(Object.entries<any>(model.query_templates).flatMap(([key, t]) => {
      const left = gone.get(t?.params?.table_name);
      if (!left?.size || typeof t.params.related !== 'string') return [[key, t]];
      const related = t.params.related.split(',').filter((r: string) => !left.has(r));
      return related.length ? [[key, { ...t, params: { ...t.params, related: related.join(',') } }]] : [];
    }));
  }
  return out;
}
