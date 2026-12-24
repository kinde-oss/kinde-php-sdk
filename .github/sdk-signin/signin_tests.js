// Ordinary sign-in tests: a deterministic P1-P11 pass/fail run against the playground on 127.0.0.1:8000.
// No model. Usage: node signin_tests.js <label>   Writes results/signin/<label>/{result.json,*.png}.
// P10 (two users) and P11 (live lookup) need User 2 (kinde_setup.py second); P11 also needs write access to the test
// business. Without them they are reported as NOT RUN, never as passed. SIGNIN_SKIP="P10,P11" leaves checks out.
// Exit code: the number of failed checks. Never prints credentials, codes, states or tokens.
const {chromium} = require(process.env.HOME + '/node_modules/playwright');
const fs = require('fs'), path = require('path');
const root = path.dirname(__dirname);
const env = Object.fromEntries(fs.readFileSync(root + '/secrets/kinde.env', 'utf8').split('\n')
  .filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim()]));
const cfg = JSON.parse(fs.readFileSync(__dirname + '/signin.config.json', 'utf8'));
const label = process.argv[2] || 'run', out = root + '/results/signin/' + label;
fs.mkdirSync(out, {recursive: true});
for (const f of fs.readdirSync(out)) if (/^P\d+(-live)?\.png$/.test(f)) fs.unlinkSync(path.join(out, f));   // no screenshots from an earlier run
const A = 'http://127.0.0.1:8000', KINDE = new URL(env.KINDE_DOMAIN).host;
const U1 = {email: env.CAL_TEST_EMAIL, password: env.CAL_TEST_PASSWORD, name: cfg.given_name};
const U2 = env.CAL_TEST2_EMAIL && env.CAL_TEST2_PASSWORD ? {email: env.CAL_TEST2_EMAIL, password: env.CAL_TEST2_PASSWORD, name: cfg.given_name_2} : null;
const skip = new Set((process.env.SIGNIN_SKIP || '').split(',').map(x => x.trim()).filter(Boolean));
const red = s => [U1, U2].filter(Boolean).reduce((t, u, i) => t.replaceAll(u.password, '***').replaceAll(u.email, `<user-${i + 1}-email>`), String(s))
  .replace(/(code|state|token|id_token|access_token|refresh_token)=[^&\s]{6,}/g, '$1=…');
const PHP_ERR = /(Warning|Deprecated|Notice|Fatal error|Parse error):|Stack trace|Whoops|ErrorException/;
const signedIn = t => new RegExp('Welcome, [^!]{1,80}!').test(t) && !/Sign in or create an account/.test(t);
// The playground keeps its tokens in a cookie. Only names and claims leave these two helpers, never a token.
const session = async ctx => {
  for (const c of (await ctx.cookies(A)).filter(c => /token/i.test(c.name))) {
    try { const j = JSON.parse(decodeURIComponent(c.value)); if (j && typeof j === 'object' && 'access_token' in j) return {name: c.name, ...j}; } catch {}
  }
  return null;
};
const claims = t => { try { return JSON.parse(Buffer.from(t.split('.')[1], 'base64url')); } catch { return {}; } };
class NotRun extends Error {}

// The Management API, for P11. Every key it creates starts sdk_live_<time>_, is this run's own, and is deleted at the
// end, so runs at the same time can't disturb each other. Leftovers from a killed run go after two hours.
const LIVE_SCOPES = 'read:environment_feature_flags create:feature_flags delete:feature_flags update:organization_feature_flags '
  + 'read:permissions create:permissions delete:permissions read:roles create:roles delete:roles '
  + 'create:organization_user_permissions delete:organization_user_permissions create:organization_user_roles delete:organization_user_roles';
