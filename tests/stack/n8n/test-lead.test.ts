import { describe, expect, it } from 'vitest';
import { login, required, site, sqlApp } from '../lib/stack.ts';

const SETTINGS_PATH = '/wp-admin/admin.php?page=moving-quote-settings';

/** The `_wpnonce` that belongs to the "Send test lead" form, not the options form above it. */
function testFormNonce(html: string): string {
  const form = html.slice(html.indexOf('value="moving_quote_send_test_lead"'));
  const nonce = /name="_wpnonce"[^>]*value="([^"]+)"/.exec(form)?.[1] ?? /value="([^"]+)"[^>]*name="_wpnonce"/.exec(form)?.[1];
  if (nonce === undefined) throw new Error('the Send test lead form has no nonce');
  return nonce;
}

// No Google credential is needed: a test request stops in lead-intake, before process-lead.
describe('Send test lead', () => {
  it('reaches n8n through the saved settings and is acknowledged, recording nothing', async () => {
    const before = await sqlApp('SELECT count(*) FROM processed_events');
    const cookies = await login(required('WP_ADMIN_USER'), required('WP_ADMIN_PASSWORD'));

    const page = await fetch(site(SETTINGS_PATH), { headers: { Cookie: cookies } });
    const nonce = testFormNonce(await page.text());

    const posted = await fetch(site('/wp-admin/admin-post.php'), {
      method: 'POST',
      headers: { Cookie: cookies, 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ action: 'moving_quote_send_test_lead', _wpnonce: nonce }),
      redirect: 'manual',
    });
    expect(posted.status).toBe(302);
    expect(posted.headers.get('location')).toContain('page=moving-quote-settings');

    const result = await (await fetch(site(SETTINGS_PATH), { headers: { Cookie: cookies } })).text();
    expect(result).toContain('n8n acknowledged the test request (HTTP 200)');

    expect(await sqlApp('SELECT count(*) FROM processed_events')).toBe(before);
  });
});
