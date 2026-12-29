'use client';

import { useRef, useState, type FormEvent, type ReactNode } from 'react';
import Link from 'next/link';
import { ApiError, customerApi } from '../lib/api';

type ChatMessage = {
  role: 'user' | 'assistant';
  content: string;
};

function replyParts(reply: string): ReactNode[] {
  const parts: ReactNode[] = [];
  const hotelPath = /(^|[\s(])(\/hotels\/\d+\/room-types\/\d+)(?=$|[\s),.!?:;])/g;
  let cursor = 0;
  let index = 0;

  for (const match of reply.matchAll(hotelPath)) {
    const start = (match.index ?? 0) + match[1].length;
    const path = match[2];
    parts.push(reply.slice(cursor, start));
    parts.push(<Link href={path} key={`hotel-${index++}`}>{path}</Link>);
    cursor = start + path.length;
  }

  parts.push(reply.slice(cursor));
  return parts;
}

function errorMessage(error: unknown): { message: string; signIn: boolean } {
  if (error instanceof ApiError && error.status === 401) {
    return { message: 'Sign in to use the assistant.', signIn: true };
  }
  if (error instanceof ApiError && error.status === 429) {
    return { message: 'You have reached the assistant usage limit. Please try again later.', signIn: false };
  }
  if (error instanceof ApiError && error.status === 503) {
    return { message: 'The assistant is temporarily unavailable. Please try again.', signIn: false };
  }

  return { message: 'We could not get a reply. Please try again.', signIn: false };
}

export default function AssistantChat() {
  const [draft, setDraft] = useState('');
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<{ message: string; signIn: boolean } | null>(null);
  const conversationId = useRef<string | null>(null);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (pending || !draft.trim()) {
      return;
    }

    conversationId.current ??= window.crypto.randomUUID();
    setPending(true);
    setError(null);
    const message = draft.trim();

    try {
      const result = await customerApi.assistantReply(conversationId.current, message);
      setMessages((current) => [
        ...current,
        { role: 'user', content: message },
        { role: 'assistant', content: result.reply },
      ]);
      setDraft('');
    } catch (requestError) {
      setError(errorMessage(requestError));
    } finally {
      setPending(false);
    }
  }

  return (
    <section className="assistant-chat" aria-label="Hotel assistant chat">
      <p className="assistant-chat__notice">
        AI-generated answers may be inaccurate. Messages are sent to GitHub Copilot and its model provider.
        Do not enter personal or payment details.
      </p>
      <ol className="assistant-chat__messages" aria-live="polite" aria-relevant="additions">
        {messages.map((message, index) => (
          <li className={`assistant-chat__message assistant-chat__message--${message.role}`} key={`${message.role}-${index}`}>
            <strong>{message.role === 'user' ? 'You' : 'Assistant'}</strong>
            <p>{message.role === 'assistant' ? replyParts(message.content) : message.content}</p>
          </li>
        ))}
      </ol>
      {error && (
        <p className="assistant-chat__error" role="alert">
          {error.message} {error.signIn && <Link href="/login">Sign in</Link>}
        </p>
      )}
      {pending && <p className="assistant-chat__pending" role="status">Getting an answer…</p>}
      <form className="assistant-chat__form" onSubmit={submit}>
        <label htmlFor="assistant-message">Your question</label>
        <textarea
          id="assistant-message"
          maxLength={1000}
          value={draft}
          onChange={(event) => setDraft(event.target.value)}
          disabled={pending}
          required
          rows={3}
        />
        <div className="assistant-chat__form-footer">
          <span>{draft.length}/1000</span>
          <button type="submit" disabled={pending || !draft.trim()}>
            {pending ? 'Sending…' : 'Send'}
          </button>
        </div>
      </form>
    </section>
  );
}
