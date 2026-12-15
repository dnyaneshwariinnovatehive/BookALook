'use client';

import { FormEvent, useEffect, useState } from 'react';
import { Card, PageHeader, Button, formatINR } from '@/components/admin/ui';

const statuses = {
  open: 'Open',
  in_review: 'In review',
  escalated: 'Escalated',
  resolved: 'Resolved',
  declined: 'Declined',
  closed: 'Closed',
};
type Status = keyof typeof statuses;
type Ticket = {
  id: string;
  appointment_id: string;
  appointment_date: string;
  customer_name: string | null;
  salon_name: string;
  status: Status;
};
type TicketDetail = Ticket & {
  allowed_statuses: Status[];
  messages: { id: number; author_role: string; body: string; status: Status | null; created_at: string }[];
  payment_refunds: { amount: string | number; status: string }[];
};
type Results = { data: Ticket[]; last_page: number };
const roles: Record<string, string> = { customer: 'Customer', salon: 'Salon', superadmin: 'BookALook support' };
const base = '/api/proxy/superadmin/refund-tickets';

async function request<T>(url: string, options?: RequestInit): Promise<T> {
  const response = await fetch(url, { cache: 'no-store', ...options });
  const result = await response.json();
  if (!response.ok) throw new Error(result.message || 'Unable to load refund tickets.');
  return result;
}

export default function RefundTicketsPage() {
  const [filter, setFilter] = useState('');
  const [page, setPage] = useState(1);
  const [results, setResults] = useState<Results>();
  const [selected, setSelected] = useState<string>();
  const [ticket, setTicket] = useState<TicketDetail>();
  const [message, setMessage] = useState('');
  const [status, setStatus] = useState('');
  const [refresh, setRefresh] = useState(0);
  const [listError, setListError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    const params = new URLSearchParams({ page: String(page) });
    if (filter) params.set('status', filter);
    request<Results>(`${base}?${params}`, { signal: controller.signal })
      .then((result) => {
        setListError('');
        setResults(result);
      })
      .catch((error) => {
        if (!controller.signal.aborted) setListError(error.message);
      });
    return () => controller.abort();
  }, [filter, page, refresh]);

  useEffect(() => {
    if (!selected) return;
    const controller = new AbortController();
    request<{ ticket: TicketDetail }>(`${base}/${selected}`, { signal: controller.signal })
      .then((result) => setTicket(result.ticket))
      .catch((error) => {
        if (!controller.signal.aborted) setDetailError(error.message);
      });
    return () => controller.abort();
  }, [selected, refresh]);

  function select(id: string) {
    if (selected === id) return;
    setSelected(id);
    setTicket(undefined);
    setMessage('');
    setStatus('');
    setDetailError('');
  }

  async function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!ticket || busy || !message.trim()) return;
    setBusy(true);
    setDetailError('');
    try {
      const updated = await request<{ ticket: TicketDetail }>(`${base}/${ticket.id}/reply`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message: message.trim(), status: status || null }),
      });
      setTicket(updated.ticket);
      setMessage('');
      setStatus('');
      setRefresh((current) => current + 1);
    } catch (error) {
      setDetailError(error instanceof Error ? error.message : 'Could not send update.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <PageHeader title="Refund tickets" />
      <Card>
        <label>
          Status{' '}
          <select value={filter} onChange={(event) => {
            setFilter(event.target.value);
            setPage(1);
            setResults(undefined);
          }}>
            <option value="">All tickets</option>
            {Object.entries(statuses).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        </label>{' '}
        <Button onClick={() => setRefresh((current) => current + 1)} disabled={busy}>Refresh</Button>
        {listError && <p role="alert">{listError}</p>}
        {!results && !listError && <p>Loading tickets…</p>}
        {results?.data.length === 0 && <p>No tickets found.</p>}
        {results && results.data.length > 0 && (
          <table>
            <thead><tr><th>Salon</th><th>Customer</th><th>Booking date</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>{results.data.map((item) => (
              <tr key={item.id}>
                <td>{item.salon_name}</td><td>{item.customer_name || 'Customer'}</td>
                <td>{item.appointment_date}</td><td>{statuses[item.status]}</td>
                <td><Button disabled={busy} onClick={() => select(item.id)}>View ticket</Button></td>
              </tr>
            ))}</tbody>
          </table>
        )}
        {results && results.last_page > 1 && (
          <p>
            <Button disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
            {' '}Page {page} of {results.last_page}{' '}
            <Button disabled={page >= results.last_page} onClick={() => setPage(page + 1)}>Next</Button>
          </p>
        )}
      </Card>
      {selected && (
        <Card>
          {detailError && <p role="alert">{detailError}</p>}
          {!ticket && !detailError && <p>Loading conversation…</p>}
          {ticket && (
            <>
              <h2>{ticket.salon_name} · {statuses[ticket.status]}</h2>
              <p>{ticket.customer_name || 'Customer'} · Booking {ticket.appointment_id}</p>
              <h3>Payment refunds</h3>
              {ticket.payment_refunds.length ? (
                <ul>{ticket.payment_refunds.map((refund, index) => (
                  <li key={index}>{formatINR(Number(refund.amount))} · {refund.status}</li>
                ))}</ul>
              ) : <p>No payment refund recorded.</p>}
              <h3>Conversation</h3>
              {ticket.messages.map((entry) => (
                <article key={entry.id}>
                  <strong>{roles[entry.author_role] || entry.author_role}</strong>
                  {' · '}{entry.created_at} UTC
                  {entry.status && <> · {statuses[entry.status]}</>}
                  <p style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{entry.body}</p>
                </article>
              ))}
              {ticket.status !== 'closed' && (
                <form onSubmit={send}>
                  <label>
                    Update status{' '}
                    <select value={status} disabled={busy} onChange={(event) => setStatus(event.target.value)}>
                      <option value="">Reply only</option>
                      {ticket.allowed_statuses.map((value) => <option key={value} value={value}>{statuses[value]}</option>)}
                    </select>
                  </label>
                  <p><label>Message<br /><textarea rows={3} required maxLength={2000} value={message} disabled={busy}
                    onChange={(event) => setMessage(event.target.value)} /></label></p>
                  <Button type="submit" disabled={busy || !message.trim()}>{busy ? 'Sending…' : 'Send update'}</Button>
                </form>
              )}
            </>
          )}
        </Card>
      )}
    </>
  );
}
