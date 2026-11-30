"use client";
import { zodResolver } from "@hookform/resolvers/zod";
import { useRouter } from "next/navigation";
import { useMemo, useState } from "react";
import { useForm, useWatch } from "react-hook-form";
import { z } from "zod";
import { api, ApiError, BASE, errText, useApi } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dateTime, label, phone } from "@/lib/format";
import { Account, Contact, Paged, TagT } from "@/lib/types";
import { Badge, Button, Card, Check, Col, DataTable, Empty, Input, inputCls, Load, Modal, Page, Pager, Select, Tag, useUi } from "@/components/ui";

const schema = (noPhone: boolean) => z.object({
  name: z.string().max(190), phone: z.string().refine((s) => (noPhone && s.trim() === "") || /^\+?[\d\s().-]{7,20}$/.test(s), "Enter a phone number with country code"),
  email: z.union([z.literal(""), z.email("Enter a valid email address")]), company: z.string().max(190),
  opted_in: z.boolean(), consent_source: z.string().max(190),
}).refine((d) => !d.opted_in || d.consent_source.trim(), { path: ["consent_source"], message: "Say how consent was given" });

function ContactForm({ c, tags, done, close }: { c: Contact | null; tags: TagT[]; done: () => void; close: () => void }) {
  const [sel, setSel] = useState<number[]>(c?.tags.map((t) => t.id) ?? []);
  const f = useForm({ resolver: zodResolver(schema(!!c && !c.phone)), defaultValues: { name: c?.name ?? "", phone: c?.phone ? `+${c.phone}` : "", email: c?.email ?? "", company: c?.company ?? "", opted_in: false, consent_source: "" } });
  const e = f.formState.errors;
  const optedIn = useWatch({ control: f.control, name: "opted_in" });
  return (
    <Modal title={c ? "Edit contact" : "New contact"} onClose={close}>
      <form noValidate className="space-y-4" onSubmit={f.handleSubmit(async (d) => {
        try {
          await api(c ? `/contacts/${c.id}` : "/contacts", { method: c ? "PUT" : "POST", body: { ...d, tag_ids: sel } });
          done();
        } catch (x) {
          if (x instanceof ApiError && x.errors) for (const [k, m] of Object.entries(x.errors)) if (k in d) f.setError(k as keyof typeof d, { message: m });
          f.setError("root", { message: errText(x) });
        }
      })}>
        <Input label="Name" error={e.name?.message} {...f.register("name")} />
        <Input label="Phone" type="tel" hint="With country code, such as +91 98765 43210" error={e.phone?.message} {...f.register("phone")} />
        <Input label="Email" type="email" error={e.email?.message} {...f.register("email")} />
        <Input label="Company" error={e.company?.message} {...f.register("company")} />
        {tags.length > 0 && <fieldset><legend className="mb-1 text-sm font-medium">Tags</legend><div className="flex flex-wrap gap-3">{tags.map((t) => <Check key={t.id} label={t.name} checked={sel.includes(t.id)} onChange={() => setSel((s) => (s.includes(t.id) ? s.filter((x) => x !== t.id) : [...s, t.id]))} />)}</div></fieldset>}
        {!c && <><Check label="This person agreed to receive WhatsApp messages" {...f.register("opted_in")} />{optedIn && <Input label="How they agreed" placeholder="Website form, 12 March" error={e.consent_source?.message} {...f.register("consent_source")} />}</>}
        {e.root && <p role="alert" className="text-sm text-bad">{e.root.message}</p>}
        <Button type="submit" className="w-full" busy={f.formState.isSubmitting}>Save contact</Button>
      </form>
    </Modal>
  );
}

type Detail = Contact & { consents: { status: string; source: string; created_at: string; user_name: string | null }[]; activity: { action: string; detail: string | null; created_at: string; user_name: string | null }[]; messages: { received: number; sent: number; last_at: string | null }; conversation_id: number | null };

