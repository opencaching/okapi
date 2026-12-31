// OKAPI regression suite.
// Read-only level: safe against any installation, including production.
// Writing level (--write): only on targets marked allowWrite: true (dev VM, test server).
//
//   node run.mjs                      # the default target from config.js
//   node run.mjs --target prod        # a named target from `targets` in config.js
//   node run.mjs --expect-revision 3b41888
//   node run.mjs --write              # also run the writing level
//
// Exit code 0 = all checks passed, 1 = at least one failed, 2 = setup error.
import * as config from './config.js';
import { OkapiClient } from './lib/client.mjs';

const args = process.argv.slice(2);
const opt = name => {
  const i = args.indexOf(`--${name}`);
  return i >= 0 ? args[i + 1] : undefined;
};

function loadTarget(name) {
  if (name) {
    const t = config.targets?.[name];
    if (!t) {
      console.error(`Unknown target '${name}'. Known: ${Object.keys(config.targets ?? {}).join(', ') || '(none)'}`);
      process.exit(2);
    }
    return t;
  }
  const { baseUrl, consumerKey, consumerSecret, accessToken, tokenSecret, allowWrite, writeLocation, writeCache } = config;
  return { baseUrl, consumerKey, consumerSecret, accessToken, tokenSecret, allowWrite, writeLocation, writeCache };
}

const targetName = opt('target');
const target = loadTarget(targetName);
const expectRevision = opt('expect-revision');
const write = args.includes('--write');
if (write && target.allowWrite !== true) {
  console.error(`--write refused: target${targetName ? ` '${targetName}'` : ''} is not marked allowWrite: true in config.js.`);
  process.exit(2);
}
const api = new OkapiClient(target);

// --- tiny test harness -------------------------------------------------------

const results = [];
const ctx = {};  // values shared between checks (installation, a cache code, the user)
const dumps = [];  // full responses printed before the results, so every run shows what it ran against

class Skip extends Error {}
const skip = reason => { throw new Skip(reason); };

// A target may lack credentials (e.g. production before you have a token): skip those levels.
const hasKey = Boolean(target.consumerKey);
const hasToken = Boolean(target.consumerKey && target.consumerSecret && target.accessToken && target.tokenSecret);
const needKey = () => { if (!hasKey) skip('target has no consumerKey'); };
const needToken = () => { if (!hasToken) skip('target has no access token'); };

function assert(cond, message) {
  if (!cond) throw new Error(message);
}

function okJson(res, what) {
  assert(res.status === 200, `${what}: HTTP ${res.status} ${res.json?.error?.developer_message ?? res.text.slice(0, 200)}`);
  assert(res.json !== null, `${what}: response is not JSON`);
  return res.json;
}

async function check(name, fn) {
  try {
    const detail = await fn();
    results.push({ name, status: 'pass', detail });
  } catch (e) {
    results.push({ name, status: e instanceof Skip ? 'skip' : 'fail', detail: e.message });
  }
}

// --- checks ------------------------------------------------------------------

// Level 0: no credentials.

await check('installation: basic fields', async () => {
  const j = okJson(await api.request('services/apisrv/installation', {}, { auth: 'none' }), 'installation');
  ctx.installation = j;
  dumps.push(['services/apisrv/installation', j]);
  assert(typeof j.site_name === 'string', 'site_name missing');
  assert(typeof j.okapi_base_url === 'string', 'okapi_base_url missing');
  // Installations older than okapi_release don't return it.
  if ('okapi_release' in j) {
    assert(/^okapi-\d{4}-\d\d-\d\d(-\d+)?$/.test(j.okapi_release), `okapi_release is '${j.okapi_release}'`);
    assert(Number.isInteger(j.okapi_version_number), `okapi_version_number is '${j.okapi_version_number}'`);
  }
  // A release reports a number; dev setups may report a string such as "1.0.0", or nothing
  // when OKAPI runs from a plain source checkout. Check the deployed version with --expect-revision.
  const flags = Object.entries(j).filter(([k]) => k.startsWith('has_')).map(([k, v]) => `${k}=${v}`).join(' ');
  return `${j.site_name}, ${j.okapi_release ?? 'no release name'}, revision ${j.okapi_git_revision ?? j.okapi_revision ?? '(none)'}; ${flags}`;
});

await check('installation: expected revision', async () => {
  if (!expectRevision) skip('no --expect-revision given');
  const rev = String(ctx.installation?.okapi_git_revision ?? '');
  assert(rev.startsWith(expectRevision), `runs ${rev || '(unknown)'}, expected ${expectRevision}`);
  return rev;
});

// OKAPI answers an unknown consumer key with 400 invalid_parameter (not 401).
function expectBadConsumer(res) {
  assert(res.status === 400, `expected HTTP 400, got ${res.status}`);
  assert(res.json?.error?.reason_stack?.includes('invalid_parameter'), 'reason_stack lacks invalid_parameter');
  assert(res.json.error.parameter === 'consumer_key', `error is about '${res.json.error.parameter}', not consumer_key`);
  return `400, ${res.json.error.reason_stack.join(' > ')}`;
}

await check('error format: missing consumer key is rejected', async () => {
  const res = await api.request('services/caches/search/all', { limit: 1 }, { auth: 'none' });
  assert(res.status === 400, `expected HTTP 400, got ${res.status}`);
  assert(res.json?.error?.reason_stack?.[0] === 'bad_request', 'reason_stack does not start with bad_request');
  assert(typeof res.json.error.developer_message === 'string', 'developer_message missing');
  return `400, ${res.json.error.reason_stack.join(' > ')}`;
});

// Level 1: consumer key.

await check('level 1: invalid consumer key is rejected', async () => {
  return expectBadConsumer(await api.request('services/caches/search/all', { limit: 1 },
    { overrides: { consumerKey: 'invalid-key-for-tests' } }));
});

await check('level 1: caches/search/all', async () => {
  needKey();
  const j = okJson(await api.request('services/caches/search/all', { limit: 5, status: 'Available' }), 'search/all');
  assert(Array.isArray(j.results), 'results is not an array');
  assert(j.results.length > 0, 'no caches found');
  ctx.cacheCode = j.results[0];
  return `${j.results.length} codes, using ${ctx.cacheCode}`;
});

// On every site: also where there are no lists (has_lists false), list_ids gives an empty result.
await check('level 1: search list_ids=0 and empty give an empty result', async () => {
  needKey();
  for (const v of ['0', '']) {
    const j = okJson(await api.request('services/caches/search/all', { list_ids: v }), `search/all list_ids=${v}`);
    assert(j.results.length === 0, `list_ids=${JSON.stringify(v)}: ${JSON.stringify(j)}`);
  }
  return 'empty, empty';
});

