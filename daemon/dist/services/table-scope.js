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
/** The GET bit of df-core's Session::getServicePermissions(): the most specific kind of rule decides, rules of one kind add up. */
export function mayGet(rules, component) {
    const wanted = component.toLowerCase();
    const found = {};
    for (const rule of rules) {
        const own = rule.component.toLowerCase();
        let kind;
        if (rule.all) {
            if (own !== '*')
                continue;
            kind = 'all';
        }
        else if (own === wanted) {
            kind = 'exact';
        }
        else if (own === '*') {
            kind = 'service';
        }
        else {
            const star = own.indexOf('*');
            if (star < 0 || `${`${wanted}/`.slice(0, star)}*` !== own)
                continue;
            kind = 'part';
        }
        found[kind] = found[kind] || rule.get;
    }
    return found.exact ?? found.part ?? found.service ?? found.all ?? false;
}
/** Reads the `access` and `id` PHP adds to each entry of the service list; undefined where there are no rules. */
export function scopesFrom(services) {
    const rules = services.map(s => Array.isArray(s.access)
        ? s.access.filter((r) => r && typeof r.component === 'string')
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
const relationReadable = (r, reads) => (!r?.ref_table || reads(r.ref_table, r.ref_service_id)) && (!r?.junction_table || reads(r.junction_table, r.junction_service_id));
function scopeField(field, reads) {
    if (!field?.ref_table || reads(field.ref_table))
        return field;
    return { ...field, ref_table: null, ref_field: null };
}
function scopeConstraints(constraints, reads) {
    if (!constraints || typeof constraints !== 'object')
        return constraints;
    const readable = (c) => {
        const table = c?.referenced_table_name;
        return !table || reads(table) || (!!c.referenced_table_schema && reads(`${c.referenced_table_schema}.${table}`));
    };
    return Array.isArray(constraints)
        ? constraints.filter(readable)
        : Object.fromEntries(Object.entries(constraints).filter(([, c]) => readable(c)));
}
/** A table definition as GET _schema/{table} answers it. */
export function scopeSchema(schema, scope) {
    if (!scope || !schema || typeof schema !== 'object')
        return schema;
    const reads = scope.readsTable;
    const out = { ...schema };
    if (Array.isArray(out.field))
        out.field = out.field.map((f) => scopeField(f, reads));
    if (Array.isArray(out.related))
        out.related = out.related.filter((r) => relationReadable(r, reads));
    if (out.constraints)
        out.constraints = scopeConstraints(out.constraints, reads);
    return out;
}
/** The lists of GET _schema/{table}/_field and /_related. */
export function scopeSchemaList(data, scope) {
    if (!scope || !Array.isArray(data?.resource))
        return data;
    const reads = scope.readsTable;
    return {
        ...data,
        // Both kinds name another table in ref_table; only a relationship is about nothing else.
        resource: data.resource
            .filter((r) => !('ref_service_id' in (r ?? {})) || relationReadable(r, reads))
            .map((r) => 'ref_service_id' in (r ?? {}) ? r : scopeField(r, reads)),
    };
}
/** Records with the table definition attached (include_schema). */
export function scopeRecords(data, scope) {
    return scope && data?.meta?.schema ? { ...data, meta: { ...data.meta, schema: scopeSchema(data.meta.schema, scope) } } : data;
}
function scopePatterns(patterns, reads) {
    if (!patterns || typeof patterns !== 'object' || Array.isArray(patterns))
        return patterns;
    const out = { ...patterns };
    const keep = (kind, tables) => {
        if (!Array.isArray(out[kind]))
            return;
        out[kind] = out[kind].filter((p) => tables(p).every(t => !t || reads(t)));
        if (out[kind].length === 0)
            delete out[kind];
    };
    keep('hierarchies', p => [p?.table]);
    keep('junction_tables', p => [p?.table, p?.related_table, p?.junction]);
    return out;
}
/** The OpenAPI document of GET _spec: its table list, relationships and patterns. */
export function scopeSpec(spec, scope) {
    if (!scope || !spec || typeof spec !== 'object')
        return spec;
    const reads = table => scope.readsTable(table);
    const out = { ...spec };
    const listed = out['x-dreamfactory-resources'];
    if (Array.isArray(listed?.tables)) {
        const tables = listed.tables.filter((t) => reads(String(typeof t === 'object' ? t?.name : t)));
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
function scopeRelationships(byTable, reads) {
    return Object.fromEntries(Object.entries(byTable)
        .filter(([table]) => reads(table))
        .map(([table, list]) => [table, Array.isArray(list) ? list.filter(r => relationReadable(r, reads)) : list])
        .filter(([, list]) => !Array.isArray(list) || list.length > 0));
}
/**
 * The condensed data model. It lists exactly the tables the role reads, so a
 * table it does not list is one that is not named elsewhere in it either.
 */
export function scopeDataModel(model, scope) {
    if (!scope || !model?.tables || typeof model.tables !== 'object')
        return model;
    const listed = new Set();
    for (const [name, t] of Object.entries(model.tables)) {
        listed.add(name);
        if (t?.table)
            listed.add(String(t.table));
    }
    const reads = table => listed.has(table);
    const out = { ...model };
    out.tables = Object.fromEntries(Object.entries(model.tables).map(([name, t]) => [name, Array.isArray(t?.columns)
            ? { ...t, columns: t.columns.map((c) => {
                    if (typeof c?.fk !== 'string' || reads(c.fk.slice(0, c.fk.lastIndexOf('.'))))
                        return c;
                    const { fk: _left, ...rest } = c;
                    return rest;
                }) }
            : t]));
    const gone = new Map();
    if (model.relationships && !Array.isArray(model.relationships)) {
        out.relationships = scopeRelationships(model.relationships, reads);
        for (const [table, list] of Object.entries(model.relationships)) {
            if (Array.isArray(list))
                gone.set(table, new Set(list.filter(r => !relationReadable(r, reads)).map(r => r?.name)));
        }
    }
    if (model.patterns)
        out.patterns = scopePatterns(model.patterns, reads);
    if (model.query_templates && typeof model.query_templates === 'object') {
        out.query_templates = Object.fromEntries(Object.entries(model.query_templates).flatMap(([key, t]) => {
            const left = gone.get(t?.params?.table_name);
            if (!left?.size || typeof t.params.related !== 'string')
                return [[key, t]];
            const related = t.params.related.split(',').filter((r) => !left.has(r));
            return related.length ? [[key, { ...t, params: { ...t.params, related: related.join(',') } }]] : [];
        }));
    }
    return out;
}
