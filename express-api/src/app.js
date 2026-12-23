const express = require('express');

function createApp(overrides = {}) {
  const options = {
    random: Math.random,
    failureRate: 0.7,
    slowDelayMs: 5000,
    ...overrides,
  };

  const app = express();
  app.use(express.json());

  // Runtime switch so you can "kill" the API without stopping the process.
  let forceDown = false;

  app.use((req, res, next) => {
    if (forceDown && !req.path.startsWith('/admin') && req.path !== '/health') {
      return res.status(503).json({ error: 'Service forced down' });
    }
    next();
  });

  // Always healthy (use for monitoring)
  app.get('/health', (req, res) => {
    res.json({ status: 'ok', forceDown, time: new Date().toISOString() });
  });

  // Normal endpoint
  app.get('/products', (req, res) => {
    res.json({
      data: [
        { id: 1, name: 'Keyboard', price: 49.99 },
        { id: 2, name: 'Mouse', price: 19.99 },
        { id: 3, name: 'Monitor', price: 189.0 },
      ],
    });
  });

  // Fails with HTTP 500 about 70% of the time.
  // `random` and `slowDelayMs` can be injected so tests are deterministic and fast.
  app.get('/unstable', (req, res) => {
    if (options.random() < options.failureRate) {
      return res.status(500).json({ error: 'Random failure' });
    }
    res.json({ data: 'lucky success' });
  });

  // Responds after 5 seconds, longer than Laravel's 3s timeout
  app.get('/slow', (req, res) => {
    setTimeout(() => res.json({ data: 'slow but done' }), options.slowDelayMs);
  });

  // Failure simulation controls
  app.get('/admin/down', (req, res) => {
    forceDown = true;
    res.json({ forceDown });
  });

  app.get('/admin/up', (req, res) => {
    forceDown = false;
    res.json({ forceDown });
  });

  return app;
}

module.exports = { createApp };
