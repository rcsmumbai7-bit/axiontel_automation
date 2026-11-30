"use client";
import { useState } from "react";
import { Bar, BarChart, CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { daysBack, isoDay } from "@/lib/format";
import { Day, Totals } from "@/lib/types";
import { pct } from "@/lib/format";
import { Button, inputCls } from "./ui";

const tip = { contentStyle: { background: "var(--card)", border: "1px solid var(--line)", borderRadius: 8, color: "var(--ink)", fontSize: 12 } };
const axis = { tick: { fill: "var(--mut)", fontSize: 11 }, tickLine: false, axisLine: false };
const short = (d: string) => d.slice(5);

export function ActivityChart({ data }: { data: Day[] }) {
  return (
    <div className="h-64" role="img" aria-label={`Messages per day. ${data.reduce((a, d) => a + d.sent, 0)} sent and ${data.reduce((a, d) => a + d.received, 0)} received.`}>
      <ResponsiveContainer>
        <LineChart data={data} margin={{ left: -20, right: 8, top: 8 }}>
          <CartesianGrid vertical={false} stroke="var(--line)" />
          <XAxis dataKey="date" tickFormatter={short} {...axis} minTickGap={24} />
          <YAxis allowDecimals={false} {...axis} />
          <Tooltip {...tip} />
          <Legend wrapperStyle={{ fontSize: 12 }} />
          <Line name="Sent" dataKey="sent" stroke="var(--brand)" strokeWidth={2} dot={false} isAnimationActive={false} />
          <Line name="Received" dataKey="received" stroke="#1a9fd8" strokeWidth={2} strokeDasharray="5 3" dot={false} isAnimationActive={false} />
        </LineChart>
      </ResponsiveContainer>
    </div>
  );
}
export function GrowthChart({ data }: { data: Day[] }) {
  return (
    <div className="h-64" role="img" aria-label={`${data.reduce((a, d) => a + d.contacts, 0)} new contacts in this period.`}>
      <ResponsiveContainer>
        <BarChart data={data} margin={{ left: -20, right: 8, top: 8 }}>
          <CartesianGrid vertical={false} stroke="var(--line)" />
          <XAxis dataKey="date" tickFormatter={short} {...axis} minTickGap={24} />
          <YAxis allowDecimals={false} {...axis} />
          <Tooltip {...tip} cursor={{ fill: "var(--soft)" }} />
          <Bar name="New contacts" dataKey="contacts" fill="var(--brand)" radius={[4, 4, 0, 0]} isAnimationActive={false} />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

export function Stat({ name, value, note }: { name: string; value: React.ReactNode; note?: string }) {
  return (
    <div className="rounded-xl border border-line bg-card p-4 shadow-sm">
      <p className="text-xs text-mut">{name}</p>
      <p className="mt-1 text-2xl font-semibold tabular-nums">{typeof value === "number" ? value.toLocaleString() : value}</p>
      {note && <p className="mt-0.5 text-xs text-mut">{note}</p>}
    </div>
  );
}
export function MessageStats({ t }: { t: Totals }) {
  return (
    <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
      <Stat name="Total messages" value={t.total} />
      <Stat name="Sent" value={t.sent} note="Accepted by Meta" />
      <Stat name="Received" value={t.received} />
      <Stat name="Delivered" value={t.delivered} note={`${pct(t.delivered, t.sent + t.failed)} confirmed`} />
      <Stat name="Read" value={t.read} note={`${pct(t.read, t.delivered)}, a minimum`} />
      <Stat name="Failed" value={t.failed} note={t.unconfirmed ? `plus ${t.unconfirmed} unconfirmed` : undefined} />
    </div>
  );
}

export function useRange(days = 7) {
  const [range, set] = useState({ from: "", to: "" });
  const [n, setN] = useState(days);
  // Empty dates let the server pick "today" in the workspace timezone.
  const query = range.from && range.to ? `?from=${range.from}&to=${range.to}` : "";
  return { range, query, n, preset: (d: number) => { setN(d); set({ from: daysBack(d - 1), to: isoDay(new Date()) }); }, pick: (r: typeof range) => { setN(0); set(r); } };
}
export function RangePicker({ r, shown }: { r: ReturnType<typeof useRange>; shown?: [string, string] }) {
  const [from, to] = [r.range.from || shown?.[0] || "", r.range.to || shown?.[1] || ""];
  return (
    <div className="flex flex-wrap items-center gap-2">
      {([[7, "Week"], [30, "Month"], [90, "90 days"]] as const).map(([d, t]) => <Button key={d} kind={r.n === d ? "primary" : "ghost"} aria-pressed={r.n === d} onClick={() => r.preset(d)}>{t}</Button>)}
      <input aria-label="From" type="date" max={to} value={from} onChange={(e) => e.target.value && r.pick({ from: e.target.value, to })} className={`${inputCls} !w-auto`} />
      <input aria-label="To" type="date" min={from} value={to} onChange={(e) => e.target.value && r.pick({ from, to: e.target.value })} className={`${inputCls} !w-auto`} />
    </div>
  );
}