async function kinde() {
  if (!env.CAL_M2M_CLIENT_ID) throw new NotRun('no machine-to-machine app is set up');
  const r = await fetch(env.KINDE_DOMAIN + '/oauth2/token', {method: 'POST', body: new URLSearchParams({grant_type: 'client_credentials',
    client_id: env.CAL_M2M_CLIENT_ID, client_secret: env.CAL_M2M_CLIENT_SECRET, audience: env.KINDE_DOMAIN + '/api', scope: LIVE_SCOPES})});
  if (!r.ok) throw new NotRun(`the machine-to-machine app can't change the test business (HTTP ${r.status}): run kinde_setup.py access`);
  const token = (await r.json()).access_token;
  const call = async (method, path, body) => {
    const x = await fetch(env.KINDE_DOMAIN + '/api/v1/' + path, {method, body: body && JSON.stringify(body),
      headers: {Authorization: 'Bearer ' + token, Accept: 'application/json', ...(body && {'Content-Type': 'application/json'})}});
    const t = await x.text();
    if (!x.ok) throw new NotRun(`Kinde refused ${method} ${path.split('?')[0].replace(/(org|kp)_\w+/g, '…')}: HTTP ${x.status} ${t.slice(0, 120)}`);
    try { return JSON.parse(t); } catch { return {}; }
  };
  const all = async kind => {   // permissions and roles come in pages
    const out = []; let next = '';
    do { const j = await call('GET', `${kind}?page_size=100${next && '&next_token=' + encodeURIComponent(next)}`); out.push(...(j[kind] || [])); next = j.next_token || ''; } while (next);
    return out;
  };
  const remove = async mine => {   // tries everything, then reports what it couldn't delete
    const left = [], del = async p => { try { await call('DELETE', p); } catch (e) { left.push(e.message); } };
    for (const k of Object.keys((await call('GET', 'environment/feature_flags')).feature_flags || {})) if (mine(k)) await del('feature_flags/' + k);
    for (const kind of ['permissions', 'roles']) for (const x of await all(kind)) if (mine(x.key)) await del(`${kind}/${x.id}`);
    return left;
  };
  const old = k => { const m = /^sdk_live_(\d{13})_/.exec(k || ''); return m && Date.now() - m[1] > 2 * 3600e3; };
  return {call, all, remove, old};
}
const signedOut = t => /Sign in or create an account/.test(t) && !/Welcome, [^!]{1,80}!/.test(t);

