/**
 * What DreamFactory's Data Masking (df-masking) changed in a read, from the
 * X-DreamFactory-Masking-Rewrites response header: "kind:column" items joined
 * with ", ", column names percent-encoded, capped with "+N more". The header is
 * absent unless masking touched the request.
 *
 * `filter:<col>` / `having:<col>`: conditions on that column matched no rows
 * (`*`: a filter it could not check). `order:` / `group:` / `fields:`: the
 * sort, the grouping, or a function such as MAX(col) was left out.
 */
export const MASKING_REWRITES_HEADER = 'X-DreamFactory-Masking-Rewrites';
const MORE = /^\+\d+ more$/i;
/** Adds a response's header items to `into` (one set per tool call, which may read several pages). */
export function collectRewrites(header, into) {
    for (const part of (header ?? '').split(',')) {
        const item = part.trim();
        if (item)
            into.add(item);
    }
}
/** Decoded column names reported for the given kinds. */
export function rewrittenColumns(rewrites, ...kinds) {
    const out = new Set();
    for (const item of rewrites) {
        const colon = item.indexOf(':');
        if (colon < 0 || !kinds.includes(item.slice(0, colon).toLowerCase()))
            continue;
        const name = item.slice(colon + 1);
        try {
            out.add(decodeURIComponent(name));
        }
        catch {
            out.add(name);
        }
    }
    return [...out];
}
/** The sentence(s) for the agent, or undefined when masking changed nothing. */
export function maskingNote(rewrites) {
    if (rewrites.size === 0)
        return undefined;
    const filter = rewrittenColumns(rewrites, 'filter', 'having');
    const group = rewrittenColumns(rewrites, 'group');
    const order = rewrittenColumns(rewrites, 'order').filter(c => !group.includes(c));
    const fields = rewrittenColumns(rewrites, 'fields');
    const more = [...rewrites].find(i => MORE.test(i));
    const named = filter.filter(c => c !== '*');
    const parts = [];
    if (named.length)
        parts.push(`Conditions on masked columns were not applied and match no rows for this role: ${named.join(', ')}.`);
    else if (filter.length)
        parts.push('A filter Data Masking could not check was not applied and matched no rows.');
    if (filter.length)
        parts.push('The real result is unknown: do not report it as zero or none.');
    if (group.length)
        parts.push(`Grouping on masked columns was left out: ${group.join(', ')}.`);
    if (order.length)
        parts.push(`Sort on masked columns was left out: ${order.join(', ')}.`);
    if (fields.length)
        parts.push(`Functions on masked columns were left out: ${fields.join(', ')}.`);
    if (more)
        parts.push(`Data Masking changed more of this request (${more}): do not report an empty result as zero or none.`);
    return parts.join(' ') || undefined;
}
/** The tool result with the note first, where paging cannot cut it off; unchanged without one. */
export function withMaskingNote(data, rewrites) {
    const note = maskingNote(rewrites);
    if (!note)
        return data;
    return data !== null && typeof data === 'object' && !Array.isArray(data)
        ? { masking_note: note, ...data }
        : { masking_note: note, result: data };
}
