const { test, describe, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { createApp } = require('../src/app');

// Starts an app on a random free port and returns a small fetch helper.
async function start(options) {
  const server = createApp(options).listen(0);
  await new Promise((resolve) => server.once('listening', resolve));
  const base = `http://127.0.0.1:${server.address().port}`;

  const get = async (path) => {
    const res = await fetch(base + path);
    return { status: res.status, body: await res.json() };
  };

  return { server, get, close: () => new Promise((r) => server.close(r)) };
}

describe('GET /health', () => {
  let api;
  before(async () => { api = await start(); });
  after(() => api.close());

  test('returns ok with a timestamp', async () => {
    const { status, body } = await api.get('/health');
    assert.equal(status, 200);
    assert.equal(body.status, 'ok');
    assert.equal(body.forceDown, false);
    assert.ok(!Number.isNaN(Date.parse(body.time)));
  });
});

describe('GET /products', () => {
  let api;
  before(async () => { api = await start(); });
  after(() => api.close());

  test('returns the product list', async () => {
    const { status, body } = await api.get('/products');
    assert.equal(status, 200);
    assert.equal(body.data.length, 3);
    assert.deepEqual(body.data[0], { id: 1, name: 'Keyboard', price: 49.99 });
  });
});

describe('GET /unstable', () => {
  test('returns 500 when the random draw is below the failure rate', async () => {
    const api = await start({ random: () => 0.1 });
    const { status, body } = await api.get('/unstable');
    await api.close();
    assert.equal(status, 500);
    assert.equal(body.error, 'Random failure');
  });

  test('returns 200 when the random draw is at or above the failure rate', async () => {
    const api = await start({ random: () => 0.7 });
    const { status, body } = await api.get('/unstable');
    await api.close();
    assert.equal(status, 200);
    assert.equal(body.data, 'lucky success');
  });
});

describe('GET /slow', () => {
  test('responds after the configured delay', async () => {
    const api = await start({ slowDelayMs: 50 });
    const started = Date.now();
    const { status, body } = await api.get('/slow');
    await api.close();
    assert.equal(status, 200);
    assert.equal(body.data, 'slow but done');
    assert.ok(Date.now() - started >= 45, 'should wait for the delay');
  });
});

describe('admin down/up switch', () => {
  let api;
  before(async () => { api = await start({ random: () => 0.99 }); });
  after(() => api.close());

  test('forcing down returns 503 everywhere except /health and /admin', async () => {
    assert.deepEqual((await api.get('/admin/down')).body, { forceDown: true });

    for (const path of ['/products', '/unstable']) {
      const { status, body } = await api.get(path);
      assert.equal(status, 503, path);
      assert.equal(body.error, 'Service forced down');
    }

    const health = await api.get('/health');
    assert.equal(health.status, 200);
    assert.equal(health.body.forceDown, true);
  });

  test('bringing it back up restores normal responses', async () => {
    assert.deepEqual((await api.get('/admin/up')).body, { forceDown: false });
    assert.equal((await api.get('/products')).status, 200);
  });
});

test('apps are isolated: one app being down does not affect another', async () => {
  const a = await start();
  const b = await start();
  await a.get('/admin/down');
  assert.equal((await b.get('/products')).status, 200);
  await a.close();
  await b.close();
});
