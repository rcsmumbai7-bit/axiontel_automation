"use client";
import { useRouter, useSearchParams } from "next/navigation";
import { Suspense, useEffect, useRef, useState } from "react";
import { AlertCircle, ArrowLeft, Check as Tick, CheckCheck, Clock, Paperclip } from "lucide-react";
import { api, BASE, useApi } from "@/lib/api";
import { ago, dateTime, phone } from "@/lib/format";
import { Contact, Member, Paged, TagT, TemplateT, Vars } from "@/lib/types";
import { sendable, TemplatePreview, VarsEditor } from "@/components/template";
import { Badge, Button, cx, Empty, inputCls, Load, Modal, Select, Skeleton, Tag, Textarea, useUi } from "@/components/ui";

type Conv = { id: number; name: string; phone: string | null; status: string; unread_count: number; last_message_at: string | null; last_preview: string; agent: string | null };
type Msg = { id: number; direction: "in" | "out"; type: string; body: string | null; status: string; error_message: string | null; created_at: string; sender: string | null; campaign_id: number | null; automation_rule_id: number | null; media: { mime: string; filename: string } | null };
type Thread = { conversation: { id: number; status: string; assigned_user_id: number | null; window_open: boolean; last_inbound_at: string | null; unread_count: number }; contact: Contact; messages: Msg[]; has_more: boolean; number: { display_number: string | null; whatsapp_account_id: number }; notes: { id: number; body: string; created_at: string; user_name: string | null }[] };

function Status({ m }: { m: Msg }) {
  const I = { queued: Clock, sent: Tick, delivered: CheckCheck, read: CheckCheck }[m.status] ?? AlertCircle;
  return <I role="img" aria-label={m.status} className={cx("size-3.5", m.status === "read" && "text-sky", ["failed", "cancelled"].includes(m.status) && "text-[#ffb4b4]")} />;
}
function Media({ m }: { m: Msg }) {
  const url = `${BASE}/messages/${m.id}/media`;
  // A proxied API image, so next/image has nothing to optimise.
  // eslint-disable-next-line @next/next/no-img-element
  if (m.type === "image" || m.type === "sticker") return <a href={url} target="_blank" rel="noreferrer"><img src={url} loading="lazy" alt={m.body || "Photo"} className="mb-1 max-h-64 rounded-lg" /></a>;
  if (m.type === "audio") return <audio controls preload="none" src={url} className="mb-1 max-w-full" />;
  if (m.type === "video") return <video controls preload="none" src={url} className="mb-1 max-h-64 rounded-lg" />;
  return <a href={url} className="mb-1 block underline">{m.media?.filename || "Download file"}</a>;
}

function TemplateModal({ conv, account, close, sent }: { conv: number; account: number; close: () => void; sent: () => void }) {
  const q = useApi<TemplateT[]>("/templates");
  const [id, setId] = useState(0);
  const [vars, setVars] = useState<Vars>({});
  const [busy, setBusy] = useState(false);
  const [key] = useState(() => crypto.randomUUID());
  const { run } = useUi();
  const list = (q.data ?? []).filter((t) => t.whatsapp_account_id === account && sendable(t));
  const t = list.find((x) => x.id === id);
  return (
    <Modal title="Send a template" onClose={close}>
      <Load q={q}>{() => (
        <div className="space-y-4">
          <Select label="Template" value={id} onChange={(e) => { setId(Number(e.target.value)); setVars({}); }} options={[[0, list.length ? "Choose a template" : "No approved templates"], ...list.map((x) => [x.id, `${x.name} (${x.language})`] as const)]} />
          {t && <><VarsEditor t={t} vars={vars} set={setVars} /><TemplatePreview t={t} vars={vars} />
            <Button busy={busy} onClick={async () => { setBusy(true); if (await run(() => api(`/conversations/${conv}/messages`, { body: { type: "template", template_id: id, variables: vars, client_key: key } }))) { sent(); close(); } setBusy(false); }}>Send template</Button></>}
        </div>
      )}</Load>
    </Modal>
  );
}

