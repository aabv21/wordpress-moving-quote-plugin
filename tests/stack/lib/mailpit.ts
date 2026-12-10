import { env } from './stack.ts';

/** The stack's local inbox (`compose.yaml`'s `mailpit`, web UI and API on loopback). */
const MAILPIT_URL = env.MAILPIT_URL ?? 'http://127.0.0.1:8025';

export interface Mail {
  id: string;
  subject: string;
  to: string[];
}

interface ListResponse {
  messages: { ID: string; Subject: string; To: { Address: string }[] }[];
}

export async function clearMailbox(): Promise<void> {
  const res = await fetch(`${MAILPIT_URL}/api/v1/messages`, { method: 'DELETE' });
  if (!res.ok) throw new Error(`Mailpit refused to clear the inbox: HTTP ${String(res.status)}`);
}

export async function mailbox(): Promise<Mail[]> {
  const res = await fetch(`${MAILPIT_URL}/api/v1/messages`);
  if (!res.ok) throw new Error(`Mailpit's message list answered HTTP ${String(res.status)}`);
  const { messages } = (await res.json()) as ListResponse;
  return messages.map((message) => ({ id: message.ID, subject: message.Subject, to: message.To.map((to) => to.Address) }));
}

export async function mailText(id: string): Promise<string> {
  const res = await fetch(`${MAILPIT_URL}/api/v1/message/${id}`);
  if (!res.ok) throw new Error(`Mailpit's message ${id} answered HTTP ${String(res.status)}`);
  return ((await res.json()) as { Text: string }).Text;
}