await check('level 1: caches/geocache', async () => {
  needKey();
  if (!ctx.cacheCode) skip('no cache code');
  const fields = 'code|name|location|type|status|owner';
  const j = okJson(await api.request('services/caches/geocache', { cache_code: ctx.cacheCode, fields }), 'geocache');
  assert(j.code === ctx.cacheCode, `code ${j.code} != ${ctx.cacheCode}`);
  assert(/^-?\d+(\.\d+)?\|-?\d+(\.\d+)?$/.test(j.location), `bad location ${j.location}`);
  assert(typeof j.owner?.uuid === 'string', 'owner.uuid missing');
  return `${j.name} (${j.type}, ${j.status})`;
});

await check('level 1: logs/logs', async () => {
  needKey();
  if (!ctx.cacheCode) skip('no cache code');
  const j = okJson(await api.request('services/logs/logs', { cache_code: ctx.cacheCode, limit: 5 }), 'logs/logs');
  assert(Array.isArray(j), 'not an array');
  for (const log of j) assert(log.uuid && log.date && log.type, 'log entry without uuid/date/type');
  return `${j.length} logs`;
});

await check('level 1: logs/entries without logs, with user_fields', async () => {
  needKey();
  // No existing log: OKAPI must not ask services/users/users for an empty list
  // of users (that ended in HTTP 500).
  const uuid = '00000000-0000-0000-0000-000000000000';
  const j = okJson(await api.request('services/logs/entries', {
    log_uuids: uuid, fields: 'uuid|user', user_fields: 'uuid|caches_found',
  }), 'logs/entries');
  assert(j[uuid] === null, `expected null for an unknown log, got ${JSON.stringify(j)}`);
  const e = okJson(await api.request('services/logs/entries', {
    log_uuids: '', fields: 'uuid|user', user_fields: 'uuid|caches_found',
  }), 'logs/entries (empty list)');
  assert(Array.isArray(e) ? e.length === 0 : Object.keys(e).length === 0, `expected no entries, got ${JSON.stringify(e)}`);
  return 'unknown log and empty list answered';
});

// Level 3: OAuth with an access token. PLAINTEXT and HMAC-SHA1 must both work
// (PLAINTEXT over HTTPS is used by clients out there; HMAC by e.g. c:geo).

await check('level 3 PLAINTEXT: users/user', async () => {
  needToken();
  const res = await api.request('services/users/user', { fields: 'uuid|username' }, { auth: 'plaintext' });
  // OKAPI allows PLAINTEXT only over HTTPS (dev installations may relax this in DEBUG mode).
  if (target.baseUrl.startsWith('http:') && res.status === 400 && /only over HTTPS/.test(res.text))
    skip('PLAINTEXT needs HTTPS; this target uses plain HTTP');
  const j = okJson(res, 'users/user');
  assert(j.uuid && j.username, 'uuid/username missing');
  ctx.user = j;
  return j.username;
});

await check('level 3 HMAC-SHA1: users/user', async () => {
  needToken();
  const j = okJson(await api.request('services/users/user', { fields: 'uuid|username' }, { auth: 'hmac' }), 'users/user');
  assert(j.uuid && j.username, 'uuid/username missing');
  if (ctx.user) assert(j.uuid === ctx.user.uuid, 'PLAINTEXT and HMAC return different users');
  // PLAINTEXT is skipped over plain HTTP (OKAPI not in DEBUG mode), so the user is recorded here too.
  ctx.user = j;
  return j.username;
});

await check('level 3 HMAC-SHA1: parameters needing encoding', async () => {
  needToken();
  if (!ctx.cacheCode) skip('no cache code');
  // '|' and the comma must be percent-encoded identically on both sides of the signature.
  const j = okJson(await api.request('services/caches/geocaches',
    { cache_codes: ctx.cacheCode, fields: 'code|name|is_found' }, { auth: 'hmac' }), 'geocaches');
  assert(j[ctx.cacheCode]?.code === ctx.cacheCode, 'cache missing in result');
  return `is_found=${j[ctx.cacheCode].is_found}`;
});

await check('level 3 HMAC-SHA1: wrong secret is rejected', async () => {
  needToken();
  const res = await api.request('services/users/user', { fields: 'uuid' },
    { auth: 'hmac', overrides: { consumerSecret: 'wrong-secret-for-tests' } });
  assert(res.status === 401, `expected HTTP 401, got ${res.status}`);
  return '401';
});

await check('level 3: logs/capabilities', async () => {
  needToken();
  if (!ctx.cacheCode) skip('no cache code');
  const j = okJson(await api.request('services/logs/capabilities', { cache_code: ctx.cacheCode }, { auth: 'hmac' }), 'logs/capabilities');
  dumps.push([`services/logs/capabilities (cache_code=${ctx.cacheCode})`, j]);
  assert(Array.isArray(j.submittable_logtypes), 'submittable_logtypes missing');
  return `submittable: ${j.submittable_logtypes.join(', ')}`;
});

// Whether an installation has a method: services/apiref/method answers 400 for unknown ones.
const hasMethod = async name =>
  (await api.request('services/apiref/method', { name }, { auth: 'none' })).status === 200;
ctx.hasUserCoords = await hasMethod('services/caches/save_user_coords');

await check('level 3: user coordinates field', async () => {
  needToken();
  if (!ctx.hasUserCoords) skip('installation has no services/caches/save_user_coords');
  if (!ctx.cacheCode) skip('no cache code');
  const j = okJson(await api.request('services/caches/geocache',
    { cache_code: ctx.cacheCode, fields: 'code|user_coords' }, { auth: 'hmac' }), 'geocache user_coords');
  assert('user_coords' in j, 'user_coords missing');
  return `user_coords=${j.user_coords}`;
});

await check('level 3: draftlogs/query (has_draft_logs)', async () => {
  needToken();
  if (!ctx.installation?.has_draft_logs) skip('installation has no has_draft_logs');
  const j = okJson(await api.request('services/draftlogs/query', {}, { auth: 'hmac' }), 'draftlogs/query');
  assert(Array.isArray(j), 'not an array');
  for (const d of j) assert(d.draft_id && d.cache_code && d.type && typeof d.needs_maintenance2 === 'boolean', 'draft without draft_id/cache_code/type/needs_maintenance2');
  return `${j.length} drafts`;
});

await check('level 3: own unpublished caches (status=Unpublished)', async () => {
  needToken();
  const search = auth => api.request('services/caches/search/all', { status: 'Unpublished', limit: '500' }, { auth });
  const r = await search('hmac');
  if (r.status === 400) skip('installation does not know status=Unpublished');
  const j = okJson(r, 'search/all status=Unpublished');
  if (j.results.length) {
    const c = okJson(await api.request('services/caches/geocaches',
      { cache_codes: j.results.join('|'), fields: 'status|owner' }, { auth: 'hmac' }), 'geocaches of own unpublished');
    for (const [code, x] of Object.entries(c)) {
      assert(x && x.status === 'Unpublished' && x.owner.uuid === ctx.user?.uuid, `${code}: ${JSON.stringify(x)}`);
    }
  }
  const anon = await search('key');
  assert(anon.status === 400, `status=Unpublished without a token: HTTP ${anon.status}, expected 400`);
  return `${j.results.length} own unpublished caches, all 'Unpublished' and owned by the test user; refused without a token`;
});

