"use client";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useState } from "react";
import { api, useApi } from "@/lib/api";
import { Role, useAuth } from "@/lib/auth";
import { dateTime, label } from "@/lib/format";
import { Member } from "@/lib/types";
import { password } from "@/components/auth-forms";
import { ApiSettings, WhatsAppSettings } from "@/components/whatsapp-settings";
import { Badge, Button, Card, Check, Col, cx, DataTable, Empty, Input, Load, Page, Select, Skeleton, useUi } from "@/components/ui";

const TABS: [string, string, Role][] = [["profile", "Profile", "agent"], ["notifications", "Notifications", "agent"], ["security", "Security", "agent"], ["business", "Business", "admin"], ["team", "Team", "agent"], ["whatsapp", "WhatsApp", "admin"], ["api", "API and webhook", "admin"], ["subscription", "Subscription", "admin"], ["activity", "Activity", "admin"]];
const PREFS = [["message", "New messages in my conversations"], ["assignment", "Conversations assigned to me"], ["campaign", "Campaign updates"], ["template", "Template status changes"], ["automation", "Automation notifications"]] as const;

function Profile() {
  const { me, refresh } = useAuth();
  const [n, setN] = useState(me!.user.name);
  const { run } = useUi();
  return <Card title="Profile"><form className="max-w-sm space-y-4" onSubmit={(e) => { e.preventDefault(); run(async () => { await api("/auth/profile", { method: "PUT", body: { name: n } }); await refresh(); }, "Profile saved"); }}><Input label="Name" required maxLength={120} value={n} onChange={(e) => setN(e.target.value)} /><Input label="Email" value={me!.user.email} disabled /><Button type="submit">Save</Button></form></Card>;
}

function Notifs() {
  const { me, refresh } = useAuth();
  const [p, setP] = useState<Record<string, boolean>>({ ...Object.fromEntries(PREFS.map(([k]) => [k, true])), ...me!.user.notification_prefs });
  const { run } = useUi();
  return <Card title="Notify me about"><div className="space-y-3">{PREFS.map(([k, t]) => <Check key={k} label={t} checked={p[k]} onChange={(e) => setP({ ...p, [k]: e.target.checked })} />)}<Button onClick={() => run(async () => { await api("/auth/profile", { method: "PUT", body: { name: me!.user.name, notification_prefs: p } }); await refresh(); }, "Preferences saved")}>Save</Button></div></Card>;
}

type Sess = { id: number; ip: string; user_agent: string; last_seen_at: string; current: boolean };
function Security() {
  const q = useApi<Sess[]>("/auth/sessions");
  const [cur, setCur] = useState("");
  const [pw, setPw] = useState("");
  const { run } = useUi();
  const bad = pw ? password.safeParse(pw).error?.issues[0].message : undefined;
  return (
    <div className="space-y-5">
      <Card title="Change password"><form className="max-w-sm space-y-4" onSubmit={(e) => { e.preventDefault(); run(async () => { await api("/auth/password", { method: "PUT", body: { current: cur, password: pw } }); setCur(""); setPw(""); q.reload(); }, "Password changed. Other devices were signed out."); }}><Input label="Current password" type="password" autoComplete="current-password" required value={cur} onChange={(e) => setCur(e.target.value)} /><Input label="New password" type="password" autoComplete="new-password" required error={bad} value={pw} onChange={(e) => setPw(e.target.value)} /><Button type="submit" disabled={!!bad}>Change password</Button></form></Card>
      <Card title="Signed-in devices"><Load q={q}>{(d) => <ul className="space-y-3">{d.map((s) => <li key={s.id} className="flex items-center justify-between gap-3 text-sm"><span className="min-w-0"><span className="block truncate">{s.user_agent || "Unknown device"}</span><span className="text-mut">{s.ip}, active {dateTime(s.last_seen_at)}</span></span>{s.current ? <Badge status="active">This device</Badge> : <Button kind="ghost" onClick={() => run(async () => { await api(`/auth/sessions/${s.id}`, { method: "DELETE" }); q.reload(); }, "Signed out")}>Sign out</Button>}</li>)}</ul>}</Load></Card>
    </div>
  );
}

