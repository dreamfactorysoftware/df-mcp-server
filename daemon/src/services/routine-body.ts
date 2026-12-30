/** What the body of a call to `_proc` or `_func` may hold besides the parameters. */
const BODY_KEYS = new Set(['params', 'schema', 'wrapper', 'returns']);

/**
 * The body of a call to a stored procedure or function. DreamFactory reads the
 * parameters from `params`, a list of { name, value }: in this form a value can
 * be a list or an object too, which goes to the database as JSON text.
 *
 * Whoever sends such a body already, { "params": ... } alone or with `schema`,
 * `wrapper` or `returns`, has it sent as it is. No parameters: an empty body.
 */
export function routineBody(parameters?: Record<string, unknown>): Record<string, unknown> {
  const names = Object.keys(parameters ?? {});
  if (!parameters || names.length === 0) return {};
  if (names.includes('params') && names.every(name => BODY_KEYS.has(name))) return parameters;
  return {
    params: names.map(name => {
      const value = parameters[name];
      return { name, value: value !== null && typeof value === 'object' ? JSON.stringify(value) : value };
    }),
  };
}
