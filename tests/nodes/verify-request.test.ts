import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { run } from '../../src/nodes/verify-request.ts';

const body = readFileSync('tests/fixtures/lead-payload.json', 'utf8').trim();
const parseBody = (text: string): Record<string, unknown> & { request_uuid: string; move: Record<string, unknown> } =>
  JSON.parse(text) as Record<string, unknown> & { request_uuid: string; move: Record<string, unknown> };
const parsed = parseBody(body);
const sha = (s: string) => createHash('sha256').update(s, 'utf8').digest('hex');
const now = 1_793_800_800;
const claims = { jti: parsed.request_uuid, iat: now - 10, exp: now + 290, body_sha256: sha(body) };
const input = (over: Record<string, unknown> = {}) => ({ body: parseBody(body) as unknown, body_sha256: sha(body), jwtPayload: { ...claims, ...over } });

describe('verify-request', () => {
  it('accepts a fresh token bound to this body', () => {
    // parseLead() normalizes the body's WordPress locale (en_US) to the email language (en).
    expect(run(input(), now)).toEqual({ ok: true, lead: { ...parseBody(body), locale: 'en' } });
  });
  it.each([
    ['missing exp', { exp: undefined }, 'missing_claims'],
    ['lifetime over five minutes', { exp: now + 291 }, 'token_lifetime'],
    ['issued beyond the clock skew', { iat: now + 61, exp: now + 300 }, 'token_not_yet_valid'],
    ['expired', { iat: now - 400, exp: now - 100 }, 'token_expired'],
    ['hash of another body', { body_sha256: sha('{}') }, 'body_hash_mismatch'],
    ['jti of another request', { jti: '00000000-0000-4000-8000-000000000000' }, 'jti_mismatch'],
    ['expiring exactly now', { iat: now - 100, exp: now }, 'token_expired'],
    ['zero lifetime', { iat: now, exp: now }, 'token_lifetime'],
    ['a fractional iat', { iat: now - 10.5 }, 'missing_claims'],
    ['a fractional exp', { exp: now + 289.5 }, 'missing_claims'],
    ['a numeric jti', { jti: 7 }, 'missing_claims'],
    ['a numeric body hash', { body_sha256: 1 }, 'missing_claims'],
  ])('rejects %s', (_label, over, reason) => {
    expect(run(input(over), now)).toEqual({ ok: false, status: 401, reason });
  });
  it('accepts a lifetime of exactly 300 seconds', () => {
    expect(run(input({ iat: now - 10, exp: now + 290 }), now).ok).toBe(true);
  });
  it('allows sixty seconds of clock skew', () => {
    expect(run(input({ iat: now + 60, exp: now + 300 }), now).ok).toBe(true);
  });
  it('rejects a payload outside the contract with 422', () => {
    const bad = JSON.stringify({ ...parsed, move: { ...parsed.move, rooms: 9 } });
    expect(run({ body: JSON.parse(bad) as unknown, body_sha256: sha(bad), jwtPayload: { ...claims, body_sha256: sha(bad) } }, now))
      .toEqual({ ok: false, status: 422, reason: 'invalid_payload' });
  });
  describe('test request', () => {
    const testBody = JSON.stringify({ test: true, request_uuid: '0b6f1c2e-3d4a-4b5c-8d6e-7f8091a2b3c4' });
    const testInput = (over: Record<string, unknown> = {}, text = testBody) => ({
      body: JSON.parse(text) as unknown,
      body_sha256: sha(text),
      jwtPayload: { jti: '0b6f1c2e-3d4a-4b5c-8d6e-7f8091a2b3c4', iat: now - 10, exp: now + 290, body_sha256: sha(text), ...over },
    });

    it('recognizes a signed test marker without parsing a lead', () => {
      expect(run(testInput(), now)).toEqual({ ok: true, test: true });
    });
    it('still checks the signature binding and lifetime', () => {
      expect(run(testInput({ body_sha256: sha('{}') }), now)).toEqual({ ok: false, status: 401, reason: 'body_hash_mismatch' });
      expect(run(testInput({ iat: now - 400, exp: now - 100 }), now)).toEqual({ ok: false, status: 401, reason: 'token_expired' });
      expect(run(testInput({ jti: '00000000-0000-4000-8000-000000000000' }), now)).toEqual({ ok: false, status: 401, reason: 'jti_mismatch' });
    });
    it('rejects a marker with extra keys or a non-boolean flag as an invalid payload', () => {
      const extra = JSON.stringify({ test: true, request_uuid: '0b6f1c2e-3d4a-4b5c-8d6e-7f8091a2b3c4', customer: {} });
      expect(run(testInput({ body_sha256: sha(extra) }, extra), now)).toEqual({ ok: false, status: 422, reason: 'invalid_payload' });
      const flag = JSON.stringify({ test: 'true', request_uuid: '0b6f1c2e-3d4a-4b5c-8d6e-7f8091a2b3c4' });
      expect(run(testInput({ body_sha256: sha(flag) }, flag), now)).toEqual({ ok: false, status: 422, reason: 'invalid_payload' });
    });
  });
});
