// ABOUTME: Loopback addresses of the full-stack acceptance stack (#6866), shared by its Vite and Playwright configs.
// ABOUTME: Both must stay on 127.0.0.1; the cases write data and may only ever reach the local throwaway stack.
export const FULLSTACK_PORT = 5191;
export const FULLSTACK_ORIGIN = `http://127.0.0.1:${FULLSTACK_PORT}`;
export const FULLSTACK_API_ORIGIN = 'http://127.0.0.1:8000';
