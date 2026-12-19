import { AsyncLocalStorage } from 'node:async_hooks';
const store = new AsyncLocalStorage();
const VALID = /^[A-Za-z0-9._-]{8,64}$/;
const VALID_HOP = /^[A-Za-z0-9._-]{1,128}$/;
export function runWithTrace(traceId, fn) {
    return runWithContext({ traceId }, fn);
}
/** Run fn with the trace id, hop and base URL of the inbound request (invalid values are dropped). */
export function runWithContext(ctx, fn) {
    const traceId = ctx.traceId && VALID.test(ctx.traceId) ? ctx.traceId : undefined;
    if (!traceId) {
        // A hop is only meaningful together with the trace id it was minted for.
        return fn();
    }
    const hop = ctx.hop && VALID_HOP.test(ctx.hop) ? ctx.hop : undefined;
    const baseUrl = ctx.baseUrl && ctx.baseUrl.length <= 2048 ? ctx.baseUrl : undefined;
    return store.run({ traceId, hop, baseUrl }, fn);
}
export function currentTraceId() {
    return store.getStore()?.traceId;
}
export function currentTraceContext() {
    return store.getStore() ?? {};
}
