const { test, describe, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { app } = require('../src/server');

// One server for the whole file, on a random free port.
let server;
let base;

before(async () => {
  server = app.listen(0);
  await new Promise((resolve) => server.once('listening', resolve));
  base = `http://127.0.0.1:${server.address().port}`;
});

after(() => new Promise((resolve) => server.close(resolve)));

async function request(method, path, body) {
  const res = await fetch(base + path, {
    method,
    redirect: 'manual',
    headers: body ? { 'Content-Type': 'application/json' } : {},
    body: body ? JSON.stringify(body) : undefined,
  });
  const text = await res.text();
  let json = null;
  try { json = text ? JSON.parse(text) : null; } catch { /* not JSON */ }
  return { status: res.status, body: json, headers: res.headers };
}

describe('health and demo endpoints', () => {
  test('GET /health returns ok with a timestamp', async () => {
    const { status, body } = await request('GET', '/health');
    assert.equal(status, 200);
    assert.equal(body.status, 'ok');
    assert.equal(body.forceDown, false);
    assert.ok(!Number.isNaN(Date.parse(body.time)));
  });

  test('GET /products returns the product list', async () => {
    const { status, body } = await request('GET', '/products');
    assert.equal(status, 200);
    assert.ok(Array.isArray(body.data));
    assert.ok(body.data.length > 0);
  });

  test('GET /unstable answers with either 200 or 500', async () => {
    const { status } = await request('GET', '/unstable');
    assert.ok([200, 500].includes(status), `unexpected status ${status}`);
  });

  test('admin down returns 503 except for /health, and admin up restores it', async () => {
    assert.deepEqual((await request('GET', '/admin/down')).body, { forceDown: true });
    try {
      const products = await request('GET', '/products');
      assert.equal(products.status, 503);
      assert.equal(products.body.error, 'Service forced down');
      assert.equal((await request('GET', '/health')).status, 200);
    } finally {
      assert.deepEqual((await request('GET', '/admin/up')).body, { forceDown: false });
    }
    assert.equal((await request('GET', '/products')).status, 200);
  });

  test('GET /demo/rate-limit allows a request', async () => {
    const { status, body } = await request('GET', '/demo/rate-limit');
    assert.equal(status, 200);
    assert.equal(body.ok, true);
  });
});

describe('URL shortener', () => {
  test('creates a short URL, redirects, reports analytics and deletes it', async () => {
    const created = await request('POST', '/api/v1/urls', {
      long_url: 'https://example.com/articles/system-design',
      custom_alias: 'test-alias-1',
    });
    assert.equal(created.status, 201);
    assert.equal(created.body.short_code, 'test-alias-1');
    assert.equal(created.body.long_url, 'https://example.com/articles/system-design');

    const redirect = await request('GET', '/test-alias-1');
    assert.equal(redirect.status, 302);
    assert.equal(redirect.headers.get('location'), 'https://example.com/articles/system-design');

    const analytics = await request('GET', '/api/v1/urls/test-alias-1/analytics');
    assert.equal(analytics.status, 200);

    assert.equal((await request('DELETE', '/api/v1/urls/test-alias-1')).status, 204);
    assert.equal((await request('GET', '/test-alias-1')).status, 404);
  });

  test('generates a code when no alias is given', async () => {
    const created = await request('POST', '/api/v1/urls', { long_url: 'https://example.com/a' });
    assert.equal(created.status, 201);
    assert.match(created.body.short_code, /^[0-9a-zA-Z]+$/);
  });

  test('rejects an invalid URL', async () => {
    const res = await request('POST', '/api/v1/urls', { long_url: 'not a url' });
    assert.equal(res.status, 400);
    assert.ok(res.body.error);
  });

  test('rejects a reserved alias and a duplicate alias', async () => {
    const reserved = await request('POST', '/api/v1/urls', {
      long_url: 'https://example.com/b',
      custom_alias: 'health',
    });
    assert.equal(reserved.status, 400);

    await request('POST', '/api/v1/urls', { long_url: 'https://example.com/c', custom_alias: 'taken-1' });
    const dup = await request('POST', '/api/v1/urls', { long_url: 'https://example.com/d', custom_alias: 'taken-1' });
    assert.equal(dup.status, 409);
  });

  test('rejects an expiry in the past', async () => {
    const res = await request('POST', '/api/v1/urls', {
      long_url: 'https://example.com/e',
      expires_at: '2000-01-01T00:00:00Z',
    });
    assert.equal(res.status, 400);
  });

  test('unknown codes return 404', async () => {
    assert.equal((await request('GET', '/api/v1/urls/nope-404/analytics')).status, 404);
    assert.equal((await request('DELETE', '/api/v1/urls/nope-404')).status, 404);
  });
});
