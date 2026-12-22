const express = require('express');

const app = express();
const PORT = process.env.PORT || 3000;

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

// Fails with HTTP 500 about 70% of the time
app.get('/unstable', (req, res) => {
  if (Math.random() < 0.7) {
    return res.status(500).json({ error: 'Random failure' });
  }
  res.json({ data: 'lucky success' });
});

// Responds after 5 seconds, longer than Laravel's 3s timeout
app.get('/slow', (req, res) => {
  setTimeout(() => res.json({ data: 'slow but done' }), 5000);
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

app.listen(PORT, () => {
  console.log(`Express API listening on http://localhost:${PORT}`);
});
