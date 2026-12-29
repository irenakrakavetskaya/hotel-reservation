import { afterEach, describe, expect, it, vi } from 'vitest';

afterEach(() => {
  vi.unstubAllEnvs();
  vi.resetModules();
});

describe('formatStayDate', () => {
  it('keeps the calendar day west of UTC', async () => {
    vi.stubEnv('TZ', 'America/Los_Angeles');
    vi.resetModules();
    const { formatStayDate } = await import('../../lib/format');
    expect(formatStayDate('2027-01-05')).toBe('Tue, Jan 5, 2027');
  });

  it('returns an unparseable value unchanged', async () => {
    const { formatStayDate } = await import('../../lib/format');
    expect(formatStayDate('')).toBe('');
  });
});
