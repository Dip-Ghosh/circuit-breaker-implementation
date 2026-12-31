// haat. storefront (Nuxt 3).
//
// Rendering strategy:
//  - Catalogue pages (home, category, product, flash deals) are server-rendered for SEO and cached
//    with stale-while-revalidate. Cached HTML is shared by every shopper, so it must never contain
//    anything personal (cart, session) and never be trusted for live data: stock, flash-sale counts
//    and countdowns are refreshed on the client after hydration.
//  - Search is server-rendered but not cached (unbounded query space).
//  - Cart, checkout, payment, orders, account and admin are client-only: they are personal, need
//    the in-memory access token, and have nothing to offer search engines.
const clientOnly = { ssr: false, headers: { 'cache-control': 'no-store', 'x-robots-tag': 'noindex' } } as const

export default defineNuxtConfig({
  compatibilityDate: '2026-12-01',
  devtools: { enabled: false },
  telemetry: false,

  modules: ['@pinia/nuxt', '@nuxtjs/tailwindcss'],
  css: ['~/assets/css/main.css'],

  typescript: {
    strict: true,
    typeCheck: false,
  },

  tailwindcss: {
    cssPath: false,
    viewer: false,
  },

  app: {
    head: {
      htmlAttrs: { lang: 'en-GB' },
      charset: 'utf-8',
      viewport: 'width=device-width, initial-scale=1, viewport-fit=cover',
      meta: [
        { name: 'theme-color', content: '#c4006a' },
        { name: 'format-detection', content: 'telephone=no' },
      ],
      link: [{ rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }],
    },
  },

  // Client-only routes show this while the app boots instead of a blank page.
  spaLoadingTemplate: 'app/spa-loading-template.html',

  runtimeConfig: {
    // NUXT_API_BASE_INTERNAL: where server-side rendering reaches the API gateway (private network).
    apiBaseInternal: 'http://api-gateway:8000',
    public: {
      // NUXT_PUBLIC_API_BASE: '' means same origin through the edge (/api/v1, /graphql, /socket.io).
      apiBase: '',
      // NUXT_PUBLIC_SITE_URL: canonical origin for SEO links and Open Graph.
      siteUrl: 'https://localhost:9443',
      // NUXT_PUBLIC_SOCKET_PATH
      socketPath: '/socket.io',
    },
  },

  routeRules: {
    '/': { swr: 60 },
    '/p/**': { swr: 300 },
    '/c/**': { swr: 120 },
    '/flash-sales': { swr: 15 },
    '/search': { headers: { 'cache-control': 'no-store' } },
    '/cart': clientOnly,
    '/checkout': clientOnly,
    '/pay/**': clientOnly,
    '/orders': clientOnly,
    '/orders/**': clientOnly,
    '/account': clientOnly,
    '/account/**': clientOnly,
    '/notifications': clientOnly,
    '/admin': clientOnly,
    '/admin/**': clientOnly,
    '/login': clientOnly,
    '/register': clientOnly,
  },

  nitro: {
    // The SWR page cache lives in memory. A bounded LRU stops random query strings
    // (?utm_x=1, ?page=99999) from growing it until the 256 MB container is killed.
    storage: {
      cache: { driver: 'lru-cache', max: 400 },
    },
    compressPublicAssets: { gzip: true, brotli: true },
  },

  experimental: {
    // Payload extraction would let cached pages fetch a separate _payload.json; keep it inline so a
    // page and its data always come from the same cached render.
    payloadExtraction: false,
  },

  vite: {
    build: {
      sourcemap: false,
    },
  },
})