type W = { name: string; industry: string | null; website: string | null; email: string | null; phone: string | null; address: string | null; timezone: string; default_country_code: string; business_hours: Record<string, [string, string]> };
const DAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
function BusinessForm({ w }: { w: W }) {
  const [f, setF] = useState(w);
  const { run } = useUi();
  const { refresh } = useAuth();
  const on = (k: keyof W) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  const h = f.business_hours;
  const zones = Intl.supportedValuesOf("timeZone").map((z) => (z === "Asia/Calcutta" ? "Asia/Kolkata" : z));
  return (
    <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); run(async () => { await api("/workspace", { method: "PUT", body: { ...f, industry: f.industry ?? "", website: f.website ?? "", email: f.email ?? "", phone: f.phone ?? "", address: f.address ?? "" } }); await refresh(); }, "Business saved"); }}>
      <Card title="Business and workspace"><div className="grid gap-4 sm:grid-cols-2">
        <Input label="Name" required maxLength={120} value={f.name} onChange={on("name")} /><Input label="Industry" value={f.industry ?? ""} onChange={on("industry")} />
        <Input label="Website" type="url" value={f.website ?? ""} onChange={on("website")} /><Input label="Email" type="email" value={f.email ?? ""} onChange={on("email")} />
        <Input label="Phone" value={f.phone ?? ""} onChange={on("phone")} /><Input label="Address" value={f.address ?? ""} onChange={on("address")} />
        <Select label="Timezone" value={f.timezone} onChange={on("timezone")} options={[...new Set([f.timezone, ...zones])].map((z) => [z, z] as const)} />
        <Input label="Default country code" hint="Added to 10-digit numbers" pattern="[1-9][0-9]{0,3}" value={f.default_country_code} onChange={on("default_country_code")} />
      </div></Card>
      <Card title="Business hours"><p className="mb-3 text-sm text-mut">Used by automations. With no days selected you are always open.</p><div className="space-y-2">{DAYS.map((d, i) => {
        const k = String(i + 1);
        const set = (v: [string, string] | null) => { const n = { ...h }; if (v) n[k] = v; else delete n[k]; setF({ ...f, business_hours: n }); };
        return <div key={k} className="flex flex-wrap items-center gap-3"><span className="w-32"><Check label={d} checked={!!h[k]} onChange={(e) => set(e.target.checked ? ["09:00", "18:00"] : null)} /></span>{h[k] && <><input aria-label={`${d} opens`} type="time" required value={h[k][0]} onChange={(e) => set([e.target.value, h[k][1]])} className="rounded-lg border border-line bg-card px-2 py-1 text-sm" /><input aria-label={`${d} closes`} type="time" required value={h[k][1]} onChange={(e) => set([h[k][0], e.target.value])} className="rounded-lg border border-line bg-card px-2 py-1 text-sm" /></>}</div>;
      })}</div></Card>
      <Button type="submit">Save</Button>
    </form>
  );
}
function Business() {
  const q = useApi<W>("/workspace");
  return <Load q={q}>{(w) => <BusinessForm w={w} />}</Load>;
}

