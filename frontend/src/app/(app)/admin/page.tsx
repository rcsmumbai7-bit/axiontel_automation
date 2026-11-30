"use client";
import { useMemo, useState } from "react";
import { api, useApi } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dateTime } from "@/lib/format";
import { Stat } from "@/components/charts";
import { Badge, Button, Card, Col, DataTable, Empty, Input, Load, Modal, Page, Problem, Select, useUi } from "@/components/ui";

type W = { id: number; name: string; status: string; created_at: string; plan: string; sub_status: string; message_limit: number; contact_limit: number; member_limit: number; members: number; contacts: number; messages: number };
type Job = { id: number; job_type: string; workspace_id: number | null; retry_count: number; last_error: string | null; updated_at: string };
type O = { workspaces: number; users: number; queue: { status: string; n: number }[]; oldest_pending: string | null; failed_jobs: Job[]; webhooks: { status: string; n: number; last_at: string }[] };
const jobCols: Col<Job>[] = [{ head: "Job", cell: (j) => `${j.job_type} #${j.id}` }, { head: "Workspace", cell: (j) => j.workspace_id }, { head: "Tries", cell: (j) => j.retry_count + 1 }, { head: "Error", cell: (j) => j.last_error }, { head: "When", cell: (j) => dateTime(j.updated_at) }];

function Edit({ w, close, done }: { w: W; close: () => void; done: () => void }) {
  const [f, setF] = useState(w);
  const { run } = useUi();
  return (
    <Modal title={w.name} onClose={close}>
      <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (await run(() => api(`/admin/workspaces/${w.id}`, { method: "PUT", body: f }), "Workspace saved")) done(); }}>
        <Select label="Workspace" value={f.status} onChange={(e) => setF({ ...f, status: e.target.value })} options={[["active", "Active"], ["suspended", "Suspended"]]} />
        <Input label="Plan" required maxLength={40} value={f.plan} onChange={(e) => setF({ ...f, plan: e.target.value })} />
        <Select label="Subscription" value={f.sub_status} onChange={(e) => setF({ ...f, sub_status: e.target.value })} options={[["trialing", "Trialing"], ["active", "Active"], ["past_due", "Past due"], ["cancelled", "Cancelled (sending blocked)"]]} />
        {(["message_limit", "contact_limit", "member_limit"] as const).map((k) => <Input key={k} label={{ message_limit: "Messages per month", contact_limit: "Contacts", member_limit: "Team members" }[k]} type="number" min={0} required value={f[k]} onChange={(e) => setF({ ...f, [k]: Number(e.target.value) })} />)}
        <Button type="submit">Save</Button>
      </form>
    </Modal>
  );
}

export default function Admin() {
  const { me } = useAuth();
  const ok = !!me?.user.is_super_admin;
  const o = useApi<O>(ok ? "/admin/overview" : null, 15000);
  const ws = useApi<W[]>(ok ? "/admin/workspaces" : null);
  const [edit, setEdit] = useState<W | null>(null);
  const cols = useMemo<Col<W>[]>(() => [
    { head: "Workspace", cell: (w) => <button className="font-medium text-brand-ink hover:underline" onClick={() => setEdit(w)}>{w.name}</button> },
    { head: "Status", cell: (w) => <Badge status={w.status} /> }, { head: "Plan", cell: (w) => w.plan }, { head: "Subscription", cell: (w) => <Badge status={w.sub_status} /> },
    { head: "Messages", cell: (w) => `${w.messages} / ${w.message_limit}` }, { head: "Contacts", cell: (w) => `${w.contacts} / ${w.contact_limit}` }, { head: "Members", cell: (w) => `${w.members} / ${w.member_limit}` },
    { head: "Created", cell: (w) => dateTime(w.created_at) },
  ], []);
  if (!ok) return <Problem error="This page is for platform administrators." />;
  const n = (s: string) => o.data?.queue.find((x) => x.status === s)?.n ?? 0;
  return (
    <Page title="Platform admin">
      <Load q={o}>{(d) => <><div className="grid grid-cols-2 gap-3 md:grid-cols-5"><Stat name="Workspaces" value={d.workspaces} /><Stat name="Users" value={d.users} /><Stat name="Jobs waiting" value={n("pending")} note={d.oldest_pending ? `Next due ${dateTime(d.oldest_pending)}` : undefined} /><Stat name="Jobs failed" value={n("failed")} /><Stat name="Webhooks" value={d.webhooks.reduce((a, x) => a + x.n, 0)} note={d.webhooks.map((x) => `${x.n} ${x.status}`).join(", ")} /></div>
        <Card title="Failed jobs">{d.failed_jobs.length ? <DataTable cols={jobCols} rows={d.failed_jobs} /> : <Empty title="None" />}</Card></>}</Load>
      <Card title="Workspaces"><Load q={ws}>{(d) => <DataTable cols={cols} rows={d} />}</Load></Card>
      {edit && <Edit w={edit} close={() => setEdit(null)} done={() => { setEdit(null); ws.reload(); }} />}
    </Page>
  );
}