function ThreadView({ id, back, changed }: { id: number; back: () => void; changed: () => void }) {
  const q = useApi<Thread>(`/conversations/${id}`, 5000);
  const members = useApi<{ members: Member[] }>("/members");
  const { run } = useUi();
  const [text, setText] = useState("");
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [tpl, setTpl] = useState(false);
  const [older, setOlder] = useState<Msg[]>([]);
  const [more, setMore] = useState<boolean | null>(null);
  const box = useRef<HTMLDivElement>(null);
  // One key per draft: a retry after a network error can never send twice.
  const key = useRef("");
  const d = q.data;
  const last = d?.messages.at(-1)?.id;
  const unread = d?.conversation.unread_count ?? 0;
  useEffect(() => {
    box.current?.scrollTo({ top: box.current.scrollHeight });
  }, [last]);
  useEffect(() => {
    if (unread) api(`/conversations/${id}/read`, { body: {} }).then(changed, () => {});
  }, [id, unread, changed]);

  if (!d) return <div className="flex-1 p-6"><Load q={q}>{() => null}</Load></div>;
  const c = d.contact;
  const first = d.messages[0]?.id ?? 0;
  const msgs = [...older.filter((m) => m.id < first), ...d.messages];
  const put = (b: object) => run(async () => { await api(`/conversations/${id}`, { method: "PUT", body: b }); q.reload(); changed(); });
  const send = async () => {
    if (!text.trim() || busy) return;
    setBusy(true);
    key.current ||= crypto.randomUUID();
    if (await run(() => api(`/conversations/${id}/messages`, { body: { type: "text", body: text, client_key: key.current } }))) {
      setText("");
      key.current = "";
      q.reload();
      changed();
    }
    setBusy(false);
  };
  const attach = async (f?: File) => {
    if (!f) return;
    setBusy(true);
    const b = new FormData();
    b.set("file", f);
    b.set("caption", text);
    b.set("client_key", crypto.randomUUID());
    if (await run(() => api(`/conversations/${id}/media`, { body: b }))) {
      setText("");
      q.reload();
    }
    setBusy(false);
  };
  return (
    <>
      <div className="flex min-w-0 flex-1 flex-col">
        <div className="flex flex-wrap items-center gap-2 border-b border-line bg-card px-4 py-2">
          <Button kind="plain" className="md:hidden" aria-label="Back to conversations" onClick={back}><ArrowLeft className="size-4" /></Button>
          <div className="min-w-0 flex-1"><p className="truncate font-medium">{c.name || phone(c.phone)}</p><p className="text-xs text-mut">{phone(c.phone)}</p></div>
          <select aria-label="Status" className={`${inputCls} !w-auto`} value={d.conversation.status} onChange={(e) => put({ status: e.target.value })}><option value="open">Open</option><option value="pending">Pending</option><option value="closed">Closed</option></select>
          <select aria-label="Assigned to" className={`${inputCls} !w-36`} value={d.conversation.assigned_user_id ?? 0} onChange={(e) => put({ assigned_user_id: Number(e.target.value) })}><option value={0}>Unassigned</option>{members.data?.members.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</select>
        </div>
        <div ref={box} className="flex-1 space-y-2 overflow-y-auto p-4" role="log" aria-label="Messages" tabIndex={0}>
          {(more ?? d.has_more) && <div className="text-center"><Button kind="ghost" onClick={() => run(async () => { const r = await api<Thread>(`/conversations/${id}?before=${msgs[0].id}`); setOlder((o) => [...r.messages, ...o]); setMore(r.has_more); })}>Load earlier messages</Button></div>}
          {!msgs.length && <Empty title="No messages yet">Start with an approved template.</Empty>}
          {msgs.map((m) => (
            <div key={m.id} className={cx("flex", m.direction === "out" && "justify-end")}>
              <div className={cx("max-w-[80%] rounded-2xl px-3.5 py-2 text-sm", m.direction === "out" ? "rounded-br-sm bg-[#223cff] text-white" : "rounded-bl-sm border border-line bg-card")}>
                {m.media && <Media m={m} />}
                {m.body && <p className="whitespace-pre-wrap break-words">{m.body}</p>}
                <p className={cx("mt-1 flex items-center justify-end gap-1.5 text-[11px]", m.direction === "out" ? "text-white/80" : "text-mut")}>
                  {m.direction === "out" && <span>{m.campaign_id ? "Campaign" : m.automation_rule_id ? "Automation" : m.sender}</span>}
                  <time>{dateTime(m.created_at)}</time>
                  {m.direction === "out" && <Status m={m} />}
                </p>
                {m.error_message && <p className="mt-1 text-xs text-[#ffd0d0]">{m.error_message}</p>}
              </div>
            </div>
          ))}
        </div>
        <div className="border-t border-line bg-card p-3">
          {d.conversation.window_open ? (
            <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); send(); }}>
              <label className="cursor-pointer rounded-lg p-2 text-mut hover:bg-soft focus-within:outline-2"><Paperclip className="size-5" aria-hidden /><span className="sr-only">Attach a file</span><input type="file" className="sr-only" accept="image/jpeg,image/png,video/mp4,audio/mpeg,audio/ogg,application/pdf" onChange={(e) => { attach(e.target.files?.[0]); e.target.value = ""; }} /></label>
              <textarea aria-label="Message" rows={2} maxLength={4096} value={text} onChange={(e) => { setText(e.target.value); key.current = ""; }} onKeyDown={(e) => { if (e.key === "Enter" && !e.shiftKey && !e.nativeEvent.isComposing) { e.preventDefault(); send(); } }} className={cx(inputCls, "resize-none")} placeholder="Type a message" />
              <Button type="submit" busy={busy} disabled={!text.trim()}>Send</Button>
              <Button kind="ghost" onClick={() => setTpl(true)}>Template</Button>
            </form>
          ) : (
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm"><span className="text-mut">The 24-hour reply window is closed. Only approved templates can be sent.</span><Button onClick={() => setTpl(true)}>Send template</Button></div>
          )}
        </div>
      </div>
      <aside className="hidden w-72 shrink-0 space-y-5 overflow-y-auto border-l border-line bg-card p-4 text-sm xl:block">
        <div><p className="font-semibold">{c.name || "Unnamed"}</p><p className="text-mut">{phone(c.phone)}</p><p className="text-mut">{c.email}</p><p className="text-mut">{c.company}</p></div>
        <p><Badge status={c.opt_in_status}>{c.opt_in_status === "unknown" ? "No consent recorded" : undefined}</Badge></p>
        <div className="flex flex-wrap gap-1">{c.tags.map((t) => <Tag key={t.id} t={t} />)}</div>
        <p className="text-xs text-mut">Via {d.number.display_number}. Last customer message: {dateTime(d.conversation.last_inbound_at)}</p>
        <div className="space-y-2">
          <Textarea label="Internal note" rows={2} maxLength={4000} value={note} onChange={(e) => setNote(e.target.value)} />
          <Button kind="ghost" disabled={!note.trim()} onClick={() => run(async () => { await api(`/conversations/${id}/notes`, { body: { body: note } }); setNote(""); q.reload(); })}>Add note</Button>
          <ul className="space-y-2">{d.notes.map((n) => <li key={n.id} className="rounded-lg bg-soft p-2"><p className="whitespace-pre-wrap break-words">{n.body}</p><p className="mt-1 text-xs text-mut">{n.user_name}, {dateTime(n.created_at)}</p></li>)}</ul>
        </div>
      </aside>
      {tpl && <TemplateModal conv={id} account={d.number.whatsapp_account_id} close={() => setTpl(false)} sent={() => { q.reload(); changed(); }} />}
    </>
  );
}

