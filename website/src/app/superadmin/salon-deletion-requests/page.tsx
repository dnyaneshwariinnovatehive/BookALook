'use client';

import { useEffect, useState } from 'react';
import { Alert, Avatar, Badge, Button, Card, EmptyState, Field, PageHeader, Pagination, Segmented, Skeleton, ui, useConfirm } from '@/components/admin/ui';

import styles from './page.module.css';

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
type Results = { data: DeletionRequest[]; last_page: number; total: number };
const base = '/api/proxy/superadmin/salon-deletion-requests';

async function request<T>(path: string, options?: RequestInit): Promise<T> {
  const response = await fetch(path, { cache: 'no-store', ...options });
  const result = await response.json();
  if (!response.ok) throw new Error(result.message || 'Could not load deletion requests.');
  return result;
}

const labels = { pending: 'Pending', approved: 'Approved', rejected: 'Declined' } as const;
const tones = { pending: 'warning', approved: 'success', rejected: 'danger' } as const;

function impact(item: DeletionRequest) {
  if (item.local_draft_id) return 'The draft will be deleted from the collaborator’s device when it next syncs.';
  if (item.enquiry_id) return 'This permanently deletes the enquiry and any linked salon draft and photos.';
  return 'This permanently deletes the salon draft and its photos.';
}

export default function SalonDeletionRequestsPage() {
  const [status, setStatus] = useState<Status>('pending');
  const [page, setPage] = useState(1);
  const [results, setResults] = useState<Results>();
  const [revision, setRevision] = useState(0);
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');
  const [selected, setSelected] = useState<DeletionRequest>();
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirm, confirmDialog] = useConfirm();

  useEffect(() => {
    const controller = new AbortController();
    request<Results>(`${base}?status=${status}&page=${page}`, { signal: controller.signal })
      .then((result) => {
        if (controller.signal.aborted) return;
        if (page > result.last_page) return setPage(result.last_page);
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
        title: `Approve deletion for ${selected.salon_name}?`,
        tone: 'danger',
        body: impact(selected),
        confirmLabel: 'Approve deletion',
      })) return;
      await request(`${base}/${selected.id}/review`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ decision, note: note.trim() || null }),
      });
      setSuccess(`${selected.salon_name} — deletion request ${labels[decision].toLowerCase()}.`);
      setResults(undefined);
      setSelected(undefined);
      setNote('');
      setRevision((value) => value + 1);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Could not review the request.');
    } finally {
      setBusy(false);
    }
  }

  function resetView(nextStatus = status, nextPage = page) {
    setStatus(nextStatus);
    setPage(nextPage);
    setSelected(undefined);
    setNote('');
    setError('');
    setSuccess('');
    setResults(undefined);
    setRevision((value) => value + 1);
  }

  return (
    <>
      <PageHeader
        title="Salon deletion requests"
        subtitle="Review collaborator requests to remove unpublished salons, enquiries and drafts."
        actions={<Button variant="secondary" icon="refresh" disabled={busy || (!results && !error)}
          onClick={() => resetView()}>Refresh</Button>}
      />
      <div className={styles.stack}>
        {success && <Alert tone="success" onClose={() => setSuccess('')}>{success}</Alert>}
        <Card>
          <div className={styles.toolbar}>
            <fieldset disabled={busy} className={styles.filters}>
              <Segmented<Status> ariaLabel="Filter by request status"
                options={(Object.keys(labels) as Status[]).map(value => ({ value, label: labels[value] }))}
                value={status} onChange={value => { if (value !== status) resetView(value, 1); }} />
            </fieldset>
            {results && <span role="status">{results.total} {results.total === 1 ? 'request' : 'requests'} · Newest first</span>}
          </div>
          {!results && (error ? (
            <div className={styles.stack} style={{ padding: 20 }}>
              <Alert tone="error">{error}</Alert>
              <div><Button variant="secondary" onClick={() => resetView()}>Try again</Button></div>
            </div>
          ) : (
            <div className={styles.row} role="status" aria-label="Loading requests">
              <Skeleton width="36%" height={20} /><Skeleton width="60%" /><Skeleton height={54} />
            </div>
          ))}
          {results?.data.length === 0 && (
            <EmptyState icon={status === 'pending' ? 'approval' : 'history'}
              title={status === 'pending' ? 'No requests awaiting review' : `No ${labels[status].toLowerCase()} requests`}
              hint={status === 'pending' ? 'New deletion requests from collaborators will appear here.' : 'Requests move here after a decision is made.'} />
          )}
          {results?.data.map(item => {
            const open = selected?.id === item.id;
            return (
              <article key={item.id} className={styles.row} data-open={open}>
                <div className={styles.header}>
                  <Avatar name={item.salon_name} tone="accent" size={42} />
                  <div className={styles.identity}>
                    <div className={styles.title}>
                      <h2>{item.salon_name}</h2>
                      <Badge tone={tones[item.status]}>{labels[item.status]}</Badge>
                    </div>
                    <div className={styles.meta}>
                      <span>Requested by <strong>{item.collaborator_name}</strong></span>
                      <span>{item.created_at}</span>
                      <span>{item.local_draft_id ? 'On collaborator’s device' : item.salon_id ? 'Submitted salon draft' : 'Assigned enquiry'}</span>
                    </div>
                  </div>
                  {item.status === 'pending' && !open && (
                    <Button variant="soft" icon="approval" disabled={busy} onClick={() => {
                      setSelected(item);
                      setNote('');
                      setError('');
                      setSuccess('');
                    }}>Review request</Button>
                  )}
                </div>
                <div className={styles.details}>
                  <div><h3>Reason for deletion</h3><p>{item.reason}</p></div>
                  {item.review_note && <div><h3>Review note</h3><p>{item.review_note}</p></div>}
                </div>
                {open && (
                  <div className={styles.stack}>
                    <Alert tone="warning">{impact(item)}</Alert>
                    <Field label="Review note" hint="Required to decline. Optional for approval.">
                      <textarea className={ui.control} autoFocus value={note} disabled={busy} maxLength={1000}
                        rows={3} placeholder="Explain your decision to the collaborator"
                        onChange={event => setNote(event.target.value)} />
                    </Field>
                    {error && <Alert tone="error">{error}</Alert>}
                    <div className={styles.actions}>
                      <Button variant="ghost" disabled={busy} onClick={() => {
                        setSelected(undefined);
                        setError('');
                      }}>Cancel</Button>
                      <Button variant="secondary" disabled={busy || !note.trim()} onClick={() => void review('rejected')}>Decline</Button>
                      <Button variant="danger" icon="trash" disabled={busy} onClick={() => void review('approved')}>Approve deletion</Button>
                    </div>
                  </div>
                )}
              </article>
            );
          })}
          {results && <Pagination page={page} lastPage={results.last_page} total={results.total}
            noun="requests" disabled={busy} onChange={value => resetView(status, value)} />}
        </Card>
      </div>
      {confirmDialog}
    </>
  );
}
