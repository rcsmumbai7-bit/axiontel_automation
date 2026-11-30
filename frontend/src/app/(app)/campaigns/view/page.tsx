"use client";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useState } from "react";
import { api, BASE, useApi } from "@/lib/api";
import { dateTime, pct, phone } from "@/lib/format";
import { Campaign } from "@/lib/types";
import { Stat } from "@/components/charts";
import { Badge, Button, Card, Col, DataTable, Empty, Input, Load, Page, Problem, Skeleton, useUi } from "@/components/ui";

type P = { id: number; name: string; phone: string | null; reason: string | null; error_code: number | null; kind: string };
type D = Campaign & { number: string | null; completed_at: string | null; problems: Omit<P, "id">[] };
const cols: Col<P>[] = [
  { head: "Contact", cell: (p) => p.name || phone(p.phone) },
  { head: "Phone", cell: (p) => phone(p.phone) },
  { head: "Result", cell: (p) => <Badge status={p.kind} /> },
  { head: "Reason", cell: (p) => `${p.reason ?? ""}${p.error_code && p.error_code > 0 ? ` (${p.error_code})` : ""}` },
];

function View() {
  const id = Number(useSearchParams().get("id")) || 0;
  const q = useApi<D>(id ? `/campaigns/${id}` : null, 5000);
  const [at, setAt] = useState("");
  const { run, confirm } = useUi();
  const act = (action: string, x: object = {}) => run(async () => { await api(`/campaigns/${id}/action`, { body: { action, ...x } }); q.reload(); }, "Done");
  if (!id) return <Problem error="Campaign not found" />;
  return (
    <Page title={q.data?.name ?? "Campaign"} sub={q.data && `${q.data.template} from ${q.data.number ?? "WhatsApp"}`} action={<><Link href="/campaigns/" className="inline-flex items-center px-3 text-sm text-mut hover:underline">All campaigns</Link><a className="inline-flex min-h-9 items-center rounded-lg border border-line bg-card px-3.5 text-sm font-medium hover:bg-soft" href={`${BASE}/campaigns/${id}/export`}>Export report</a></>}>
      <Load q={q}>{(c) => {
        const s = c.stats;
        const done = s.total - s.pending - s.queued;
        return (
          <>
            <Card>
              <div className="flex flex-wrap items-end gap-3">
                <div className="flex-1"><Badge status={c.status} />{c.pause_reason && <p className="mt-1 text-sm text-warn">{c.pause_reason}</p>}<p className="mt-1 text-sm text-mut">{c.scheduled_at && !c.started_at && `Scheduled for ${dateTime(c.scheduled_at)}. `}{c.started_at && `Started ${dateTime(c.started_at)}. `}{c.completed_at && `Finished ${dateTime(c.completed_at)}.`}</p></div>
                {["draft", "scheduled"].includes(c.status) && <>
                  <Button onClick={async () => { if (await confirm("Start sending now? Meta charges may apply.", "Start")) act("start"); }}>Start now</Button>
                  <Input label="Or schedule (your local time)" type="datetime-local" value={at} onChange={(e) => setAt(e.target.value)} />
                  <Button kind="ghost" disabled={!at} onClick={() => act("schedule", { scheduled_at: new Date(at).toISOString() })}>Schedule</Button></>}
                {["running", "scheduled"].includes(c.status) && <Button kind="ghost" onClick={() => act("pause")}>Pause</Button>}
                {c.status === "paused" && <Button onClick={() => act("resume")}>Resume</Button>}
                {!["completed", "cancelled"].includes(c.status) && <Button kind="danger" onClick={async () => { if (await confirm("Cancel this campaign? Messages not yet sent will never be sent.", "Cancel campaign")) act("cancel"); }}>Cancel</Button>}
              </div>
              {s.total > 0 && <progress aria-label="Progress" className="mt-4 h-2 w-full accent-[var(--brand)]" value={done} max={s.total} />}
            </Card>
            <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
              <Stat name="Recipients" value={s.total} /><Stat name="Waiting" value={s.pending + s.queued} /><Stat name="Sent" value={s.sent} /><Stat name="Delivered" value={s.delivered} note={pct(s.delivered, s.sent + s.failed)} />
              <Stat name="Read" value={s.read} note={`${pct(s.read, s.delivered)}, a minimum`} /><Stat name="Failed" value={s.failed} /><Stat name="Skipped" value={s.skipped} /><Stat name="Cancelled" value={s.cancelled} />
            </div>
            <Card title="Failed and skipped">{c.problems.length ? <DataTable cols={cols} rows={c.problems.map((p, i) => ({ ...p, id: i }))} /> : <Empty title="None" />}</Card>
          </>
        );
      }}</Load>
    </Page>
  );
}

export default function CampaignView() {
  return <Suspense fallback={<div className="p-6"><Skeleton /></div>}><View /></Suspense>;
}
