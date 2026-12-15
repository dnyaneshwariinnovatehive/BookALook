'use client';

import { FormEvent, useEffect, useState } from 'react';
import { Button, Card, Field, PageHeader, useConfirm } from '@/components/admin/ui';

type Decision = 'approved' | 'rejected';
type Status = 'pending' | Decision;
type DeletionRequest = {
  id: string;
  salon_id: string | null;
  enquiry_id: string | null;
  local_draft_id: string | null;
  salon_name: string;
  collaborator_name: string;
  reason: string;
  review_note: string | null;
  status: Status;
  created_at: string;
};
type Results = { data: DeletionRequest[]; last_page: number };
const base = '/api/proxy/superadmin/salon-deletion-requests';

async function request<T>(path: string, options?: RequestInit): Promise<T> {
  const response = await fetch(path, { cache: 'no-store', ...options });
  const result = await response.json();
  if (!response.ok) throw new Error(result.message || 'Could not load deletion requests.');
  return result;
}

export default function SalonDeletionRequestsPage() {
  const [status, setStatus] = useState<Status>('pending');
  const [page, setPage] = useState(1);
  const [results, setResults] = useState<Results>();
  const [revision, setRevision] = useState(0);
  const [error, setError] = useState('');
  const [selected, setSelected] = useState<DeletionRequest>();
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirm, confirmDialog] = useConfirm();

  useEffect(() => {
    const controller = new AbortController();
    request<Results>(`${base}?status=${status}&page=${page}`, { signal: controller.signal })
      .then((result) => {
        if (page > result.last_page) setPage(result.last_page);
        setResults(result);
      })
      .catch((failure) => {
        if (!controller.signal.aborted) setError(failure.message);
      });
    return () => controller.abort();
  }, [status, page, revision]);

  async function review(decision: Decision) {
    if (!selected || busy || (decision === 'rejected' && !note.trim())) return;
    setBusy(true);
    setError('');
    try {
      if (decision === 'approved' && !await confirm({
        title: 'Permanently delete this salon draft?',
        tone: 'danger',
        body: selected.local_draft_id
          ? 'The collaborator’s device will remove the local draft when it next syncs.'
          : 'The salon draft and linked enquiry will be permanently removed.',
        confirmLabel: 'Approve deletion',
      })) return;
      await request(`${base}/${selected.id}/review`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ decision, note: note.trim() || null }),
      });
      setSelected(undefined);
      setNote('');
      setRevision((value) => value + 1);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Could not review the request.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <PageHeader title="Salon Deletion Requests" />
      <Card>
        <label>
          Status{' '}
          <select value={status} disabled={busy} onChange={(event) => {
            setStatus(event.target.value as Status);
            setPage(1);
            setResults(undefined);
            setSelected(undefined);
            setError('');
          }}>
            <option value="pending">Pending</option>
            <option value="approved">Approved</option>
            <option value="rejected">Declined</option>
          </select>
        </label>{' '}
        <Button disabled={busy} onClick={() => {
          setError('');
          setRevision((value) => value + 1);
        }}>Refresh</Button>
        {error && <p role="alert">{error}</p>}
        {!results && !error && <p>Loading requests…</p>}
        {results?.data.length === 0 && <p>No requests in this view.</p>}
        {results?.data.map((item) => (
          <article key={item.id}>
            <h2>{item.salon_name}</h2>
            <p>{item.collaborator_name} · {item.created_at} UTC</p>
            <p>{item.local_draft_id ? 'Saved on collaborator’s device' : item.salon_id ? 'Submitted salon draft' : 'Assigned enquiry'}</p>
            <p style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{item.reason}</p>
            {item.review_note && <p>{item.review_note}</p>}
            {item.status === 'pending' && (
              <Button disabled={busy} onClick={() => {
                setNote('');
                setError('');
                setSelected(item);
              }}>Review request</Button>
            )}
            <hr />
          </article>
        ))}
        {results && results.last_page > 1 && (
          <p>
            <Button disabled={page <= 1 || busy} onClick={() => setPage(page - 1)}>Previous</Button>
            {' '}Page {page} of {results.last_page}{' '}
            <Button disabled={page >= results.last_page || busy} onClick={() => setPage(page + 1)}>Next</Button>
          </p>
        )}
      </Card>
      {selected && (
        <Card>
          <h2>Review {selected.salon_name}</h2>
          <form onSubmit={(event: FormEvent<HTMLFormElement>) => {
            event.preventDefault();
            void review('approved');
          }}>
            <Field label="Review note" hint="Required when declining the request">
              <textarea value={note} disabled={busy} maxLength={1000} rows={3}
                onChange={(event) => setNote(event.target.value)} />
            </Field>
            <Button type="submit" disabled={busy}>Approve deletion</Button>{' '}
            <Button type="button" disabled={busy || !note.trim()} onClick={() => void review('rejected')}>Decline</Button>
          </form>
        </Card>
      )}
      {confirmDialog}
    </>
  );
}