// --- writing level (--write) ------------------------------------------------
// Works on its own test cache, created first and archived last, so it touches no one
// else's data. Everything it creates is removed again, except the archived test cache.
// Installations without cache editing (has_cache_editing false, e.g. OCPL) use the target's writeCache instead: an
// existing cache, which is never updated or archived; only per-user data is written.

if (write) {
  const stamp = new Date().toISOString().replace(/[-:]/g, '').slice(0, 15);
  // Shifted a little per run: create refuses a second active cache at the same coordinates.
  const [lat, lon] = (target.writeLocation ?? '52.327366|9.543').split('|')
    .map((v, i) => (Number(v) + (i ? (Date.now() % 997) * 1e-6 : 0)).toFixed(6));
  const w = {};  // state of the writing level
  const post = async (path, params, what) =>
    okJson(await api.request(path, params, { auth: 'hmac', method: 'POST' }), what);
  const read = async fields =>
    okJson(await api.request('services/caches/geocache', { cache_code: w.code, fields }, { auth: 'hmac' }), 'geocache');
  const needCache = () => { needToken(); if (!w.code) skip('no test cache'); };

  await check('write: caches/create', async () => {
    needToken();
    if (!ctx.installation?.has_cache_editing) {
      if (target.writeCache) { w.code = target.writeCache; w.foreign = true; }
      skip(`installation has no has_cache_editing${w.foreign ? `; using writeCache ${w.code}` : ''}`);
    }
    const params = {
      cache_name: `okapi-test ${stamp}`, cache_type: 'Traditional', latitude: lat, longitude: lon,
      difficulty: '1.5', terrain: '1.5', size2: 'micro', country: 'DE',
      short_description: 'Created by the OKAPI test suite; archived again at the end of the run.',
      description: 'Plain text <b>not bold</b>\nsecond line', hint2: 'under the <stone>',
      alt_wpts: JSON.stringify([
        { location: `${lat}|${lon}`, type: 'parking', description: 'parking' },
        { location: `${lat}|${lon}`, type: 'poi', description: 'viewpoint' },
        { location: `${lat}|${lon}`, type: 'stage', description: 'stage 1' },
        { location: `${lat}|${lon}`, type: 'final', description: 'final, public on purpose' },
      ]),
    };
    const j = await post('services/caches/create', params, 'caches/create');
    assert(j.cache_code, `no cache_code: ${JSON.stringify(j)}`);
    w.code = j.cache_code;
    assert(j.url?.endsWith(`viewcache.php?wp=${w.code}`), `url is ${j.url}`);
    const c = await read('code|name|status|owner|size2|description|hint2|alt_wpts');
    assert(c.owner.uuid === ctx.user?.uuid, 'test cache is not owned by the test user');
    assert(c.size2 === 'micro', `size2 is ${c.size2}`);
    assert(!c.description.includes('<b>'), `plain-text description not escaped: ${c.description}`);
    assert(c.hint2 === 'under the <stone>', `hint2 is ${JSON.stringify(c.hint2)}`);
    assert(c.alt_wpts.map(x => x.type).join() === 'parking,poi,stage,final', `alt_wpts are ${c.alt_wpts.map(x => x.type)}`);
    // Refused as on the website; none of these creates a cache. day() is a UTC date: only
    // from day(2) on it is in the future for a server in any time zone.
    const day = n => new Date(Date.now() + n * 86400e3).toISOString().slice(0, 10);
    for (const [what, extra] of [
      ['difficulty 1.3', { difficulty: '1.3' }],
      ['same coordinates as an active cache', {}],
      ['hidden after publishing', { date_hidden: day(2), latitude: '52.4' }],
      ['an unknown cache type', { cache_type: 'Bonus', latitude: '52.4' }],
      ['an unknown waypoint type', { latitude: '52.4', alt_wpts: JSON.stringify([{ location: '52.4|9.5', type: 'treasure' }]) }],
      ['publish=later without a date', { publish: 'later', latitude: '52.4' }],
      ['unknown publish choice', { publish: 'soon', latitude: '52.4' }],
    ]) {
      const r = await api.request('services/caches/create', { ...params, ...extra }, { auth: 'hmac', method: 'POST' });
      assert(r.status === 400, `${what}: HTTP ${r.status}, expected 400`);
    }
    return `${w.code} (${c.status}), description escaped, 4 waypoints; 7 rules refused`;
  });

  // Listings sent unpublished, to be finished on the website: any cache type.
  // Unpublished caches can't be archived, so each run leaves these behind (the next
  // check publishes and archives the first one).
  await check('write: caches/create, not published (Traditional, Multi, Quiz)', async () => {
    needToken();
    if (!ctx.installation?.has_cache_editing) skip('installation has no has_cache_editing');
    const codes = [];
    const unpublished = (type, i, extra = {}) => ({
      cache_name: `okapi-test ${stamp} ${type} unpublished`, cache_type: type,
      latitude: lat, longitude: (Number(lon) + 0.001 * (i + 1)).toFixed(6),
      difficulty: '3', terrain: '1.5', size2: 'small', country: 'DE', publish: 'notnow',
      description: 'Finished on the website.', ...extra,
    });
    const clientId = `okapi-test-${stamp}`.replace(/[^A-Za-z0-9._:-]/g, '-');
    for (const [i, type] of ['Traditional', 'Multi', 'Quiz'].entries()) {
      const j = await post('services/caches/create', unpublished(type, i, i === 0 ? { client_id: clientId } : {}),
        `caches/create ${type}`);
      assert(j.cache_code, `${type}: no cache_code: ${JSON.stringify(j)}`);
      // only the owner sees it
      const anon = await api.request('services/caches/geocache', { cache_code: j.cache_code, fields: 'code' }, { auth: 'key' });
      assert(anon.status === 400, `${type}: unpublished cache visible without the owner's token (HTTP ${anon.status})`);
      const u = okJson(await api.request('services/caches/update', { cache_code: j.cache_code, terrain: '2' },
        { auth: 'hmac', method: 'POST' }), `caches/update unpublished ${type}`);
      assert(u.changed.join() === 'terrain', `${type}: changed is ${u.changed}`);
      const own = okJson(await api.request('services/caches/geocache',
        { cache_code: j.cache_code, fields: 'code|status|terrain|owner' }, { auth: 'hmac' }), `geocache unpublished ${type} as owner`);
      assert(own.status === 'Unpublished', `${type}: owner sees status '${own.status}'`);
      assert(Number(own.terrain) === 2 && own.owner.uuid === ctx.user?.uuid, `${type}: owner reads ${JSON.stringify(own)}`);
      codes.push(j.cache_code);
    }
    w.unpublished = codes;
    // client_id: a repetition names the first cache; two at once make one cache; a bad id is refused
    const again = await post('services/caches/create', unpublished('Traditional', 0, { client_id: clientId }), 'caches/create repeated');
    assert(again.cache_code === codes[0], `repeated client_id made ${again.cache_code}, expected ${codes[0]}`);
    const pair = await Promise.all([0, 1].map(() => post('services/caches/create',
      unpublished('Traditional', 3, { client_id: `${clientId}-pair` }), 'caches/create at once')));
    assert(pair[0].cache_code === pair[1].cache_code, `two at once made ${pair[0].cache_code} and ${pair[1].cache_code}`);
    const badId = await api.request('services/caches/create', unpublished('Traditional', 4, { client_id: 'not ok' }),
      { auth: 'hmac', method: 'POST' });
    assert(badId.status === 400, `client_id with a space: HTTP ${badId.status}, expected 400`);
    // a status log would publish it past the website's rules: refused
    const st = okJson(await api.request('services/logs/submit', { cache_code: codes[0], logtype: 'Ready to search', comment: '' },
      { auth: 'hmac', method: 'POST' }), 'logs/submit status log on an unpublished cache');
    assert(st.success === false, `status log accepted: ${JSON.stringify(st)}`);
    // search lists them only when asked for (status=Unpublished), and only to the owner
    const search = (status, auth = 'hmac') => api.request('services/caches/search/all',
      { owner_uuid: ctx.user.uuid, status, limit: '500' }, { auth });
    const plain = okJson(await search('Available|Temporarily unavailable|Archived'), 'search/all without Unpublished');
    assert(!codes.some(c => plain.results.includes(c)), 'unpublished cache listed without status=Unpublished');
    const own = okJson(await search('Unpublished'), 'search/all status=Unpublished');
    assert(codes.every(c => own.results.includes(c)), `status=Unpublished misses some of ${codes}: ${own.results}`);
    const mixed = okJson(await search('Available|Unpublished'), 'search/all status=Available|Unpublished');
    assert(codes.every(c => mixed.results.includes(c)), 'Available|Unpublished misses the unpublished caches');
    const anonSearch = await search('Unpublished', 'key');
    assert(anonSearch.status === 400, `status=Unpublished without a token: HTTP ${anonSearch.status}, expected 400`);
    const others = okJson(await api.request('services/caches/search/all', { owner_uuid: '-' + ctx.user.uuid, status: 'Unpublished', limit: '500' },
      { auth: 'hmac' }), 'search/all status=Unpublished, other owners');
    assert(others.results.length === 0, `status=Unpublished returns caches of other users: ${others.results}`);
    return `${codes.join(', ')}; only the owner reads them (status Unpublished), client_id repeated + two at once give one cache, bad id refused, update works, status log refused, searchable with status=Unpublished by the owner only`;
  });

  await check('write: caches/update publish', async () => {
    needToken();
    if (!ctx.installation?.has_cache_editing) skip('installation has no has_cache_editing');
    if (!w.unpublished) skip('no unpublished test cache');
    const code = w.unpublished[0];
    const publish = (params, cacheCode = code) => api.request('services/caches/update', { cache_code: cacheCode, publish: 'now', ...params },
      { auth: 'hmac', method: 'POST' });
    const day = n => new Date(Date.now() + n * 86400e3).toISOString().slice(0, 10);
    // later: stays unpublished, with the time the website publishes it
    const status = async () => okJson(await api.request('services/caches/geocache', { cache_code: code, fields: 'status' },
      { auth: 'hmac' }), 'geocache status').status;
    const later = okJson(await publish({ publish: 'later', activate_on: day(7), activate_hour: '9' }), 'caches/update publish=later');
    assert(later.changed.join() === 'publish' && await status() === 'Unpublished', `later: ${JSON.stringify(later)}`);
    const same = okJson(await publish({ publish: 'later', activate_on: day(7), activate_hour: '9' }), 'caches/update publish=later again');
    assert(same.changed.length === 0, `the same time again changed ${same.changed}`);
    // notnow: the time is removed again
    const notnow = okJson(await publish({ publish: 'notnow' }), 'caches/update publish=notnow');
    assert(notnow.changed.join() === 'publish' && await status() === 'Unpublished', `notnow: ${JSON.stringify(notnow)}`);
    for (const [what, extra] of [
      ['unknown publish choice', { publish: 'soon' }],
      ['publish=later without a date', { publish: 'later' }],
    ]) {
      const r = await publish(extra);
      assert(r.status === 400, `${what}: HTTP ${r.status}, expected 400`);
    }
    // the website's date rule: a cache hidden in the future can't be published now
    // (day(2): day() is a UTC date, the server may be a day ahead)
    const future = await post('services/caches/create', {
      cache_name: `okapi-test ${stamp} hidden in the future`, cache_type: 'Traditional',
      latitude: lat, longitude: (Number(lon) + 0.006).toFixed(6), date_hidden: day(2),
      difficulty: '1', terrain: '1', size2: 'small', country: 'DE', publish: 'notnow',
    }, 'caches/create hidden in the future');
    const early = await publish({}, future.cache_code);
    assert(early.status === 400 && /hidden before publish/.test(early.text), `hidden in the future, published now: HTTP ${early.status}`);
    // now, together with a listing change: available to everyone
    const now = okJson(await publish({ hint2: 'published with this hint' }), 'caches/update publish=now');
    assert(now.changed.join() === 'hint2,publish', `now: ${JSON.stringify(now)}`);
    const anon = okJson(await api.request('services/caches/geocache', { cache_code: code, fields: 'code|status' }, { auth: 'key' }),
      'geocache published, anonymous');
    assert(anon.status === 'Available', `anonymous reads status '${anon.status}'`);
    // published: now changes nothing, the other choices are refused
    const again = okJson(await publish({}), 'caches/update publish=now on a published cache');
    assert(again.changed.length === 0, `now again changed ${again.changed}`);
    const back = await publish({ publish: 'notnow' });
    assert(back.status === 400 && /already published/.test(back.text), `published, then notnow: HTTP ${back.status}`);
    // tidy up: the published test cache is archived. OCDE records one status change
    // per cache and second (cache_status_modified), so not in the same second.
    await new Promise(r => setTimeout(r, 1100));
    const arch = okJson(await api.request('services/caches/archive', { cache_code: code, comment: '' },
      { auth: 'hmac', method: 'POST' }), 'caches/archive');
    assert(arch.success, `archive: ${JSON.stringify(arch)}`);
    return `${code}: later (twice: no change), notnow, now with a hint (Available to everyone), now again (no change), archived; refused: 2 bad parameters, hidden in the future (${future.cache_code}), notnow when published`;
  });

  await check('write: caches/update', async () => {
    needCache();
    if (w.foreign) skip('writeCache is not the test user\'s cache');
    const name = `okapi-test ${stamp} (updated)`;
    const update = params => api.request('services/caches/update', { cache_code: w.code, ...params }, { auth: 'hmac', method: 'POST' });
    const before = await read('alt_wpts');
    const u = okJson(await update({ cache_name: name, difficulty: '2.5', terrain: '1.5', hint2: '',
      description: 'New <plain> text\nline 2', remove_alt_wpts: before.alt_wpts[0].name }), 'caches/update');
    assert(u.changed.join() === 'cache_name,difficulty,description,hint2,alt_wpts', `changed is ${u.changed}`);
    assert((await read('description')).description.includes('New &lt;plain&gt; text'), 'description not replaced as plain text');
    const c = await read('name|difficulty|terrain|hint2|alt_wpts');
    assert(c.name === name, `name is '${c.name}'`);
    assert(Number(c.difficulty) === 2.5, `difficulty is ${c.difficulty}`);
    assert(c.hint2 === '', `hint2 not removed: ${JSON.stringify(c.hint2)}`);
    assert(c.alt_wpts.map(x => x.type).join() === 'poi,stage,final', `alt_wpts after removal: ${c.alt_wpts.map(x => x.type)}`);
    const pw = okJson(await update({ passwd: 'okapitest' }), 'caches/update passwd');
    assert(pw.changed.join() === 'passwd' && (await read('req_passwd')).req_passwd === true, `passwd not set: ${pw.changed}`);
    const nopw = okJson(await update({ passwd: '' }), 'caches/update passwd clear');
    assert(nopw.changed.join() === 'passwd' && (await read('req_passwd')).req_passwd === false, `passwd not removed: ${nopw.changed}`);
    const again = okJson(await update({ cache_name: name, difficulty: '2.5' }), 'caches/update');
    assert(again.changed.length === 0, `unchanged values changed ${again.changed}`);
    for (const [what, params] of [['empty latitude', { latitude: '', longitude: '' }], ['latitude alone', { latitude: '52.3' }],
      ['unknown waypoint', { remove_alt_wpts: `${w.code}-9` }], ['status', { status: 'Archived' }]]) {
      const r = await update(params);
      assert(r.status === 400, `${what}: HTTP ${r.status}, expected 400`);
    }
    return 'name, difficulty, hint, a waypoint and the log password changed; unchanged values left alone; bad values refused';
  });

  await check('write: save_user_coords set and remove', async () => {
    needCache();
    if (!ctx.hasUserCoords) skip('installation has no services/caches/save_user_coords');
    const [lat, lon] = (await read('location')).location.split('|');
    const coords = `${(Number(lat) + 0.001).toFixed(6)}|${(Number(lon) + 0.001).toFixed(6)}`;
    const same = (a, b) => a.split('|').every((v, i) => Math.abs(Number(v) - Number(b.split('|')[i])) < 1e-6);
    const saved = (await post('services/caches/save_user_coords', { cache_code: w.code, new_value: coords }, 'set')).saved_value;
    assert(saved && same(saved, coords), `saved_value is ${saved}, expected ${coords}`);
    const both = await read('user_coords|alt_wpts');  // both fields at once share one lookup
    const set = both.user_coords;
    const wpt = both.alt_wpts.find(x => x.type === 'user-coords');
    assert(wpt && same(wpt.location, coords), `user-coords waypoint is ${wpt?.location}, expected ${coords}`);
    assert(set && same(set, coords), `user_coords is ${set}, expected ${coords}`);
    const cleared = (await post('services/caches/save_user_coords', { cache_code: w.code, new_value: '' }, 'remove')).saved_value;
    assert(cleared === null, `saved_value is ${cleared} after removal`);
    const removed = (await read('user_coords')).user_coords;
    assert(removed === null, `user_coords is ${removed} after removal`);
    return `${coords}, then removed`;
  });

  await check('write: save_personal_notes set and clear', async () => {
    needCache();
    const note = `okapi-test note ${stamp} äöü`;
    await post('services/caches/save_personal_notes', { cache_code: w.code, new_value: note }, 'set');
    const set = (await read('my_notes')).my_notes;
    assert(set === note, `my_notes is ${JSON.stringify(set)}`);
    await post('services/caches/save_personal_notes', { cache_code: w.code, new_value: '', old_value: note }, 'clear');
    const cleared = (await read('my_notes')).my_notes;
    assert(cleared === null || cleared === '', `my_notes is ${JSON.stringify(cleared)} after clearing`);
    return 'set, then cleared';
  });

  await check('write: caches/edit passwd set and clear', async () => {
    needCache();
    const c = await read('owner|req_passwd');
    const edit = async passwd => okJson(await api.request('services/caches/edit',
      { cache_code: w.code, passwd }, { auth: 'hmac', method: 'POST' }), 'caches/edit');
    if (c.owner.uuid !== ctx.user?.uuid) {
      // Only owners reach the password code; others must get a clean refusal.
      const r = await api.request('services/caches/edit', { cache_code: w.code, passwd: 'x' }, { auth: 'hmac', method: 'POST' });
      assert(r.status === 400, `not the owner: HTTP ${r.status}, expected 400`);
      skip(`writeCache ${w.code} is not the test user's cache; refusal checked`);
    }
    assert(c.req_passwd === false, `${w.code} already has a log password`);
    try {
      const set = await edit('okapitest');
      assert(set.success === true, `set failed: ${JSON.stringify(set.messages)}`);
      assert((await read('req_passwd')).req_passwd === true, 'req_passwd not true after setting it');
      const long = await edit('x'.repeat(ctx.installation?.geocache_passwd_max_length + 1));
      assert(long.success === false && long.messages?.passwd, 'a too long password was not refused');
    } finally {
      const clear = await edit('');
      assert(clear.success === true, `clear failed: ${JSON.stringify(clear.messages)}`);
    }
    assert((await read('req_passwd')).req_passwd === false, 'req_passwd not false after clearing it');
    return 'set, too long refused, cleared';
  });

  await check('write: lists create/query/edit/mark/add/remove/delete, search list_ids', async () => {
    needCache();
    if (!ctx.installation?.has_lists) skip('installation has no has_lists');
    const name = `okapi-test ${stamp}`;
    const iso = /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/;
    const raw = async (path, params) => api.request(path, params, { auth: 'hmac', method: 'POST' });
    const query = async () => okJson(await api.request('services/lists/query', { owner_uuid: ctx.user.uuid }, { auth: 'hmac' }), 'lists/query');
    const created = await post('services/lists/create', { name, description: 'a <b>b</b>\nc', description_format: 'plaintext' }, 'lists/create');
    assert(created.success === true && Array.isArray(created.messages) && created.messages.length === 0, `create: ${JSON.stringify(created)}`);
    const list = created.list;
    assert(list.id && list.name === name && list.status === 'private' && list.is_watched === false && list.watchers === 0, `create: ${JSON.stringify(list)}`);
    assert(iso.test(list.date_created) && iso.test(list.last_modified) && list.last_added === null, `create dates: ${list.date_created} ${list.last_modified} ${list.last_added}`);
    assert(list.owner?.uuid === ctx.user.uuid && list.owner?.username && /cachelist\.php\?id=\d+$/.test(list.url), `create owner/url: ${JSON.stringify(list.owner)} ${list.url}`);
    // plain text is stored escaped, the description is returned as the stored HTML
    assert(list.description === 'a &lt;b&gt;b&lt;/b&gt;<br />\nc', `description ${JSON.stringify(list.description)}`);
    try {
      // what the user can fix: success false with a message per parameter
      const dup = await post('services/lists/create', { name }, 'create (duplicate name)');
      assert(dup.success === false && dup.messages?.name && dup.list === null, `duplicate name: ${JSON.stringify(dup)}`);
      const short = await post('services/lists/create', { name: 'short', status: 'public' }, 'create (short public name)');
      if (short.list) await post('services/lists/delete', { list_id: short.list.id }, 'cleanup');
      assert(short.success === false && short.messages?.name, `public list with a 5-character name: ${JSON.stringify(short)}`);
      const toPublic = await post('services/lists/edit', { list_id: list.id, status: 'public' }, 'edit (public, name ok)');
      assert(toPublic.success === true && toPublic.list.status === 'public', `edit to public: ${JSON.stringify(toPublic)}`);
      await post('services/lists/edit', { list_id: list.id, status: 'private' }, 'edit (back to private)');
      // invalid requests: HTTP 400
      for (const [params, why] of [
        [{}, 'no name parameter'],
        [{ name: `${name} n`, status: '2' }, 'status 2 (words only)'],
        [{ name: `${name} n`, description: 'x' }, 'description without description_format'],
        [{ name: `${name} n`, status: 'public', password: 'abc123' }, 'password on a public list'],
      ]) {
        const r = await raw('services/lists/create', params);
        if (r.status === 200) { const j = JSON.parse(r.text); if (j.list) await post('services/lists/delete', { list_id: j.list.id }, 'cleanup'); }
        assert(r.status === 400, `${why}: HTTP ${r.status}, expected 400`);
      }
      const badMark = await raw('services/lists/mark', { list_id: list.id, watched: '1' });
      assert(badMark.status === 400, `watched=1: HTTP ${badMark.status}, expected 400 (true/false only)`);
      // HTML description, purified
      const html = await post('services/lists/edit', { list_id: list.id, description: '<p><b>bold</b> text</p><script>x</script>', description_format: 'html' }, 'edit (html description)');
      assert(html.success === true && html.list.description.includes('<b>bold</b>') && !html.list.description.includes('<script'), `html description: ${JSON.stringify(html.list.description)}`);
      // watching
      await post('services/lists/mark', { list_id: list.id, watched: 'true' }, 'mark watched');
      let mine = (await query()).find(l => l.id === list.id);
      assert(mine?.is_watched === true && mine.watchers === 1, `after mark: ${JSON.stringify(mine)}`);
      // caches
      const added = await post('services/lists/add_caches', { list_id: list.id, cache_codes: `${w.code}|${w.code}|OCZZZZZZ` }, 'add_caches');
      assert(added.added_count === 1 && JSON.stringify(added.not_added) === JSON.stringify([{ cache_code: 'OCZZZZZZ', reason: 'not_found' }]), `add_caches: ${JSON.stringify(added)}`);
      const again = await post('services/lists/add_caches', { list_id: list.id, cache_codes: w.code }, 'add_caches again');
      assert(again.added_count === 0 && again.not_added?.[0]?.reason === 'already_on_list', `add_caches again: ${JSON.stringify(again)}`);
      mine = (await query()).find(l => l.id === list.id);
      assert(mine.caches_count === 1 && iso.test(mine.last_added), `query entry: ${JSON.stringify(mine)}`);
      // the caches of a list come from the search
      const found = okJson(await api.request('services/caches/search/all',
        { list_ids: `${list.id}|999999999`, status: 'Available|Temporarily unavailable|Archived' }, { auth: 'hmac' }), 'search/all list_ids');
      assert(JSON.stringify(found.results) === JSON.stringify([w.code]), `search list_ids: ${JSON.stringify(found)}`);
      const anon = okJson(await api.request('services/caches/search/all',
        { list_ids: String(list.id), status: 'Available|Temporarily unavailable|Archived' }, { auth: 'key' }), 'search/all list_ids without token');
      assert(anon.results.length === 0, `a private list's caches without a token: ${JSON.stringify(anon)}`);
      // owner_uuid: own only, for now
      const other = await api.request('services/lists/query', { owner_uuid: '00000000-0000-0000-0000-000000000000' }, { auth: 'hmac' });
      assert(other.status === 400, `query with another owner_uuid: HTTP ${other.status}, expected 400`);
      const noOwner = await api.request('services/lists/query', {}, { auth: 'hmac' });
      assert(noOwner.status === 400, `query without owner_uuid: HTTP ${noOwner.status}, expected 400`);
      const edited = await post('services/lists/edit', { list_id: list.id, description: '', description_format: 'plaintext', password: 'pw' }, 'edit');
      assert(edited.success && edited.list.description === '' && edited.list.password === 'pw' && edited.list.name === name, `edit: ${JSON.stringify(edited)}`);
      await post('services/lists/mark', { list_id: list.id, watched: 'false' }, 'mark not watched');
      const removed = await post('services/lists/remove_caches', { list_id: list.id, cache_codes: `${w.code}|OCZZZZZZ` }, 'remove_caches');
      assert(removed.removed_count === 1 && JSON.stringify(removed.not_removed) === JSON.stringify([{ cache_code: 'OCZZZZZZ', reason: 'not_found' }]), `remove_caches: ${JSON.stringify(removed)}`);
      const removedAgain = await post('services/lists/remove_caches', { list_id: list.id, cache_codes: w.code }, 'remove_caches again');
      assert(removedAgain.removed_count === 0 && removedAgain.not_removed?.[0]?.reason === 'not_on_list', `remove_caches again: ${JSON.stringify(removedAgain)}`);
    } finally {
      await post('services/lists/delete', { list_id: list.id }, 'lists/delete');
    }
    const gone = await query();
    assert(!gone.some(l => l.id === list.id), 'deleted list still in query');
    const gone2 = await raw('services/lists/edit', { list_id: String(list.id), name });
    assert(gone2.status === 400, `edit of a deleted list: HTTP ${gone2.status}, expected 400`);
    return 'name rules as success=false, 400s, status words, plaintext/html description, mark, owner_uuid, ISO dates, owner/url, search list_ids, not_added/not_removed, delete';
  });

  // A user's own list can be paged to its end; for everyone else a public list ends at 500 like any search.
  await check('write: a list of more than 500 caches, paged through the search', async () => {
    if (!ctx.installation?.has_lists) skip('installation has no has_lists');
    const status = 'Available|Temporarily unavailable|Archived';
    const search = (params, auth) => api.request('services/caches/search/all', { status, ...params }, { auth });
    const codes = new Set();
    for (const order_by of ['code', '-code'])
      for (const c of okJson(await search({ order_by, limit: '500' }, 'hmac'), 'search/all').results) codes.add(c);
    if (codes.size <= 500) skip(`only ${codes.size} caches here, more than 500 needed`);
    const created = await post('services/lists/create', { name: `okapi-test long ${stamp}`, status: 'public' }, 'lists/create');
    const list_ids = String(created.list.id);
    try {
      const all = [...codes].slice(0, 700);
      for (let i = 0; i < all.length; i += 500) {
        const r = await post('services/lists/add_caches', { list_id: list_ids, cache_codes: all.slice(i, i + 500).join('|') }, 'add_caches');
        assert(r.not_added.length === 0, `not added: ${JSON.stringify(r.not_added.slice(0, 3))}`);
      }
      const want = [...all].sort().join();
      // 'name' has equal values, so its pages need a second order; no order_by at all is the most common request
      for (const [params, limit] of [[{}, 500], [{}, 150], [{ order_by: 'name' }, 150]]) {
        const got = [];
        for (let more = true; more;) {
          const page = okJson(await search({ list_ids, limit: String(limit), offset: String(got.length), ...params }, 'hmac'), `offset ${got.length}`);
          assert(page.results.length === limit || !page.more, `offset ${got.length}: ${page.results.length} results, more=${page.more}`);
          got.push(...page.results);
          more = page.more && page.results.length > 0;
        }
        assert([...got].sort().join() === want, `limit ${limit} ${JSON.stringify(params)}: ${got.length} codes, ${new Set(got).size} different, expected ${all.length}`);
      }
      const tooMany = await search({ list_ids, limit: '501' }, 'hmac');
      assert(tooMany.status === 400, `limit=501: HTTP ${tooMany.status}, expected 400`);
      const first = okJson(await search({ list_ids, limit: '500' }, 'key'), 'public list without a token');
      assert(first.results.length === 500 && first.more === true, `public list without a token: ${first.results.length}, more=${first.more}`);
      const beyond = await search({ list_ids, limit: '100', offset: '500' }, 'key');
      assert(beyond.status === 400, `public list without a token, offset 500: HTTP ${beyond.status}, expected 400`);
      return `${all.length} caches in pages of 500 and 150, none twice, none missing; without a token the end is 500`;
    } finally {
      await post('services/lists/delete', { list_id: list_ids }, 'lists/delete');
    }
  });

  // longer than the 255 characters field_note.text had on older opencaching.de installations
  const LONG_NOTE = 'Lange Notiz aus dem Feld.\n' + 'Viel Text, der nicht verloren gehen darf. '.repeat(14);

  await check('write: draftlogs/upload_fieldnotes (hybrid file)', async () => {
    needCache();
    if (!ctx.installation?.has_draft_logs) skip('installation has no has_draft_logs');
    // One hybrid file as c:geo/Garmin write it: UTF-16LE, GC log type names, records of other platforms included.
    const records = [
      ['GC12345', 'Found it', 'TFTC', false],
      [w.code, 'Found it', 'Grüße, Straße ß', true],
      [w.code, 'Write note', "Zeile 1\nZeile 2 mit 'Zitat' <3", true],
      [w.code, 'Needs Maintenance', 'Logbuch voll', true],
      [w.code, 'Write note', LONG_NOTE, true],
      ['OP1234', 'Found it', 'Dzięki', false],
    ];
    const content = records.map(([code, type, text], i) => `${code},2024-05-01T10:2${i}:00Z,${type},"${text}"`).join('\n') + '\n';
    const j = await post('services/draftlogs/upload_fieldnotes',
      { field_notes: Buffer.from(content, 'utf16le').toString('base64') }, 'upload_fieldnotes');
    const expected = records.filter(r => r[3]).length;
    assert(j.success === true, `success is ${j.success}`);
    assert(j.total_records === records.length, `total_records ${j.total_records}, expected ${records.length}`);
    assert(j.processed_records === expected, `processed_records ${j.processed_records}, expected ${expected}`);
    assert(Array.isArray(j.draft_ids) && j.draft_ids.length === expected, `draft_ids ${JSON.stringify(j.draft_ids)}`);
    w.draftIds = j.draft_ids;
    return `${j.processed_records} of ${j.total_records} records became drafts ${j.draft_ids.join(', ')}`;
  });

  await check('write: draftlogs/query and delete', async () => {
    needCache();
    if (!w.draftIds) skip('no drafts uploaded');
    const q = async () => okJson(await api.request('services/draftlogs/query', { cache_code: w.code }, { auth: 'hmac' }), 'draftlogs/query');
    const drafts = await q();
    assert(drafts.length === w.draftIds.length, `query returns ${drafts.length} drafts, expected ${w.draftIds.length}`);
    const got = drafts.map(d => `${d.type}${d.needs_maintenance2 ? '+NM' : ''}`).join(', ');
    assert(got === "Found it, Comment, Comment+NM, Comment", `types are ${got}`);
    assert(drafts[1].comment === "Zeile 1<br />\nZeile 2 mit 'Zitat' &lt;3", `comment is ${JSON.stringify(drafts[1].comment)}`);
    // the long note is whole where the column takes it, else shortened to exactly 255 characters of its start
    const longHtml = LONG_NOTE.replace('\n', '<br />\n'), long = drafts[3].comment;
    const whole = long === longHtml;
    assert(whole || ([...long].length === 255 && longHtml.startsWith(long)), `long note: ${[...long].length} chars, ${JSON.stringify(long.slice(0, 60))}…`);
    const del = await post('services/draftlogs/delete', { draft_ids: [...w.draftIds, '999999999'].join('|') }, 'draftlogs/delete');
    assert(del.success === true, 'success is not true');
    assert([...del.deleted_draft_ids].sort().join() === [...w.draftIds].sort().join(), `deleted ${JSON.stringify(del.deleted_draft_ids)}`);
    assert(del.not_found_draft_ids.join() === '999999999', `not_found ${JSON.stringify(del.not_found_draft_ids)}`);
    assert((await q()).length === 0, 'drafts still there after delete');
    const bad = await api.request('services/draftlogs/delete', { draft_ids: 'abc' }, { auth: 'hmac', method: 'POST' });
    assert(bad.status === 400, `invalid draft_ids: HTTP ${bad.status}, expected 400`);
    return `${got}; long note ${whole ? 'whole' : 'shortened to 255'}; deleted, unknown ID reported, invalid ID rejected`;
  });

  await check('write: logs/submit, edit, delete', async () => {
    needCache();
    const res = await api.request('services/logs/submit',
      { cache_code: w.code, logtype: 'Comment', comment: `okapi-test log ${stamp}` }, { auth: 'hmac', method: 'POST' });
    // OKAPI running without the website (some dev setups) lacks the website's OcHTMLPurifier.
    if (/OcHTMLPurifier/.test(res.text)) skip('OKAPI runs without the website (OcHTMLPurifier missing)');
    const j = okJson(res, 'logs/submit');
    assert(j.success === true && j.log_uuids?.length, `submit failed: ${j.message ?? JSON.stringify(j)}`);
    const uuid = j.log_uuids[0];
    try {
      const e = await post('services/logs/edit',
        { log_uuid: uuid, comment: `okapi-test log ${stamp} (edited)`, comment_format: 'plaintext' }, 'logs/edit');
      assert(e.success === true, `edit failed: ${e.message ?? JSON.stringify(e)}`);
    } finally {
      const d = await post('services/logs/delete', { log_uuid: uuid }, 'logs/delete');
      assert(d.success === true, `delete failed: ${d.message ?? JSON.stringify(d)}`);
    }
    return `log ${uuid} submitted, edited, deleted`;
  });

  await check('write: logs/images add and delete', async () => {
    needCache();
    const res = await api.request('services/logs/submit',
      { cache_code: w.code, logtype: 'Comment', comment: `okapi-test image log ${stamp}`, comment_format: 'plaintext' }, { auth: 'hmac', method: 'POST' });
    if (/OcHTMLPurifier/.test(res.text)) skip('OKAPI runs without the website (OcHTMLPurifier missing)');
    const j = okJson(res, 'logs/submit');
    assert(j.success === true && j.log_uuids?.length, `submit failed: ${j.message ?? JSON.stringify(j)}`);
    const uuid = j.log_uuids[0];
    let deleted = false;
    try {
      // A 16x16 PNG.
      const image = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAUElEQVR4nJXCERaFAABE0becWcQsLAiCD0EQBEEQfAiCoAW2hnfPJUNVMlYlU1Xyq0rmqmSpStaqZKtK9qrkqErOquRflVxVyV2VPFXJW/UDj4L6AdKjvyUAAAAASUVORK5CYII=';
      const ar = await api.request('services/logs/images/add',
        { log_uuid: uuid, image, caption: `okapi-test image ${stamp}`, is_spoiler: 'false' }, { auth: 'hmac', method: 'POST' });
      const a = okJson(ar, 'logs/images/add');
      assert(a.success === true && a.image_uuid, `add failed: ${a.message ?? JSON.stringify(a)}`);
      const d = await post('services/logs/images/delete', { image_uuid: a.image_uuid }, 'logs/images/delete');
      assert(d.success === true, `image delete failed: ${JSON.stringify(d)}`);
      const imgs = okJson(await api.request('services/logs/entry', { log_uuid: uuid, fields: 'images' }, { auth: 'hmac' }), 'logs/entry').images;
      assert(Array.isArray(imgs) && imgs.length === 0, `log still has ${imgs?.length} image(s)`);
      // logs/delete also deletes the images of a log: add one more and delete the log with it.
      const b = await post('services/logs/images/add',
        { log_uuid: uuid, image, caption: `okapi-test image ${stamp} (2)`, is_spoiler: 'false' }, 'logs/images/add');
      assert(b.success === true, `second add failed: ${b.message ?? JSON.stringify(b)}`);
      const del = await post('services/logs/delete', { log_uuid: uuid }, 'logs/delete');
      assert(del.success === true, `log delete failed: ${del.message ?? JSON.stringify(del)}`);
      deleted = true;
    } finally {
      if (!deleted) await api.request('services/logs/delete', { log_uuid: uuid }, { auth: 'hmac', method: 'POST' });
    }
    return `log ${uuid}: image added and deleted, log with an image deleted`;
  });

  // Status changes are status logs (services/logs/submit), so they need a full website.
  // OCDE records each status change in cache_status_modified, keyed by cache and second,
  // so two changes of one cache within the same second collide: wait a little before each.
  const status = async (method, expected) => {
    await new Promise(r => setTimeout(r, 1100));
    const res = await api.request(`services/caches/${method}`,
      { cache_code: w.code, comment: `okapi-test ${method}` }, { auth: 'hmac', method: 'POST' });
    if (/OcHTMLPurifier/.test(res.text)) skip('OKAPI runs without the website (OcHTMLPurifier missing)');
    const j = okJson(res, `caches/${method}`);
    assert(j.success === true && j.log_uuid, `${method} failed: ${j.message ?? JSON.stringify(j)}`);
    const c = await read('status');
    assert(c.status === expected, `after ${method} status is ${c.status}`);
  };

  await check('write: caches/disable refused on a cache of someone else', async () => {
    needToken();
    const code = w.foreign ? w.code : ctx.cacheCode;
    const c = okJson(await api.request('services/caches/geocache', { cache_code: code, fields: 'owner|status' }, { auth: 'hmac' }), 'geocache');
    if (c.owner.uuid === ctx.user?.uuid) skip(`${code} is the test user's own cache`);
    const j = okJson(await api.request('services/caches/disable', { cache_code: code }, { auth: 'hmac', method: 'POST' }), 'caches/disable');
    assert(j.success === false, `disable was not refused: ${JSON.stringify(j)}`);
    const after = okJson(await api.request('services/caches/geocache', { cache_code: code, fields: 'status' }, { auth: 'hmac' }), 'geocache');
    assert(after.status === c.status, `status changed to ${after.status}`);
    return `${code}: "${j.message}"`;
  });

  await check('write: status change to the current status refused', async () => {
    needCache();
    if (w.foreign) skip('writeCache is not the test user\'s cache');
    const before = (await read('status')).status;
    const method = before === 'Available' ? 'enable' : 'disable';
    const j = okJson(await api.request(`services/caches/${method}`, { cache_code: w.code }, { auth: 'hmac', method: 'POST' }), `caches/${method}`);
    assert(j.success === false && !j.log_uuid, `${method} on a cache that is ${before} was not refused: ${JSON.stringify(j)}`);
    assert((await read('status')).status === before, 'status changed');
    return `${method} on ${before}: "${j.message}"`;
  });

  await check('write: caches/disable and enable', async () => {
    needCache();
    if (w.foreign) skip('writeCache is not the test user\'s cache');
    await status('disable', 'Temporarily unavailable');
    await status('enable', 'Available');
    return 'disabled and enabled again, with status logs';
  });

  // Always last: archive the test cache, even if checks above failed.
  await check('write: caches/archive (the test cache)', async () => {
    needCache();
    if (w.foreign) skip('writeCache is not the test user\'s cache');
    await status('archive', 'Archived');
    return `${w.code} archived`;
  });
}

// --- report ------------------------------------------------------------------

const mark = { pass: '✓', fail: '✗', skip: '–' };
console.log(`OKAPI read-only suite: ${target.baseUrl}${targetName ? ` (target ${targetName})` : ''}\n`);
for (const [title, data] of dumps) console.log(`${title}:\n${JSON.stringify(data, null, 2)}\n`);
for (const r of results) console.log(`${mark[r.status]} ${r.name}${r.detail ? `: ${r.detail}` : ''}`);
const count = s => results.filter(r => r.status === s).length;
console.log(`\n${count('pass')} passed, ${count('fail')} failed, ${count('skip')} skipped`);
process.exit(count('fail') ? 1 : 0);
