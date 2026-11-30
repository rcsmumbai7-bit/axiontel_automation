"use client";
import { BASE, useApi } from "@/lib/api";
import { pct } from "@/lib/format";
import { Day, Stats, Totals } from "@/lib/types";
import { ActivityChart, GrowthChart, MessageStats, RangePicker, Stat, useRange } from "@/components/charts";
import { Badge, Card, Col, DataTable, Empty, Load, Page } from "@/components/ui";

type Agent = { id: number; name: string; sent: number; conversations: number; assigned: number };
type Camp = { id: number; name: string; status: string; stats: Stats };
type D = { range: [string, string]; totals: Totals; daily: Day[]; campaigns: Camp[]; agents: Omit<Agent, "id">[] };

const campCols: Col<Camp>[] = [
  { head: "Campaign", cell: (c) => c.name },
  { head: "Status", cell: (c) => <Badge status={c.status} /> },
  { head: "Sent", cell: (c) => c.stats.sent },
  { head: "Delivered", cell: (c) => pct(c.stats.delivered, c.stats.sent + c.stats.failed) },
  { head: "Read", cell: (c) => pct(c.stats.read, c.stats.delivered) },
  { head: "Failed", cell: (c) => c.stats.failed },
];
const agentCols: Col<Agent>[] = [
  { head: "Agent", cell: (a) => a.name },
  { head: "Messages sent", cell: (a) => a.sent },
  { head: "Conversations handled", cell: (a) => a.conversations },
  { head: "Open now", cell: (a) => a.assigned },
];

export default function Analytics() {
  const r = useRange();
  const q = useApi<D>(`/analytics${r.query}`);
  return (
    <Page title="Analytics" action={<><RangePicker r={r} shown={q.data?.range} /><a className="inline-flex min-h-9 items-center rounded-lg border border-line bg-card px-3.5 text-sm font-medium hover:bg-soft" href={`${BASE}/analytics/export${r.query}`}>Export CSV</a></>}>
      <Load q={q} rows={8}>
        {(d) => (
          <>
            <MessageStats t={d.totals} />
            <div className="grid gap-3 sm:grid-cols-3">
              <Stat name="Delivery rate" value={pct(d.totals.delivered, d.totals.sent + d.totals.failed)} note="Confirmed by WhatsApp receipts" />
              <Stat name="Read rate" value={pct(d.totals.read, d.totals.delivered)} note="Estimated minimum: customers can turn read receipts off" />
              <Stat name="Failure rate" value={pct(d.totals.failed, d.totals.sent + d.totals.failed)} note="Confirmed. Messages with no answer from Meta are listed as unconfirmed" />
            </div>
            <div className="grid gap-5 lg:grid-cols-2">
              <Card title="Message volume"><ActivityChart data={d.daily} /></Card>
              <Card title="Contact growth"><GrowthChart data={d.daily} /></Card>
            </div>
            <Card title="Campaigns">{d.campaigns.length ? <DataTable cols={campCols} rows={d.campaigns} /> : <Empty title="No campaigns started in this period" />}</Card>
            <Card title="Agent performance"><DataTable cols={agentCols} rows={d.agents.map((a, id) => ({ ...a, id }))} /></Card>
          </>
        )}
      </Load>
    </Page>
  );
}
