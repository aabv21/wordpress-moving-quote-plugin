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
  let [ana, bruno, carla]: Seed[] = [];

  const get = async (query: string): Promise<string> => {
    const res = await fetch(site(`${LEADS_PAGE}${query}`), { headers: { Cookie: cookies } });
    expect(res.status).toBe(200);
    return res.text();
  };
  const rowsFor = async (query: string): Promise<string[]> => referencesIn(await get(query), seeds);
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
    const leadsTable = await table();
    for (const lead of seeds) {
      await sqlWp(
        `INSERT INTO ${leadsTable} (request_uuid, created_at, status, move_type, rooms, origin_city, destination_city, distance_km, move_date, extras, customer_name, phone, email, consent_at, estimate_cop, estimate_low_cop, estimate_high_cop, sync_status, attempts, next_attempt_at, last_error, sent_at)
         VALUES ('${lead.uuid}', UTC_TIMESTAMP() - INTERVAL ${String(lead.minutesAgo)} MINUTE, '${lead.status}', 'apartment', 2, 'Barranquilla', 'Cartagena', 120, '${lead.moveDate}', '', '${lead.name}', '${lead.phone}', '${lead.email}', UTC_TIMESTAMP(), ${String(lead.estimate)}, ${String(lead.estimate)}, ${String(lead.estimate)}, 'sent', 1, 0, '', UTC_TIMESTAMP())`,
      );
    }
  });

  afterAll(async () => {
    const uuids = seeds.map((lead) => `'${lead.uuid}'`).join(',');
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
    const won = /<a href="([^"]*status=won[^"]*)"/.exec(html)?.[1]?.replaceAll('&#038;', '&').replaceAll('&amp;', '&');
    expect(won).toContain(`s=${marker}`);
    expect(won).toContain('move_from=2027-02-01');
    expect(html).toContain('Clear filters');
  });

  it('keeps the search, the dates and the sort across pagination', async () => {
    const html = await get(`&s=${marker}&move_from=2027-01-01&orderby=move&order=asc`);
    expect(html).toContain(`value="${marker}"`);
    expect(html).toContain('name="move_from" value="2027-01-01"');
    expect(html).toContain('name="orderby" value="move"');
  });
});