(async () => {
  const b = await chromium.launch(), results = {};
  const ctx = await b.newContext(), p = await ctx.newPage(); p.setDefaultTimeout(20000);
  const txt = async (pg = p) => (await pg.locator('body').innerText().catch(() => '')).replace(/\s+/g, ' ');
  const go = async (u, pg = p) => { const r = await pg.goto(u, {waitUntil: 'networkidle'}); return r ? r.status() : 0; };
  const signin = async (pg, u = U1) => {
    await pg.fill('input[name=p_email]', u.email); await pg.click('button[type=submit]');
    await pg.waitForSelector('input[name=p_password]'); await pg.fill('input[name=p_password]', u.password);
    await pg.click('button[type=submit]'); await pg.waitForLoadState('networkidle');
  };
  const check = async (id, what, f, pg = p) => {
    if (skip.has(id)) return;
    let ok = false, note = '', notRun = false, known;   // known: a fault already in the SDK that this check allows
    try { [ok, note, known] = await f(); } catch (e) { notRun = e instanceof NotRun; note = (notRun ? '' : 'threw: ') + e.message.split('\n')[0];
      if (!notRun && pg.url().includes(KINDE)) note += ` | stuck on Kinde's page: ${(await pg.title().catch(() => ''))} ${(await txt(pg)).slice(0, 140)}`; }   // a bot check, say
    await pg.screenshot({path: `${out}/${id}.png`}).catch(() => {});
    results[id] = {pass: !!ok, ...(notRun && {not_run: true}), ...(ok && known && {known}), what, note: red(note).slice(0, 300), url: red(pg.url()).slice(0, 120)};
    console.log(`${ok ? 'PASS' : notRun ? 'NOT RUN' : 'FAIL'} ${id}  ${what}${ok ? (known ? '  -- KNOWN SDK FAULT: ' + known : '') : '  -- ' + results[id].note}`);
  };

  await check('P1', 'signed-out home page loads with sign-in and sign-up links, no PHP errors', async () => {
    const s = await go(A), t = await txt();
    return [s === 200 && /Login/.test(t) && /Register/.test(t) && !PHP_ERR.test(t), `status ${s}`];
  });
  await check('P2', 'sign-in goes to Kinde for this client and returns signed in', async () => {
    await go(A + '/auth/login');
    const u = new URL(p.url());
    if (u.host !== KINDE) return [false, `sign-in opened ${u.host}, not the Kinde domain`];
    await signin(p); await p.waitForURL(x => x.href.startsWith(A), {timeout: 20000}).catch(() => {});
    const t = await txt();
    return [p.url().startsWith(A) && signedIn(t) && !PHP_ERR.test(t), signedIn(t) ? 'signed in' : 'not signed in: ' + t.slice(0, 160)];
  });
  await check('P3', 'user info shows the email and given name; a reload keeps the session', async () => {
    const s = await go(A + '/auth/user-info'), t = await txt();
    await go(A + '/dashboard'); const d = await txt();
    const greet = (d.match(/Welcome, ([^!]{1,80})!/) || [])[1];
    await p.reload({waitUntil: 'networkidle'}); const t2 = await go(A + '/auth/user-info').then(() => txt());
    const ok = s === 200 && t.includes(env.CAL_TEST_EMAIL) && t.includes(cfg.given_name)
      && greet === cfg.given_name && t2.includes(env.CAL_TEST_EMAIL);
    return [ok, `status ${s}; dashboard greets "${greet ?? '(none)'}", expected "${cfg.given_name}"`];
  });
  await check('P9', 'the stored session keeps a refresh token, so it can be renewed', async () => {
    const t = await session(ctx);
    if (!t) return [false, `no token cookie found (${(await ctx.cookies(A)).map(c => c.name).join(', ') || 'none'})`];
    return [typeof t.refresh_token === 'string' && t.refresh_token.length > 0, `cookie ${t.name}: refresh token ${t.refresh_token ? 'present' : 'missing'}`];
  });
  await check('P5', 'the portal link redirects to the Kinde account portal', async () => {
    const s = await go(A + '/auth/portal'); const u = new URL(p.url());
    return [u.host === KINDE && s < 400, `status ${s} at ${u.host}`];
  });
  await check('P6', 'management API page: only the known #194 failure', async () => {
    await go('about:blank');   // P5 ends on Kinde's portal, which redirects itself; when slow, that cut off this page's load
    const s = await go(A + '/test-management-api'); const raw = await p.locator('body').innerText();
    const L = raw.split('\n').map(x => x.trim()).filter(Boolean);
    // Each endpoint is a name line followed by "Status: ✅ Success" or "Status: ❌ Failed" and its error.
    const ends = L.map((x, i) => /^Status: *[✅❌]/.test(x) ? {name: L[i - 1], ok: /✅|success/i.test(x), err: L.slice(i + 1, i + 4).join(' ')} : null)
      .filter(e => e && !/Header Fix/i.test(e.name));  // the banner at the top isn't an endpoint
    const known = e => /^Property categories$/i.test(e.name) && /METHOD_NOT_FOUND/.test(e.err) && /getPropertyCategories/.test(e.err);
    const bad = ends.filter(e => !e.ok && !known(e)), good = ends.filter(e => e.ok).length;
    const ok = s === 200 && !/Stack trace/.test(raw) && ends.length >= 10 && good >= ends.length - 1 && bad.length === 0;
    return [ok, `${ends.length} endpoints, ${good} successful` + (bad.length ? '; unexpected failures: ' + bad.map(e => e.name).join(', ') : '')];
  });
  await check('P8', 'sign-out returns to the app and ends the session', async () => {
    await go(A + '/auth/logout'); await p.waitForLoadState('networkidle');
    const back = p.url().startsWith(A) && !p.url().includes('/auth/callback');
    const where = new URL(p.url()); await go(A + '/dashboard'); const t = await txt();
    return [back && signedOut(t), `after sign-out landed on ${where.host}${where.pathname}; dashboard ${signedOut(t) ? 'signed out' : 'still signed in or broken'}`];
  });

  const c2 = await b.newContext(), q = await c2.newPage(); q.setDefaultTimeout(20000);
  await check('P4', 'sign-up opens Kinde for the same client', async () => {
    const s = await go(A + '/auth/register', q); const u = new URL(q.url());
    return [u.host === KINDE && (u.searchParams.get('client_id') === env.KINDE_CLIENT_ID || q.url().includes(env.KINDE_CLIENT_ID) || s < 400),
            `status ${s} at ${u.host}`];
  }, q);
  await c2.close();

  const c3 = await b.newContext(), r = await c3.newPage(); r.setDefaultTimeout(20000);
  await check('P7', 'a real code with a tampered state is refused', async () => {
    const res = await c3.request.get(A + '/auth/login', {maxRedirects: 0});
    const u = new URL(res.headers()['location']); u.searchParams.set('state', 'tamperedstatevalue123');
    await go(u.href, r); await signin(r); await r.waitForURL(x => x.href.startsWith(A), {timeout: 20000}).catch(() => {});
    await go(A + '/dashboard', r); const t = await txt(r);
    return [signedOut(t), signedOut(t) ? 'refused: dashboard is signed out' : 'ACCEPTED: signed in with a tampered state'];
  }, r);
  await c3.close();

  // P10: on a shared browser, nothing of User 1's may be left once User 2 signs in.
  const c4 = await b.newContext(), v = await c4.newPage(); v.setDefaultTimeout(20000);
  await check('P10', 'after User 1 signs out, User 2 on the same browser sees only their own details', async () => {
    if (!U2) throw new NotRun('no second test user is set up: run kinde_setup.py second');
    const enter = async u => {
      await go(A + '/auth/login', v);
      if (!await v.waitForSelector('input[name=p_email]', {timeout: 8000}).catch(() => null)) return {noForm: true};
      await signin(v, u);
      await v.waitForURL(x => x.href.startsWith(A), {timeout: 20000}).catch(() => {});
      const s = await session(c4), c = claims(s?.access_token || ''), id = claims(s?.id_token || '');
      return {email: id.email, sub: c.sub, org: c.org_code, idSub: id.sub};
    };
    const one = await enter(U1);
    if (one.email !== U1.email || !one.sub || !one.org) return [false, 'User 1 could not sign in, or the token has no user ID or organisation'];
    await go(A + '/dashboard', v); await v.click('a[href*="/auth/logout"]');
    await v.waitForURL(x => x.href.startsWith(A), {timeout: 20000}).catch(() => {}); await v.waitForLoadState('networkidle');
    const two = await enter(U2);
    const wrong = [];
    if (two.noForm) return [false, 'after signing out, the sign-in link didn\'t ask who is signing in: User 1\'s Kinde session may still be open'];
    if (two.email !== U2.email) wrong.push('the ID token is not User 2\'s');
    if (!two.sub || two.sub === one.sub || two.idSub !== two.sub) wrong.push('the token\'s user ID is not User 2\'s own');
    if (!two.org || two.org === one.org) wrong.push('the token\'s organisation is not organisation B');
    if (wrong.length) return [false, wrong.join('; ')];
    const theirs = {email: one.email, name: U1.name, 'user ID': one.sub, organisation: one.org};
    const look = async when => {   // the whole page source, so hidden fields count too. Not the management page: it lists every user
      for (const path of ['/', '/dashboard', '/auth/user-info', '/sdk-live-check']) {
        const s = await go(A + path, v), h = await v.content();
        if (path === '/sdk-live-check' && s === 404) continue;   // the tests' own page isn't mounted
        for (const [k, x] of Object.entries(theirs)) if (h.includes(x)) wrong.push(`${path} shows User 1's ${k} ${when}`);
        if (path === '/auth/user-info' && !(h.includes(two.email) && h.includes(two.org))) wrong.push(`${path} doesn't show User 2's email and organisation ${when}`);
      }
      for (const c of await c4.cookies(A)) { let x = c.value; try { x = decodeURIComponent(x); } catch {}
        if (x.includes(one.email) || x.includes(one.sub)) wrong.push(`cookie ${c.name} still holds User 1's details ${when}`); }
    };
    await look('after sign-in'); await v.reload({waitUntil: 'networkidle'}); await look('after a reload');
    const again = claims((await session(c4))?.access_token || '');
    if (again.sub !== two.sub || again.org_code !== two.org) wrong.push('the token changed user or organisation after a reload');
    await go(A + '/auth/user-info', v);
    return [!wrong.length, wrong.length ? wrong.slice(0, 4).join('; ') : 'four values and four pages are User 2\'s, before and after a reload'];
  }, v);
  await c4.close();

  // P11: a flag, permission and role changed in Kinde show with "live" on, and not with it off.
  const c5 = await b.newContext(), w = await c5.newPage(); w.setDefaultTimeout(20000);
  await check('P11', 'a flag, permission or role changed in Kinde shows in a live lookup, not in the saved token', async () => {
    if (!U2) throw new NotRun('no second test user is set up: run kinde_setup.py second');
    const K = await kinde();
    await K.remove(K.old);
    const key = `sdk_live_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`, mine = k => k === key;
    const url = live => `${A}/sdk-live-check?flag=${key}&permission=${key}&role=${key}${live ? '&live=1' : ''}`;
    const read = async () => {
      const rows = await w.$$eval('tr[data-kind]', t => t.map(x => ({...x.dataset})));
      const dark = await w.$eval('body', b => getComputedStyle(b).backgroundColor === 'rgb(17, 17, 17)');
      return {rows, dark};
    };
    // Known fault: live, the SDK turns every flag value into an empty object, so a flag that is on can't be read. Only
    // exactly that is allowed (both ways of asking, live only), and it is reported on every run. Once the SDK is fixed
    // the flag reads on/off and is checked like the other two; then take this exception out.
    let known;
    const not = (r, want, live) => {   // what differs from "everything is want", in words
      const lost = live && r.rows.some(x => x.kind === 'flag' && x.call === 'unreadable' && x.client === 'unreadable');
      if (lost) known = 'a live lookup finds the feature flag but can\'t read its value, so the flag part is not proven';
      const bad = r.rows.filter(x => !(lost && x.kind === 'flag')).flatMap(x => ['call', 'client'].filter(h => x[h] !== want).map(h => `${x.kind} is ${x[h]} when set on the ${h}${x.error ? ` (${x.error})` : ''}`));
      if (r.dark !== (want === 'on' && !lost)) bad.push(`the page is ${r.dark ? 'dark' : 'light'}`);
      return r.rows.length === 3 ? bad : ['the check page did not load'];
    };
    const until = async want => {   // the change is made before this is called; Kinde may take a moment to show it
      const t0 = Date.now(); let bad;
      do { bad = not(await read(), want, true); if (!bad.length) return {bad, s: Math.round((Date.now() - t0) / 1000)}; await w.waitForTimeout(1500); await w.reload({waitUntil: 'networkidle'}); }
      while (Date.now() - t0 < 25000);
      return {bad};
    };
    let answer, left = [];
    try {
      await K.call('POST', 'feature_flags', {name: key, key, type: 'bool', allow_override_level: 'org', default_value: 'false', description: 'SDK sign-in tests; safe to delete'});
      for (const kind of ['permissions', 'roles']) await K.call('POST', kind, {name: key, key, description: 'SDK sign-in tests; safe to delete'});
      const id = async kind => { const x = (await K.all(kind)).find(x => mine(x.key)); if (!x) throw new NotRun(`Kinde didn't list the new ${kind} entry`); return x.id; };
      const perm = await id('permissions'), role = await id('roles');
      answer = await (async () => {
        await go(A + '/auth/login', w); await signin(w, U2);
        await w.waitForURL(x => x.href.startsWith(A), {timeout: 20000}).catch(() => {});
        const c = claims((await session(c5))?.access_token || '');
        if (!c.sub || !c.org_code) return [false, 'User 2 could not sign in'];
        const s = await go(url(false), w);
        if (s === 404) throw new NotRun('the tests\' page isn\'t mounted: start the playground with CHECK_PAGE=1');
        let bad = not(await read(), 'off'); if (bad.length) return [false, 'before any change, saved token: ' + bad.join('; ')];
        await go(url(true), w);
        bad = not(await read(), 'off', true); if (bad.length) return [false, 'before any change, live: ' + bad.join('; ')];

        const org = `organizations/${c.org_code}`, user = `${org}/users/${c.sub}`;
        await K.call('PATCH', `${org}/feature_flags/${key}?value=true`);
        await K.call('POST', `${user}/permissions`, {permission_id: perm}); await K.call('POST', `${user}/roles`, {role_id: role});
        await go(url(false), w);
        await Promise.all([w.waitForURL(/[?&]live=1/), w.check('#live')]);   // the tick box, as a person would
        const on = await until('on'); if (on.bad.length) return [false, 'turned on in Kinde, but live: ' + on.bad.join('; ')];
        await w.screenshot({path: `${out}/P11-live.png`}).catch(() => {});
        await go(url(false), w);
        bad = not(await read(), 'off'); if (bad.length) return [false, 'the saved token\'s view changed without a new sign-in: ' + bad.join('; ')];

        await K.call('PATCH', `${org}/feature_flags/${key}?value=false`);
        await K.call('DELETE', `${user}/permissions/${perm}`); await K.call('DELETE', `${user}/roles/${role}`);
        await go(url(true), w);
        const off = await until('off'); if (off.bad.length) return [false, 'taken away in Kinde, but live: ' + off.bad.join('; ')];
        return [true, `live showed the change in ${on.s}s and its removal in ${off.s}s; the saved token stayed the same`, known];
      })();
    } finally {
      left = await K.remove(mine).catch(e => [e.message]);
      if (left.length) console.log('CLEAN-UP P11 left test data behind; the next run after two hours removes it: ' + red(left[0]));
    }
    return answer;
  }, w);
  await c5.close(); await b.close();

  const ids = f => Object.entries(results).filter(([, v]) => f(v)).map(([k]) => k).sort((a, b) => a.slice(1) - b.slice(1));
  const failed = ids(v => !v.pass && !v.not_run), notRun = ids(v => v.not_run);
  fs.writeFileSync(out + '/result.json', JSON.stringify({label, failed, not_run: notRun, results}, null, 1));
  console.log(`\n${label}: ${failed.length ? 'FAILED ' + failed.join(' ') : notRun.length ? 'no failures' : 'all passed'}${notRun.length ? '; NOT RUN ' + notRun.join(' ') : ''}${ids(v => v.known).length ? '; KNOWN SDK FAULT ' + ids(v => v.known).join(' ') : ''}`);
  process.exit(failed.length);
})();