function ContactDetail({ id, close, edit, changed }: { id: number; close: () => void; edit: (c: Contact) => void; changed: () => void }) {
  const q = useApi<Detail>(`/contacts/${id}`);
  const accounts = useApi<{ accounts: Account[] }>("/whatsapp");
  const { can } = useAuth();
  const { run, confirm } = useUi();
  const router = useRouter();
  const [src, setSrc] = useState("");
  const [num, setNum] = useState(0);
  const nums = (accounts.data?.accounts ?? []).filter((a) => a.status !== "disconnected").flatMap((a) => a.numbers);
  const consent = (status: string) => run(async () => { await api(`/contacts/${id}/consent`, { body: { status, source: src } }); setSrc(""); q.reload(); changed(); }, "Consent recorded");
  return (
    <Modal title="Contact" onClose={close} wide>
      <Load q={q}>
        {(c) => (
          <div className="grid gap-6 md:grid-cols-2">
            <div className="space-y-4">
              <div><p className="text-lg font-semibold">{c.name || "Unnamed"}</p><p className="text-sm text-mut">{phone(c.phone)}</p><p className="text-sm text-mut">{[c.email, c.company].filter(Boolean).join(", ")}</p></div>
              <div className="flex flex-wrap gap-1">{c.tags.map((t) => <Tag key={t.id} t={t} />)}</div>
              <p className="text-sm">{c.messages.received} received, {c.messages.sent} sent. Last message {dateTime(c.messages.last_at)}.</p>
              <div className="flex flex-wrap gap-2">
                <Button kind="ghost" onClick={() => edit(c)}>Edit</Button>
                {can("manager") && <Button kind="ghost" onClick={async () => { if (await confirm("Delete this contact with all conversations and messages? This cannot be undone.", "Delete") && (await run(() => api(`/contacts/${id}`, { method: "DELETE" }), "Contact deleted"))) { changed(); close(); } }}>Delete</Button>}
              </div>
              {nums.length > 0 && (
                <div className="flex items-end gap-2">
                  <div className="flex-1"><Select label="Message from" value={num || nums[0].id} onChange={(e) => setNum(Number(e.target.value))} options={nums.map((n) => [n.id, n.display_number ?? n.phone_number_id] as const)} /></div>
                  <Button onClick={() => run(async () => { const r = await api<{ id: number }>("/conversations", { body: { contact_id: id, number_id: num || nums[0].id } }); router.push(`/inbox/?id=${r.id}`); })}>Open chat</Button>
                </div>
              )}
            </div>
            <div className="space-y-4">
              <div className="space-y-2">
                <p className="flex items-center gap-2 text-sm font-medium">Consent <Badge status={c.opt_in_status} /></p>
                <Input label="How consent changed" value={src} onChange={(e) => setSrc(e.target.value)} placeholder="Asked by phone" />
                <div className="flex gap-2"><Button kind="ghost" disabled={!src.trim() || c.opt_in_status === "opted_in"} onClick={() => consent("opted_in")}>Opt in</Button><Button kind="ghost" disabled={!src.trim() || c.opt_in_status === "opted_out"} onClick={() => consent("opted_out")}>Opt out</Button></div>
                <ul className="text-xs text-mut">{c.consents.map((x, i) => <li key={i}>{dateTime(x.created_at)}: {label(x.status)}, {x.source}{x.user_name && ` (${x.user_name})`}</li>)}</ul>
              </div>
              <div><p className="text-sm font-medium">Activity</p><ul className="text-xs text-mut">{c.activity.map((x, i) => <li key={i}>{dateTime(x.created_at)}: {label(x.action)}{x.user_name && ` by ${x.user_name}`}</li>)}</ul></div>
            </div>
          </div>
        )}
      </Load>
    </Modal>
  );
}

function ImportModal({ close, done }: { close: () => void; done: () => void }) {
  const [file, setFile] = useState<File | null>(null);
  const [opt, setOpt] = useState(false);
  const [src, setSrc] = useState("");
  const [busy, setBusy] = useState(false);
  const [res, setRes] = useState<{ created: number; duplicates: number; errors: string[] } | null>(null);
  const { run } = useUi();
  return (
    <Modal title="Import contacts" onClose={close}>
      {res ? (
        <div className="space-y-3 text-sm"><p>{res.created} added, {res.duplicates} already existed, {res.errors.length} not imported.</p><ul className="max-h-48 overflow-y-auto text-bad">{res.errors.map((e) => <li key={e}>{e}</li>)}</ul><Button onClick={close}>Done</Button></div>
      ) : (
        <div className="space-y-4">
          <p className="text-sm text-mut">CSV with a header row. Required column: phone. Optional: name, email, company, tags (separated by semicolons). Up to 5,000 rows and 2 MB.</p>
          <input aria-label="CSV file" type="file" accept=".csv,text/csv" onChange={(e) => setFile(e.target.files?.[0] ?? null)} className="block w-full text-sm" />
          <Check label="Everyone in this file agreed to receive WhatsApp messages" checked={opt} onChange={(e) => setOpt(e.target.checked)} />
          {opt && <Input label="How they agreed" value={src} onChange={(e) => setSrc(e.target.value)} />}
          <Button busy={busy} disabled={!file || (opt && !src.trim())} onClick={() => run(async () => {
            setBusy(true);
            const b = new FormData();
            b.set("file", file!);
            b.set("opted_in", opt ? "1" : "0");
            b.set("consent_source", src);
            try { setRes(await api("/contacts/import", { body: b })); done(); } finally { setBusy(false); }
          })}>Import</Button>
        </div>
      )}
    </Modal>
  );
}

