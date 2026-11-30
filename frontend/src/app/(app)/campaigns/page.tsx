"use client";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { api, useApi } from "@/lib/api";
import { dateTime, pct } from "@/lib/format";
import { Account, Campaign, Contact, Paged, TagT, TemplateT, Vars } from "@/lib/types";
import { sendable, TemplatePreview, VarsEditor } from "@/components/template";
import { Badge, Button, Card, Check, Col, DataTable, Empty, Input, Load, Modal, Page, Pager, Select, useUi } from "@/components/ui";

function Create({ close }: { close: () => void }) {
  const acc = useApi<{ accounts: Account[] }>("/whatsapp");
  const tpls = useApi<TemplateT[]>("/templates");
  const tags = useApi<TagT[]>("/tags");
  const [name, setName] = useState("");
  const [num, setNum] = useState(0);
  const [tid, setTid] = useState(0);
  const [vars, setVars] = useState<Vars>({});
  const [tagIds, setTagIds] = useState<number[]>([]);
  const [search, setSearch] = useState("");
  const [find, setFind] = useState("");
  const [picked, setPicked] = useState<Contact[]>([]);
  const found = useApi<Paged<Contact>>(find ? `/contacts?opt_in=opted_in&per_page=20&search=${encodeURIComponent(find)}` : null);
  const [pre, setPre] = useState<{ count: number; sample: string | null; sample_contact: string | null } | null>(null);
  const { run } = useUi();
  const router = useRouter();
  const nums = (acc.data?.accounts ?? []).filter((a) => a.status !== "disconnected").flatMap((a) => a.numbers);
  const n = nums.find((x) => x.id === num);
  const list = (tpls.data ?? []).filter((t) => n && t.whatsapp_account_id === n.whatsapp_account_id && sendable(t));
  const t = list.find((x) => x.id === tid);
  const body = () => ({ name, number_id: num, template_id: tid, variables: vars, audience: { tag_ids: tagIds, contact_ids: picked.map((c) => c.id), search } });
  // Any change makes the shown preview stale.
  const ch = <T,>(f: (v: T) => void) => (v: T) => { f(v); setPre(null); };
  return (
    <Modal title="New campaign" onClose={close} wide>
      <div className="grid gap-6 md:grid-cols-2">
        <div className="space-y-4">
          <Input label="Campaign name" value={name} onChange={(e) => ch(setName)(e.target.value)} />
          <Select label="Send from" value={num} onChange={(e) => { ch(setNum)(Number(e.target.value)); setTid(0); setVars({}); }} options={[[0, "Choose a number"], ...nums.map((x) => [x.id, `${x.display_number ?? x.phone_number_id} ${x.verified_name ?? ""}`] as const)]} />
          <Select label="Template" disabled={!n} value={tid} onChange={(e) => { ch(setTid)(Number(e.target.value)); setVars({}); }} options={[[0, n && !list.length ? "No approved templates" : "Choose a template"], ...list.map((x) => [x.id, `${x.name} (${x.language})`] as const)]} />
          {t && <VarsEditor t={t} vars={vars} set={ch(setVars)} />}
        </div>
        <div className="space-y-4">
          <fieldset>
            <legend className="text-sm font-medium">Audience</legend>
            <p className="mb-2 text-xs text-mut">Only contacts who opted in are included. With no filter, that is everyone who opted in.</p>
            <div className="flex max-h-28 flex-wrap gap-3 overflow-y-auto">{tags.data?.map((x) => <Check key={x.id} label={x.name} checked={tagIds.includes(x.id)} onChange={() => ch(setTagIds)(tagIds.includes(x.id) ? tagIds.filter((i) => i !== x.id) : [...tagIds, x.id])} />)}</div>
          </fieldset>
          <Input label="Name or company contains" value={search} onChange={(e) => ch(setSearch)(e.target.value)} />
          <Input label="Or pick people" placeholder="Search contacts" value={find} onChange={(e) => setFind(e.target.value)} />
          {find && <ul className="max-h-32 overflow-y-auto">{found.data?.items.map((c) => <li key={c.id}><Check label={c.name || `+${c.phone}`} checked={picked.some((p) => p.id === c.id)} onChange={() => ch(setPicked)(picked.some((p) => p.id === c.id) ? picked.filter((p) => p.id !== c.id) : [...picked, c])} /></li>)}</ul>}
          {picked.length > 0 && <p className="text-xs text-mut">{picked.length} selected. <button className="underline" onClick={() => ch(setPicked)([])}>Clear</button></p>}
          {t && <TemplatePreview t={t} vars={vars} />}
          {pre && <div role="status" className="rounded-lg bg-soft p-3 text-sm"><p className="font-medium">{pre.count.toLocaleString()} recipients</p>{pre.sample && <p className="mt-1 whitespace-pre-wrap text-mut">{pre.sample_contact || "First contact"}: {pre.sample}</p>}</div>}
        </div>
      </div>
      <div className="mt-6 flex justify-end gap-2">
        <Button kind="ghost" disabled={!t} onClick={() => run(async () => setPre(await api("/campaigns/preview", { body: { ...body(), name: name || "Preview" } })))}>Preview</Button>
        <Button disabled={!t || !name.trim()} onClick={() => run(async () => { const r = await api<{ id: number }>("/campaigns", { body: body() }); router.push(`/campaigns/view/?id=${r.id}`); }, "Draft saved")}>Save draft</Button>
      </div>
    </Modal>
  );
}

const cols: Col<Campaign>[] = [
  { head: "Campaign", cell: (c) => <Link className="font-medium text-brand-ink hover:underline" href={`/campaigns/view/?id=${c.id}`}>{c.name}</Link> },
  { head: "Template", cell: (c) => c.template },
  { head: "Status", cell: (c) => <span title={c.pause_reason ?? undefined}><Badge status={c.status} /></span> },
  { head: "Sent", cell: (c) => `${c.stats.sent} / ${c.stats.total}` },
  { head: "Delivered", cell: (c) => pct(c.stats.delivered, c.stats.sent + c.stats.failed) },
  { head: "Read", cell: (c) => pct(c.stats.read, c.stats.delivered) },
  { head: "Created", cell: (c) => <span className="whitespace-nowrap text-mut">{dateTime(c.created_at)}</span> },
];

export default function Campaigns() {
  const [page, setPage] = useState(1);
  const q = useApi<Paged<Campaign>>(`/campaigns?page=${page}`, 15000);
  const [open, setOpen] = useState(false);
  return (
    <Page title="Campaigns" action={<Button onClick={() => setOpen(true)}>New campaign</Button>}>
      <Card><Load q={q}>{(d) => d.items.length ? <><DataTable cols={cols} rows={d.items} /><Pager page={d.page} per={d.per_page} total={d.total} go={setPage} /></> : <Empty title="No campaigns yet">Send an approved template to contacts who opted in.</Empty>}</Load></Card>
      {open && <Create close={() => setOpen(false)} />}
    </Page>
  );
}
