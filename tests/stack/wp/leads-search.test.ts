import { randomBytes } from 'node:crypto';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { disableDelivery, login, required, site, sqlWp, table } from '../lib/stack.ts';

const LEADS_PAGE = '/wp-admin/admin.php?page=moving-quote';

interface Seed {
  uuid: string;
  name: string;
  phone: string;
  email: string;
  moveDate: string;
  estimate: number;
  status: string;
  minutesAgo: number;
}

const PER_PAGE = 20;

/** Both ways WordPress escapes `&` in a link, matched in one pass so nothing is decoded twice. */
const AMPERSAND = /&(?:#038|amp);/g;

function referenceFor(requestUuid: string): string {
  return `MQ-${requestUuid.replaceAll('-', '').slice(0, 8).toUpperCase()}`;
}

/** The references on the page, in row order. */
function referencesIn(html: string, seeds: Seed[]): string[] {
  const own = new Map(seeds.map((seed) => [referenceFor(seed.uuid), true]));
  return [...html.matchAll(/MQ-[0-9A-F]{8}/g)].map((match) => match[0]).filter((reference, index, all) => own.has(reference) && all.indexOf(reference) === index);
}

describe('admin: leads search, sorting and the move-date filter', () => {
  const marker = randomBytes(3).toString('hex');
  let cookies: string;
  let restoreDelivery: () => Promise<void>;
  let seeds: Seed[];
  let all: Seed[];
  let plus: Seed;
  let paged: Seed[];
  const markerP = `p${randomBytes(3).toString('hex')}`;
  const markerQ = `q${randomBytes(3).toString('hex')}`;
  let [ana, bruno, carla]: Seed[] = [];

  const get = async (query: string): Promise<string> => {
    const res = await fetch(site(`${LEADS_PAGE}${query}`), { headers: { Cookie: cookies } });
    expect(res.status).toBe(200);
    return res.text();
  };
  const rowsFor = async (query: string): Promise<string[]> => referencesIn(await get(query), all);
  const ref = (seed: Seed | undefined): string => referenceFor(seed!.uuid);

  beforeAll(async () => {
    restoreDelivery = await disableDelivery();
    cookies = await login(required('WP_ADMIN_USER'), required('WP_ADMIN_PASSWORD'));
    const seed = (name: string, phone: string, moveDate: string, estimate: number, status: string, minutesAgo: number): Seed => ({
      uuid: crypto.randomUUID(),
      name: `${name} ${marker}`,
      phone,
      email: `${name.toLowerCase()}.${marker}@example.com`,
      moveDate,
      estimate,
      status,
      minutesAgo,
    });
    seeds = [
      seed('Ana', '5700000000101', '2027-03-10', 900000, 'new', 30),
      seed('Bruno', '5700000000202', '2027-01-15', 2000000, 'won', 20),
      seed('Carla', '5700000000303', '2027-02-20', 1500000, 'new', 10),
    ];
    [ana, bruno, carla] = seeds;
    // A plus-tagged email with `&` and `#`, stored without the country code, for the link-encoding and +57 cases.
    plus = { ...seed('Dora', '3001234567', '2027-04-01', 800000, 'new', 5), name: `Dora ${markerQ}`, email: `dora+mudanza&co#${markerQ}@example.com` };
    // One more than a page, all matching, for the OFFSET case.
    paged = Array.from({ length: PER_PAGE + 1 }, (_, index) => ({
      ...seed('Pag', `57000000${String(1000 + index)}`, `2028-01-${String(index + 1).padStart(2, '0')}`, 700000, 'new', 40 + index),
      name: `Pag ${String(index + 1).padStart(2, '0')} ${markerP}`,
      email: `pag${String(index + 1)}.${markerP}@example.com`,
    }));
    all = [...seeds, plus, ...paged];
    const leadsTable = await table();
    for (const lead of [...seeds, plus, ...paged]) {
      await sqlWp(
        `INSERT INTO ${leadsTable} (request_uuid, created_at, status, move_type, rooms, origin_city, destination_city, distance_km, move_date, extras, customer_name, phone, email, consent_at, estimate_cop, estimate_low_cop, estimate_high_cop, sync_status, attempts, next_attempt_at, last_error, sent_at)
         VALUES ('${lead.uuid}', UTC_TIMESTAMP() - INTERVAL ${String(lead.minutesAgo)} MINUTE, '${lead.status}', 'apartment', 2, 'Barranquilla', 'Cartagena', 120, '${lead.moveDate}', '', '${lead.name}', '${lead.phone}', '${lead.email}', UTC_TIMESTAMP(), ${String(lead.estimate)}, ${String(lead.estimate)}, ${String(lead.estimate)}, 'sent', 1, 0, '', UTC_TIMESTAMP())`,
      );
    }
  });

  afterAll(async () => {
    const uuids = all.map((lead) => `'${lead.uuid}'`).join(',');
    await sqlWp(`DELETE FROM ${await table()} WHERE request_uuid IN (${uuids})`);
    await restoreDelivery();
  });

  it('searches by name, email, phone (typed with formatting) and reference, and says when nothing matches', async () => {
    expect(await rowsFor(`&s=Bruno+${marker}`)).toEqual([ref(bruno)]);
    expect(await rowsFor(`&s=carla.${marker}%40example.com`)).toEqual([ref(carla)]);
    expect(await rowsFor('&s=5700000000101')).toEqual([ref(ana)]);
    expect(await rowsFor('&s=%2B57+00000+000101')).toEqual([ref(ana)]);
    expect(await rowsFor(`&s=${ref(ana).toLowerCase()}`)).toEqual([ref(ana)]);
    expect(await rowsFor(`&s=${ref(carla).slice(3)}`)).toEqual([ref(carla)]);

    const none = await get(`&s=nobody-${marker}-zzz`);
    expect(none).toContain('No leads match these filters.');
    expect(await rowsFor(`&s=nobody-${marker}-zzz`)).toEqual([]);
  });

  it('treats % and _ in the search as plain characters and survives a quote', async () => {
    expect(await rowsFor('&s=%25')).toEqual([]);
    expect(await rowsFor(`&s=${encodeURIComponent(`Ana_${marker}`)}`)).toEqual([]);
    expect(await rowsFor(`&s=${encodeURIComponent(`' OR 1=1 -- ${marker}`)}`)).toEqual([]);
  });

  it('sorts by Move and Estimate in both directions, ignores an injected sort, and links the column headers', async () => {
    const base = `&s=${marker}`;
    expect(await rowsFor(`${base}&orderby=move&order=asc`)).toEqual([ref(bruno), ref(carla), ref(ana)]);
    expect(await rowsFor(`${base}&orderby=move&order=desc`)).toEqual([ref(ana), ref(carla), ref(bruno)]);
    expect(await rowsFor(`${base}&orderby=estimate&order=asc`)).toEqual([ref(ana), ref(carla), ref(bruno)]);
    expect(await rowsFor(`${base}&orderby=estimate&order=desc`)).toEqual([ref(bruno), ref(carla), ref(ana)]);
    expect(await rowsFor(`${base}&orderby=received&order=asc`)).toEqual([ref(ana), ref(bruno), ref(carla)]);
    // Default: newest first.
    expect(await rowsFor(base)).toEqual([ref(carla), ref(bruno), ref(ana)]);
    expect(await rowsFor(`${base}&orderby=id%3B+DROP+TABLE+x&order=asc%3B+--`)).toEqual([ref(carla), ref(bruno), ref(ana)]);

    const html = await get(base);
    for (const column of ['received', 'move', 'estimate']) expect(html).toContain(`orderby=${column}`);
    expect([...html.matchAll(/<th[^>]*class=["'][^"']*\bsort(?:ed|able)\b/g)]).toHaveLength(6); // three columns, in the header and the footer
  });

  it('filters by move-date range, combined with the status and the search, and drops an invalid or backwards date', async () => {
    const base = `&s=${marker}`;
    expect(await rowsFor(`${base}&move_from=2027-02-01&move_to=2027-03-31`)).toEqual([ref(carla), ref(ana)]);
    expect(await rowsFor(`${base}&move_from=2027-02-01`)).toEqual([ref(carla), ref(ana)]);
    expect(await rowsFor(`${base}&move_to=2027-01-31`)).toEqual([ref(bruno)]);
    expect(await rowsFor(`${base}&move_from=2027-01-01&move_to=2027-12-31&status=won`)).toEqual([ref(bruno)]);
    expect(await rowsFor(`${base}&move_from=2027-03-31&move_to=2027-02-01`)).toEqual([ref(carla), ref(ana)]);
    expect(await rowsFor(`${base}&move_from=2027-02-30&move_to=garbage`)).toEqual([ref(carla), ref(bruno), ref(ana)]);
  });

  it('counts the status links over the search and the dates, and keeps them in the links', async () => {
    const html = await get(`&s=${marker}&move_from=2027-02-01`);
    expect(html).toContain('All <span class="count">(2)</span>');
    expect(html).toContain('New <span class="count">(2)</span>');
    expect(html).toContain('Won <span class="count">(0)</span>');
    const won = /<a href="([^"]*status=won[^"]*)"/.exec(html)?.[1]?.replace(AMPERSAND, '&');
    expect(won).toContain(`s=${marker}`);
    expect(won).toContain('move_from=2027-02-01');
    expect(html).toContain('Clear filters');
  });

  it('prints the sort fields once, keeps the search box when a range matches nothing, and names the end date', async () => {
    const html = await get(`&s=${marker}&orderby=move&order=asc`);
    expect(html.match(/name="orderby"/g)).toHaveLength(1);
    expect(html).toContain(`value="${marker}"`);
    expect(html).toContain('name="move_from" value=""');

    const empty = await get('&move_from=2030-01-01');
    expect(empty).toContain('No leads match these filters.');
    expect(empty).toContain('id="moving-quote-lead-search-input"');
    expect(empty).toContain('<span class="screen-reader-text">Move date </span>to</label>');
  });

  it('finds a number typed with the country code when it was stored without it', async () => {
    expect(await rowsFor('&s=%2B57+300+123+4567')).toContain(ref(plus));
    expect(await rowsFor('&s=3001234567')).toContain(ref(plus));
  });

  it('keeps a search with +, & and # intact through the status links', async () => {
    const term = `dora+mudanza&co#${markerQ}`;
    const html = await get(`&s=${encodeURIComponent(term)}`);
    expect(referencesIn(html, all)).toEqual([ref(plus)]);

    const links = [...html.matchAll(/<ul class='subsubsub'>[\s\S]*?<\/ul>/g)][0]?.[0].match(/href=["']([^"']+)["']/g) ?? [];
    expect(links.length).toBeGreaterThan(1);
    for (const link of links) {
      const href = /href=["']([^"']+)["']/.exec(link)![1]!.replace(AMPERSAND, '&');
      const url = new URL(href, site('/'));
      expect(url.searchParams.get('s')).toBe(term);
    }
    const newLink = new URL(/href=["']([^"']*status=new[^"']*)["']/.exec(html)![1]!.replace(AMPERSAND, '&'), site('/'));
    const res = await fetch(newLink, { headers: { Cookie: cookies } });
    expect(referencesIn(await res.text(), all)).toEqual([ref(plus)]);
  });

  it('pages through the matches with OFFSET, and keeps the search, dates and sort in the pagination links', async () => {
    const base = `&s=${markerP}&move_from=2028-01-01&orderby=move&order=asc`;
    const first = await rowsFor(base);
    expect(first).toHaveLength(PER_PAGE);
    expect(first[0]).toBe(referenceFor(paged[0]!.uuid));
    expect(await rowsFor(`${base}&paged=2`)).toEqual([referenceFor(paged[PER_PAGE]!.uuid)]);

    const html = await get(base);
    const next = /href=["']([^"']*paged=2[^"']*)["']/.exec(html)?.[1]?.replace(AMPERSAND, '&');
    expect(next).toContain(`s=${markerP}`);
    expect(next).toContain('move_from=2028-01-01');
    expect(next).toContain('orderby=move');
  });

  it('returns to the same filtered, sorted page after a row action, and never to another host or page', async () => {
    const view = `${LEADS_PAGE}&s=${markerP}&move_from=2028-01-01&orderby=move&order=asc&paged=2`;
    const html = await (await fetch(site(view), { headers: { Cookie: cookies } })).text();
    const lead = paged[PER_PAGE]!;
    const id = (await sqlWp(`SELECT id FROM ${await table()} WHERE request_uuid = '${lead.uuid}'`))[0]!.id as string;
    const form = [...html.matchAll(/<form method="post"[^>]*>[\s\S]*?<\/form>/g)].find((m) => m[0].includes(`name="id" value="${id}"`) && m[0].includes('name="status" value="contacted"'))?.[0];
    const nonce = /name="_wpnonce" value="([^"]+)"/.exec(form ?? '')?.[1];
    expect(nonce).toBeDefined();

    const post = async (referer: string): Promise<string> => {
      const res = await fetch(site('/wp-admin/admin-post.php'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: cookies },
        body: new URLSearchParams({ action: 'moving_quote_update_status', id, status: 'contacted', _wpnonce: nonce!, _wp_http_referer: referer }),
        redirect: 'manual',
      });
      expect(res.status).toBe(302);
      return res.headers.get('location') ?? '';
    };

    const back = new URL(await post(view), site('/'));
    expect(back.pathname).toBe('/wp-admin/admin.php');
    expect(back.searchParams.get('page')).toBe('moving-quote');
    expect(back.searchParams.get('s')).toBe(markerP);
    expect(back.searchParams.get('move_from')).toBe('2028-01-01');
    expect(back.searchParams.get('orderby')).toBe('move');
    expect(back.searchParams.get('paged')).toBe('2');
    expect(back.searchParams.get('moving_quote_notice')).toBe('status_updated');

    // The notice argument is replaced, not stacked.
    const again = new URL(await post(`${view}&moving_quote_notice=notes_saved`), site('/'));
    expect(again.searchParams.getAll('moving_quote_notice')).toEqual(['status_updated']);

    for (const hostile of ['https://evil.example.com/wp-admin/admin.php?page=moving-quote&s=x', '/wp-admin/index.php?page=moving-quote&s=x', '/wp-admin/admin.php?page=other&s=x']) {
      const fallback = new URL(await post(hostile), site('/'));
      expect(fallback.hostname).not.toBe('evil.example.com');
      expect(fallback.searchParams.get('s')).toBeNull();
      expect(fallback.searchParams.get('page')).toBe('moving-quote');
    }
  });

  it('exports only the leads the filter lists, and puts the filter on the Export CSV link', async () => {
    const exportBody = async (query: string): Promise<{ href: string; body: string }> => {
      const html = await get(query);
      const href = /<a href=["']([^"']*)["'][^>]*>Export CSV<\/a>/.exec(html)![1]!.replace(AMPERSAND, '&');
      const res = await fetch(new URL(href, site('/')), { headers: { Cookie: cookies } });
      expect(res.status).toBe(200);
      return { href, body: await res.text() };
    };

    const byName = await exportBody(`&s=Bruno+${marker}`);
    expect(byName.href).toContain(`s=Bruno`);
    expect(byName.body).toContain(`Bruno ${marker}`);
    expect(byName.body).not.toContain(`Ana ${marker}`);
    expect(byName.body).not.toContain(`Carla ${marker}`);

    const byRange = await exportBody(`&s=${marker}&move_from=2027-02-01&move_to=2027-03-31`);
    expect(byRange.href).toContain('move_from=2027-02-01');
    expect(byRange.body).toContain(`Ana ${marker}`);
    expect(byRange.body).toContain(`Carla ${marker}`);
    expect(byRange.body).not.toContain(`Bruno ${marker}`);

    const byStatus = await exportBody(`&s=${marker}&status=won`);
    expect(byStatus.body).toContain(`Bruno ${marker}`);
    expect(byStatus.body).not.toContain(`Ana ${marker}`);
  });
});
