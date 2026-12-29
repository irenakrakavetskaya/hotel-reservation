import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, customerApi } from '../../lib/api';
import AssistantChat from '../../components/AssistantChat';

const assistantReply = vi.spyOn(customerApi, 'assistantReply');

beforeEach(() => {
  assistantReply.mockReset();
  vi.stubGlobal('crypto', { ...globalThis.crypto, randomUUID: () => 'conversation-id' });
});

describe('AssistantChat', () => {
  it('renders model output as text and links only hotel room paths', async () => {
    assistantReply.mockResolvedValue({ reply: '<img src=x onerror=alert(1)> /hotels/12/room-types/34 https://evil.example/hotels/8/room-types/9' });
    const { container } = render(<AssistantChat />);

    fireEvent.change(screen.getByLabelText('Your question'), { target: { value: 'Find a room' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(await screen.findByText(/<img src=x onerror=alert\(1\)>/)).toBeInTheDocument();
    expect(container.querySelector('img')).toBeNull();
    expect(screen.getByRole('link', { name: '/hotels/12/room-types/34' })).toHaveAttribute('href', '/hotels/12/room-types/34');
    expect(screen.queryByRole('link', { name: '/hotels/8/room-types/9' })).not.toBeInTheDocument();
    expect(assistantReply).toHaveBeenCalledWith('conversation-id', 'Find a room');
  });

  it.each([
    [401, 'Sign in to use the assistant.'],
    [429, 'You have reached the assistant usage limit. Please try again later.'],
    [503, 'The assistant is temporarily unavailable. Please try again.'],
  ])('shows a safe message for HTTP %i', async (status, message) => {
    assistantReply.mockRejectedValue(new ApiError(status, 'internal upstream message'));
    render(<AssistantChat />);

    fireEvent.change(screen.getByLabelText('Your question'), { target: { value: 'Hello' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(await screen.findByText(new RegExp(message.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))).toBeInTheDocument();
    expect(screen.queryByText('internal upstream message')).not.toBeInTheDocument();
    if (status === 401) {
      expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    }
  });

  it('disables sending while the reply is pending and enforces the message length', async () => {
    let finish!: (value: { reply: string }) => void;
    assistantReply.mockReturnValue(new Promise((resolve) => { finish = resolve; }));
    render(<AssistantChat />);
    const input = screen.getByLabelText('Your question');
    const send = screen.getByRole('button', { name: 'Send' });

    expect(input).toHaveAttribute('maxLength', '1000');
    fireEvent.change(input, { target: { value: 'Hello' } });
    fireEvent.click(send);
    expect(send).toBeDisabled();

    finish({ reply: 'Hello there.' });
    await waitFor(() => expect(screen.getByText('Hello there.')).toBeInTheDocument());
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    fireEvent.change(input, { target: { value: 'Next question' } });
    expect(send).toBeEnabled();
  });
});
