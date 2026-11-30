"use client";
import Link from "next/link";
import { useApi } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { ago, phone } from "@/lib/format";
import { Day, Stats, Totals } from "@/lib/types";
import { ActivityChart, MessageStats, RangePicker, Stat, useRange } from "@/components/charts";
import { Badge, Card, Empty, linkBtn, Load, Page } from "@/components/ui";

type D = {
  range: [string, string]; totals: Totals; daily: Day[]; contacts: number; active_conversations: number; campaigns: number;
  recent_conversations: { id: number; name: string; phone: string | null; last_preview: string; last_message_at: string; unread_count: number }[];
  recent_campaigns: { id: number; name: string; status: string; stats: Stats }[];
  accounts: { id: number; name: string | null; status: string; last_error: string | null }[];
};

export default function Dashboard() {
  const r = useRange();
  const q = useApi<D>(`/dashboard${r.query}`);
  const { can } = useAuth();
  return (
    <Page title="Dashboard" action={<RangePicker r={r} shown={q.data?.range} />}>
      <Load q={q} rows={8}>
        {(d) => (
          <>
            {!d.accounts.some((a) => a.status === "connected") && (
              <Card>
                <div className="flex flex-wrap items-center justify-between gap-3"><p className="text-sm">No WhatsApp account is connected, so messages cannot be sent or received.{!can("admin") && " Ask an admin to connect one."}</p>{can("admin") && <Link className={linkBtn} href="/settings/?tab=whatsapp">Connect WhatsApp</Link>}</div>
              </Card>
            )}
            <MessageStats t={d.totals} />
            <div className="grid gap-3 sm:grid-cols-3">
              <Stat name="Total contacts" value={d.contacts} />
              <Stat name="Active conversations" value={d.active_conversations} />
              <Stat name="Total campaigns" value={d.campaigns} />
            </div>
            <div className="grid gap-5 lg:grid-cols-3">
              <Card title="Message activity" className="lg:col-span-2"><ActivityChart data={d.daily} /></Card>
              <Card title="WhatsApp accounts">
                {!d.accounts.length && <Empty title="None connected" />}
                <ul className="space-y-3">
                  {d.accounts.map((a) => <li key={a.id} className="text-sm"><span className="flex justify-between gap-2"><span className="truncate">{a.name || "WhatsApp account"}</span><Badge status={a.status} /></span>{a.last_error && <span className="text-xs text-bad">{a.last_error}</span>}</li>)}
                </ul>
              </Card>
            </div>
            <div className="grid gap-5 lg:grid-cols-2">
              <Card title="Recent conversations">
                {!d.recent_conversations.length && <Empty title="No conversations yet" />}
                <ul>
                  {d.recent_conversations.map((c) => (
                    <li key={c.id}><Link href={`/inbox/?id=${c.id}`} className="flex justify-between gap-3 rounded-lg px-2 py-2 text-sm hover:bg-soft"><span className="min-w-0"><span className="block truncate font-medium">{c.name || phone(c.phone)}</span><span className="block truncate text-mut">{c.last_preview}</span></span><span className="text-xs text-mut">{ago(c.last_message_at)}</span></Link></li>
                  ))}
                </ul>
              </Card>
              <Card title="Recent campaigns">
                {!d.recent_campaigns.length && <Empty title="No campaigns yet" />}
                <ul>
                  {d.recent_campaigns.map((c) => (
                    <li key={c.id} className="flex items-center justify-between gap-3 px-2 py-2 text-sm"><span className="min-w-0"><span className="block truncate font-medium">{c.name}</span><span className="text-mut">{c.stats.sent} sent, {c.stats.delivered} delivered, {c.stats.read} read</span></span><Badge status={c.status} /></li>
                  ))}
                </ul>
              </Card>
            </div>
          </>
        )}
      </Load>
    </Page>
  );
}
