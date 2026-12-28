import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, apiFetch } from '../../lib/api';
import { getHotels } from '../../lib/server-api';

const cookieStore = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('next/headers', () => ({ cookies: async () => cookieStore }));

function mockFetch(response: Response) {
  const fetchMock = vi.fn().mockImplementation(() => Promise.resolve(response.clone()));
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

function json(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

afterEach(() => vi.unstubAllGlobals());

describe('apiFetch', () => {
  it('sends JSON headers and the bearer token only when given', async () => {
    const fetchMock = mockFetch(json({ ok: true }));
    await apiFetch('/x', { method: 'POST', body: '{}', token: 'abc' });
    const headers = new Headers(fetchMock.mock.calls[0][1].headers);
    expect(headers.get('Authorization')).toContain('abc');
    expect(headers.get('Content-Type')).toBe('application/json');

    await apiFetch('/x');
    expect(new Headers(fetchMock.mock.calls[1][1].headers).has('Authorization')).toBe(false);
  });

  it('returns parsed JSON and undefined for 204', async () => {
    mockFetch(json({ id: 1 }));
    expect(await apiFetch('/x')).toEqual({ id: 1 });
    mockFetch(new Response(null, { status: 204 }));
    expect(await apiFetch('/x')).toBeUndefined();
  });

  it('throws ApiError with the server message and status helpers', async () => {
    mockFetch(json({ message: 'Invalid credentials.' }, 401));
    const error = await apiFetch('/x').catch((e: unknown) => e);
    expect(error).toBeInstanceOf(ApiError);
    expect(error).toMatchObject({ status: 401, message: 'Invalid credentials.', isUnauthorized: true, isConflict: false });

    mockFetch(json({ error: 'sold out', code: 'reservation_id_reused' }, 409));
    const conflict = await apiFetch('/x').catch((e: unknown) => e);
    expect(conflict).toMatchObject({ status: 409, message: 'sold out', code: 'reservation_id_reused', isConflict: true });
  });

  it('uses the detail field from JSON problem responses', async () => {
    mockFetch(new Response(JSON.stringify({ detail: 'The report period cannot exceed one year.' }), {
      status: 422,
      headers: { 'Content-Type': 'application/problem+json' },
    }));

    await expect(apiFetch('/x')).rejects.toMatchObject({
      status: 422,
      message: 'The report period cannot exceed one year.',
    });

  });

  it('keeps message and problem detail precedence when an error field is also present', async () => {
    mockFetch(json({ message: 'Specific message', error: 'generic' }, 409));
    await expect(apiFetch('/x')).rejects.toMatchObject({ message: 'Specific message' });
    mockFetch(json({ detail: 'Specific detail', error: 'generic' }, 422));
    await expect(apiFetch('/x')).rejects.toMatchObject({ message: 'Specific detail' });
  });

  it('handles non-JSON error bodies', async () => {
    mockFetch(new Response('<html>', { status: 500, statusText: 'Server Error', headers: { 'Content-Type': 'text/html' } }));
    await expect(apiFetch('/x')).rejects.toMatchObject({ status: 500, message: 'Server Error' });
  });
});

describe('getHotels', () => {
  it('encodes the city and preserves the authenticated request options', async () => {
    cookieStore.get.mockReturnValue({ value: 'abc' });
    const fetchMock = mockFetch(json([]));
    await getHotels('A & B');
    const [url, options] = fetchMock.mock.calls[0];
    expect(url).toMatch(/\/hotels\?city=A\+%26\+B$/);
    expect(new Headers(options.headers).get('Authorization')).toBe('Bearer abc');
    expect(options.next).toEqual({ revalidate: 60 });
  });

  it('requests the unfiltered catalogue without a city', async () => {
    cookieStore.get.mockReturnValue(undefined);
    const fetchMock = mockFetch(json([]));
    await getHotels();
    expect(fetchMock.mock.calls[0][0]).toMatch(/\/hotels$/);
    expect(new Headers(fetchMock.mock.calls[0][1].headers).has('Authorization')).toBe(false);
  });
});