function TagsModal({ tags, close, changed }: { tags: TagT[]; close: () => void; changed: () => void }) {
  const [name, setName] = useState("");
  const [color, setColor] = useState("#223cff");
  const { run, confirm } = useUi();
  return (
    <Modal title="Tags" onClose={close}>
      <form className="mb-4 flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); run(async () => { await api("/tags", { body: { name, color } }); setName(""); changed(); }, "Tag added"); }}>
        <div className="flex-1"><Input label="New tag" required maxLength={60} value={name} onChange={(e) => setName(e.target.value)} /></div>
        <input aria-label="Colour" type="color" value={color} onChange={(e) => setColor(e.target.value)} className="h-9 w-12" />
        <Button type="submit">Add</Button>
      </form>
      <ul className="space-y-2">{tags.map((t) => <li key={t.id} className="flex items-center justify-between text-sm"><span><Tag t={t} /> <span className="text-mut">{t.contacts} contacts</span></span><Button kind="plain" onClick={async () => { if (await confirm(`Delete the tag "${t.name}"? Contacts are kept.`, "Delete")) run(async () => { await api(`/tags/${t.id}`, { method: "DELETE" }); changed(); }); }}>Delete</Button></li>)}</ul>
    </Modal>
  );
}

export default function Contacts() {
  const { can } = useAuth();
  const [f, setF] = useState({ search: "", tag_id: "", opt_in: "", page: 1 });
  const [draft, setDraft] = useState("");
  const [open, setOpen] = useState<{ kind: "form"; c: Contact | null } | { kind: "view"; id: number } | { kind: "import" | "tags" } | null>(null);
  const qs = new URLSearchParams({ ...f, page: String(f.page) }).toString();
  const q = useApi<Paged<Contact>>(`/contacts?${qs}`);
  const tags = useApi<TagT[]>("/tags");
  const { toast } = useUi();
  const cols = useMemo<Col<Contact>[]>(() => [
    { head: "Name", cell: (c) => <button className="font-medium text-brand-ink hover:underline" onClick={() => setOpen({ kind: "view", id: c.id })}>{c.name || "Unnamed"}</button> },
    { head: "Phone", cell: (c) => phone(c.phone) },
    { head: "Tags", cell: (c) => <span className="flex flex-wrap gap-1">{c.tags.map((t) => <Tag key={t.id} t={t} />)}</span> },
    { head: "Consent", cell: (c) => <Badge status={c.opt_in_status} /> },
    { head: "Added", cell: (c) => <span className="whitespace-nowrap text-mut">{dateTime(c.created_at)}</span> },
  ], []);
  return (
    <Page title="Contacts" sub={q.data && `${q.data.total.toLocaleString()} contacts`} action={<>
      {can("manager") && <><Button kind="ghost" onClick={() => setOpen({ kind: "tags" })}>Tags</Button><Button kind="ghost" onClick={() => setOpen({ kind: "import" })}>Import</Button><a className="inline-flex min-h-9 items-center rounded-lg border border-line bg-card px-3.5 text-sm font-medium hover:bg-soft" href={`${BASE}/contacts/export?${qs}`}>Export</a></>}
      <Button onClick={() => setOpen({ kind: "form", c: null })}>New contact</Button></>}>
      <Card>
        <form className="mb-4 flex flex-wrap gap-2" onSubmit={(e) => { e.preventDefault(); setF({ ...f, search: draft, page: 1 }); }}>
          <input aria-label="Search contacts" placeholder="Name, phone, email or company" value={draft} onChange={(e) => setDraft(e.target.value)} className={`${inputCls} !w-64`} />
          <Button kind="ghost" type="submit">Search</Button>
          <select aria-label="Tag" className={`${inputCls} !w-auto`} value={f.tag_id} onChange={(e) => setF({ ...f, tag_id: e.target.value, page: 1 })}><option value="">All tags</option>{tags.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</select>
          <select aria-label="Consent" className={`${inputCls} !w-auto`} value={f.opt_in} onChange={(e) => setF({ ...f, opt_in: e.target.value, page: 1 })}><option value="">Any consent</option><option value="opted_in">Opted in</option><option value="opted_out">Opted out</option><option value="unknown">Unknown</option></select>
        </form>
        <Load q={q} rows={8}>{(d) => d.items.length ? <><DataTable cols={cols} rows={d.items} /><Pager page={d.page} per={d.per_page} total={d.total} go={(page) => setF({ ...f, page })} /></> : f.search || f.tag_id || f.opt_in ? <Empty title="No contacts match">Change the search or filters.</Empty> : <Empty title="No contacts yet"><p className="mb-3">Add one, import a CSV, or wait for customers to message you.</p><Button onClick={() => setOpen({ kind: "form", c: null })}>Add contact</Button></Empty>}</Load>
      </Card>
      {open?.kind === "form" && <ContactForm c={open.c} tags={tags.data ?? []} close={() => setOpen(null)} done={() => { setOpen(null); q.reload(); tags.reload(); toast("Contact saved"); }} />}
      {open?.kind === "view" && <ContactDetail id={open.id} close={() => setOpen(null)} edit={(c) => setOpen({ kind: "form", c })} changed={q.reload} />}
      {open?.kind === "import" && <ImportModal close={() => setOpen(null)} done={() => { q.reload(); tags.reload(); }} />}
      {open?.kind === "tags" && <TagsModal tags={tags.data ?? []} close={() => setOpen(null)} changed={() => { tags.reload(); q.reload(); }} />}
    </Page>
  );
}
