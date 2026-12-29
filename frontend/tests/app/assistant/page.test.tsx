import { beforeEach, describe, expect, it, vi } from 'vitest';
import AssistantPage from '../../../app/assistant/page';

const { notFound } = vi.hoisted(() => ({ notFound: vi.fn(() => { throw new Error('not found'); }) }));
vi.mock('next/navigation', () => ({ notFound }));

beforeEach(() => {
  vi.stubEnv('ASSISTANT_ENABLED', '0');
  notFound.mockClear();
});

describe('AssistantPage', () => {
  it('is unavailable while the optional feature is disabled', () => {
    expect(() => AssistantPage()).toThrow('not found');
    expect(notFound).toHaveBeenCalledOnce();
  });

  it('renders when the optional feature is enabled', () => {
    vi.stubEnv('ASSISTANT_ENABLED', '1');
    expect(AssistantPage()).toBeTruthy();
    expect(notFound).not.toHaveBeenCalled();
  });
});
