/**
 * The Cloudflare Worker that serves the site (wrangler.jsonc). Pages and files come from dist/ without running it;
 * it answers the waitlist form, and gives the 404 page for everything else.
 */
import { onRequestPost, type Env as WaitlistEnv } from './waitlist';

interface Env extends WaitlistEnv {
  ASSETS: { fetch(request: Request): Promise<Response> };
}

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    if (new URL(request.url).pathname === '/api/waitlist') {
      return request.method === 'POST'
        ? onRequestPost({ request, env })
        : new Response('Method not allowed', { status: 405, headers: { allow: 'POST' } });
    }

    return env.ASSETS.fetch(request);
  },
};
