import AssistantChat from '../../components/AssistantChat';
import { notFound } from 'next/navigation';

export const dynamic = 'force-dynamic';

export default function AssistantPage() {
  if (process.env.ASSISTANT_ENABLED !== '1') {
    notFound();
  }

  return (
    <main className="page-shell page-shell--compact">
      <header className="page-heading">
        <p className="eyebrow">Hotel Reserve assistant</p>
        <h1>Find a stay that fits.</h1>
        <p className="intro">Ask about hotels, room types, availability, and prices.</p>
      </header>
      <AssistantChat />
    </main>
  );
}