function InboxInner() {
  const id = Number(useSearchParams().get("id")) || 0;
  const router = useRouter();
  const [f, setF] = useState({ status: "", assigned: "", unread: "", tag_id: "", search: "", page: 1 });
  const [draft, setDraft] = useState("");
  const q = useApi<Paged<Conv>>(`/conversations?${new URLSearchParams({ ...f, page: String(f.page) })}`, 8000);
  const tags = useApi<TagT[]>("/tags");
  const set = (x: Partial<typeof f>) => setF({ ...f, page: 1, ...x });
  return (
    <div className="flex h-[calc(100dvh-3.5rem)]">
      <section aria-label="Conversations" className={cx("w-full shrink-0 flex-col border-r border-line bg-card md:flex md:w-80", id ? "hidden" : "flex")}>
        <div className="space-y-2 border-b border-line p-3">
          <h1 className="text-lg font-semibold">Inbox</h1>
          <form onSubmit={(e) => { e.preventDefault(); set({ search: draft }); }}><input aria-label="Search conversations" placeholder="Search name or number" value={draft} onChange={(e) => setDraft(e.target.value)} className={inputCls} /></form>
          <div className="grid grid-cols-2 gap-2">
            <select aria-label="Status" className={inputCls} value={f.status} onChange={(e) => set({ status: e.target.value })}><option value="">Any status</option><option value="open">Open</option><option value="pending">Pending</option><option value="closed">Closed</option></select>
            <select aria-label="Assigned" className={inputCls} value={f.assigned} onChange={(e) => set({ assigned: e.target.value })}><option value="">Anyone</option><option value="me">Mine</option><option value="none">Unassigned</option></select>
            <select aria-label="Label" className={inputCls} value={f.tag_id} onChange={(e) => set({ tag_id: e.target.value })}><option value="">All labels</option>{tags.data?.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</select>
            <select aria-label="Read state" className={inputCls} value={f.unread} onChange={(e) => set({ unread: e.target.value })}><option value="">All</option><option value="1">Unread</option></select>
          </div>
        </div>
        <div className="flex-1 overflow-y-auto p-2">
          <Load q={q} rows={8}>{(d) => d.items.length ? (
            <>
              <ul>{d.items.map((c) => (
                <li key={c.id}><button aria-current={c.id === id} onClick={() => router.push(`/inbox/?id=${c.id}`)} className={cx("flex w-full justify-between gap-2 rounded-lg px-3 py-2 text-left text-sm", c.id === id ? "bg-soft" : "hover:bg-soft/60")}>
                  <span className="min-w-0"><span className={cx("block truncate", c.unread_count ? "font-semibold" : "font-medium")}>{c.name || phone(c.phone)}</span><span className="block truncate text-mut">{c.last_preview || "No messages"}</span>{c.agent && <span className="text-xs text-mut">{c.agent}</span>}</span>
                  <span className="flex shrink-0 flex-col items-end gap-1 text-xs text-mut">{ago(c.last_message_at)}{c.unread_count > 0 && <span className="rounded-full bg-[#223cff] px-1.5 text-white" aria-label={`${c.unread_count} unread`}>{c.unread_count}</span>}</span>
                </button></li>
              ))}</ul>
              {d.total > d.per_page && <div className="flex justify-between p-2"><Button kind="ghost" disabled={f.page === 1} onClick={() => set({ page: f.page - 1 })}>Newer</Button><Button kind="ghost" disabled={f.page * d.per_page >= d.total} onClick={() => set({ page: f.page + 1 })}>Older</Button></div>}
            </>
          ) : <Empty title="No conversations">Messages from customers appear here.</Empty>}</Load>
        </div>
      </section>
      <section aria-label="Conversation" className={cx("min-w-0 flex-1", id ? "flex" : "hidden md:flex")}>
        {id ? <ThreadView key={id} id={id} back={() => router.push("/inbox/")} changed={q.reload} /> : <div className="m-auto"><Empty title="Choose a conversation" /></div>}
      </section>
    </div>
  );
}

export default function Inbox() {
  return <Suspense fallback={<div className="p-6"><Skeleton /></div>}><InboxInner /></Suspense>;
}