function Team() {
  const { can, me } = useAuth();
  const q = useApi<{ members: Member[]; invitations: { id: number; email: string; role: string; expires_at: string }[] }>("/members");
  const [email, setEmail] = useState("");
  const [role, setRole] = useState("agent");
  const { run, confirm } = useUi();
  const roles = ([["agent", "Agent"], ["manager", "Manager"], ["admin", "Admin"]] as const).filter(([r]) => r !== "admin" || can("owner"));
  const editable = (m: Member) => can("admin") && m.role !== "owner" && (m.role !== "admin" || can("owner")) && m.id !== me!.user.id;
  return (
    <div className="space-y-5">
      <Card title="Members"><Load q={q}>{(d) => <ul className="space-y-3">{d.members.map((m) => (
        <li key={m.id} className="flex flex-wrap items-center gap-3 text-sm"><span className="min-w-0 flex-1"><span className="block font-medium">{m.name}</span><span className="text-mut">{m.email}</span></span>
          {editable(m) ? <><select aria-label={`Role of ${m.name}`} className="rounded-lg border border-line bg-card px-2 py-1" value={m.role} onChange={(e) => run(async () => { await api(`/members/${m.id}`, { method: "PUT", body: { role: e.target.value } }); q.reload(); }, "Role changed")}>{roles.map(([r, t]) => <option key={r} value={r}>{t}</option>)}</select><Button kind="plain" onClick={async () => { if (await confirm(`Remove ${m.name} from this workspace?`, "Remove")) run(async () => { await api(`/members/${m.id}`, { method: "DELETE" }); q.reload(); }, "Member removed"); }}>Remove</Button></> : <Badge>{label(m.role)}</Badge>}
        </li>))}</ul>}</Load></Card>
      {can("admin") && <Card title="Invite someone">
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); run(async () => { await api("/invitations", { body: { email, role } }); setEmail(""); q.reload(); }, "Invitation sent"); }}><Input label="Email" type="email" required value={email} onChange={(e) => setEmail(e.target.value)} /><Select label="Role" value={role} onChange={(e) => setRole(e.target.value)} options={roles} /><Button type="submit">Send invitation</Button></form>
        <ul className="mt-4 space-y-2">{q.data?.invitations.map((i) => <li key={i.id} className="flex items-center justify-between text-sm"><span>{i.email} <span className="text-mut">{label(i.role)}, expires {dateTime(i.expires_at)}</span></span><Button kind="plain" onClick={() => run(async () => { await api(`/invitations/${i.id}`, { method: "DELETE" }); q.reload(); }, "Invitation cancelled")}>Cancel</Button></li>)}</ul>
      </Card>}
    </div>
  );
}

type Sub = { plan: string; status: string; message_limit: number; contact_limit: number; member_limit: number; period_ends_at: string | null; messages_used: number; contacts_used: number; members_used: number };
function Subscription() {
  const q = useApi<Sub>("/subscription");
  return <Card title="Subscription"><Load q={q}>{(s) => <div className="space-y-4"><p className="flex items-center gap-2"><span className="font-medium">{label(s.plan)}</span><Badge status={s.status} /></p>{([["Messages this month", s.messages_used, s.message_limit], ["Contacts", s.contacts_used, s.contact_limit], ["Team members and invitations", s.members_used, s.member_limit]] as const).map(([t, a, b]) => <div key={t} className="text-sm"><p className="flex justify-between"><span>{t}</span><span className="tabular-nums">{a.toLocaleString()} of {b.toLocaleString()}</span></p><progress aria-label={t} className="h-2 w-full accent-[var(--brand)]" value={a} max={b || 1} /></div>)}<p className="text-sm text-mut">To change your plan, contact AXIONTEL.</p></div>}</Load></Card>;
}

type Act = { id: number; action: string; detail: string | null; ip: string | null; created_at: string; user_name: string | null };
const actCols: Col<Act>[] = [{ head: "When", cell: (a) => dateTime(a.created_at) }, { head: "Who", cell: (a) => a.user_name ?? "System" }, { head: "Action", cell: (a) => label(a.action) }, { head: "Detail", cell: (a) => a.detail }, { head: "IP", cell: (a) => a.ip }];
function Activity() {
  const q = useApi<Act[]>("/activity");
  return <Card title="Activity log"><Load q={q}>{(d) => d.length ? <DataTable cols={actCols} rows={d} /> : <Empty title="No activity yet" />}</Load></Card>;
}

function Inner() {
  const { can } = useAuth();
  const tabs = TABS.filter((t) => can(t[2]));
  const want = useSearchParams().get("tab");
  const tab = tabs.find((t) => t[0] === want)?.[0] ?? "profile";
  const View = { profile: Profile, notifications: Notifs, security: Security, business: Business, team: Team, whatsapp: WhatsAppSettings, api: ApiSettings, subscription: Subscription, activity: Activity }[tab]!;
  return (
    <Page title="Settings">
      <nav aria-label="Settings" className="flex gap-1 overflow-x-auto border-b border-line">{tabs.map(([k, t]) => <Link key={k} href={`/settings/?tab=${k}`} aria-current={tab === k ? "page" : undefined} className={cx("-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm", tab === k ? "border-brand font-medium text-brand-ink" : "border-transparent text-mut hover:text-ink")}>{t}</Link>)}</nav>
      <View />
    </Page>
  );
}

export default function SettingsPage() {
  return <Suspense fallback={<div className="p-6"><Skeleton /></div>}><Inner /></Suspense>;
}
