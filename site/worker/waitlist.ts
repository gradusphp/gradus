/**
 * POST /api/waitlist: the Gradus Enterprise waitlist form (landing page). Part of the site's Cloudflare Worker (index.ts): the site stays
 * static and loads no third-party script; this function hands the address to Brevo (EU), which sends a double
 * opt-in email and adds the contact to the list only once it is confirmed.
 *
 * Setup, once (Brevo, then Cloudflare → Workers → gradus → Settings → Variables and secrets):
 *   1. Brevo: a list "Gradus Enterprise waitlist"; contact attributes APPS, TEAM, FEATURES, MISSING (text) and LANG
 *      (text); a double opt-in template (Templates → "Double opt-in", with its confirmation link).
 *   2. Cloudflare: BREVO_API_KEY (secret), BREVO_LIST_ID, BREVO_DOI_TEMPLATE_ID.
 * Without them the function answers 503 and the page shows the address to write to instead.
 *
 * With JavaScript the page posts with Accept: application/json and shows the answer in place; without it the form
 * posts normally and is redirected to the "check your inbox" page.
 */

export interface Env {
  BREVO_API_KEY?: string;
  BREVO_LIST_ID?: string;
  BREVO_DOI_TEMPLATE_ID?: string;
}

const APPS = ['1-5', '6-20', '21-50', '50+'];
const TEAM = ['1', '2-5', '6-20', '20+'];
const FEATURES = ['dashboard', 'branded-reports', 'maintenance-report', 'alerts', 'bulk-audits', 'agent-costs'];

export async function onRequestPost({ request, env }: { request: Request; env: Env }): Promise<Response> {
  const wantsJson = (request.headers.get('accept') ?? '').includes('application/json');
  let form: FormData;
  try {
    form = await request.formData();
  } catch {
    return answer(wantsJson, 400, 'invalid', 'en');
  }
  const text = (name: string, max: number) => String(form.get(name) ?? '').trim().slice(0, max);
  const lang = text('lang', 2) === 'it' ? 'it' : 'en';

  // A field people never see: bots fill it in. Answer as if all went well, and do nothing.
  if (text('website', 200) !== '') {
    return answer(wantsJson, 200, 'sent', lang);
  }
  const email = text('email', 254).toLowerCase();
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || form.get('consent') !== 'yes') {
    return answer(wantsJson, 400, 'invalid', lang);
  }
  if (!env.BREVO_API_KEY || !env.BREVO_LIST_ID || !env.BREVO_DOI_TEMPLATE_ID) {
    return answer(wantsJson, 503, 'unavailable', lang);
  }

  const pick = (value: string, allowed: string[]) => (allowed.includes(value) ? value : '');
  const site = new URL(request.url).origin;
  const response = await fetch('https://api.brevo.com/v3/contacts/doubleOptinConfirmation', {
    method: 'POST',
    headers: { 'api-key': env.BREVO_API_KEY, 'content-type': 'application/json', accept: 'application/json' },
    body: JSON.stringify({
      email,
      includeListIds: [Number(env.BREVO_LIST_ID)],
      templateId: Number(env.BREVO_DOI_TEMPLATE_ID),
      redirectionUrl: `${site}${lang === 'it' ? '/it' : ''}/waitlist/confirmed/`,
      attributes: {
        APPS: pick(text('apps', 10), APPS),
        TEAM: pick(text('team', 10), TEAM),
        FEATURES: form.getAll('features').map(String).filter((f) => FEATURES.includes(f)).join(','),
        MISSING: text('missing', 1000),
        LANG: lang,
      },
    }),
  });
  // 201 or 204: the confirmation email is on its way (also when the address was already on the list).
  return response.ok ? answer(wantsJson, 200, 'sent', lang) : answer(wantsJson, 502, 'unavailable', lang);
}

function answer(json: boolean, status: number, result: 'sent' | 'invalid' | 'unavailable', lang: 'en' | 'it'): Response {
  if (json) {
    return new Response(JSON.stringify({ result }), { status, headers: { 'content-type': 'application/json', 'cache-control': 'no-store' } });
  }
  const base = lang === 'it' ? '/it' : '';
  const to = result === 'sent' ? `${base}/waitlist/sent/` : `${base}/#enterprise-title`;

  return new Response(null, { status: 303, headers: { location: to, 'cache-control': 'no-store' } });
}
