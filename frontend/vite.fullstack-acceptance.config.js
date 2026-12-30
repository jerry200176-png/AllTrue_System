// ABOUTME: Vite dev server for the full-stack browser acceptance job (#6866): the real app, with /api sent to a real local Laravel.
// ABOUTME: It has no fake API plugin on purpose. Adding one here would turn this back into a fake-backend check.
import app from './vite.config.js';
import { FULLSTACK_API_ORIGIN, FULLSTACK_PORT } from './e2e-fullstack/origins.js';

export default {
  ...app,
  server: {
    host: '127.0.0.1',
    port: FULLSTACK_PORT,
    strictPort: true,
    proxy: { '/api': { target: FULLSTACK_API_ORIGIN, changeOrigin: false } },
  },
};
