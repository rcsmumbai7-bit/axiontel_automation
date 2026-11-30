"use client";
import { useState } from "react";
import { api, useApi } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { label } from "@/lib/format";
import { Account, TemplateT } from "@/lib/types";
import { TemplatePreview } from "@/components/template";
import { Badge, Button, Card, Empty, Input, inputCls, Load, Modal, Page, Select, Textarea, useUi } from "@/components/ui";

function Create({ accounts, close, done }: { accounts: Account[]; close: () => void; done: () => void }) {
  const [f, setF] = useState({ whatsapp_account_id: accounts[0].id, name: "", language: "en_US", category: "MARKETING", header: "", body: "", footer: "" });
  const [ex, setEx] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const { run } = useUi();
  const n = new Set(f.body.match(/\{\{\d+\}\}/g) ?? []).size;
  const on = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  return (
    <Modal title="New template" onClose={close}>
      <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); setBusy(true); if (await run(() => api("/templates", { body: { ...f, whatsapp_account_id: Number(f.whatsapp_account_id), examples: ex.slice(0, n) } }), "Sent to Meta for review")) done(); setBusy(false); }}>
        <Select label="WhatsApp account" value={f.whatsapp_account_id} onChange={on("whatsapp_account_id")} options={accounts.map((a) => [a.id, a.name || a.waba_id] as const)} />
        <Input label="Name" required pattern="[a-z0-9_]+" hint="Lowercase letters, numbers and underscores" value={f.name} onChange={on("name")} />
        <div className="grid grid-cols-2 gap-3">
          <Select label="Category" value={f.category} onChange={on("category")} options={[["MARKETING", "Marketing"], ["UTILITY", "Utility"], ["AUTHENTICATION", "Authentication"]]} />
          <Input label="Language code" required value={f.language} onChange={on("language")} />
        </div>
        {f.category === "AUTHENTICATION" ? <p className="text-sm text-mut">Meta sets the wording of authentication templates: a one-time code, a security note and a copy-code button.</p> : (
          <>
            <Input label="Header (optional)" maxLength={60} value={f.header} onChange={on("header")} />
            <Textarea label="Body" required maxLength={1024} hint="Use {{1}}, {{2}} for variables" value={f.body} onChange={on("body")} />
            {Array.from({ length: n }, (_, i) => <Input key={i} label={`Example for {{${i + 1}}}`} required value={ex[i] ?? ""} onChange={(e) => setEx((x) => Object.assign([...x], { [i]: e.target.value }))} />)}
            <Input label="Footer (optional)" maxLength={60} value={f.footer} onChange={on("footer")} />
          </>
        )}
        <Button type="submit" busy={busy}>Submit for review</Button>
      </form>
    </Modal>
  );
}

export default function Templates() {
  const { can } = useAuth();
  const { run } = useUi();
  const q = useApi<TemplateT[]>("/templates");
  const acc = useApi<{ accounts: Account[] }>("/whatsapp");
  const [st, setSt] = useState("");
  const [cat, setCat] = useState("");
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const live = (acc.data?.accounts ?? []).filter((a) => a.status !== "disconnected");
  const list = (q.data ?? []).filter((t) => (!st || t.status === st) && (!cat || t.category === cat));
  return (
    <Page title="Templates" sub="Message templates from your WhatsApp Business accounts" action={can("manager") && live.length > 0 && <><Button kind="ghost" busy={busy} onClick={async () => { setBusy(true); await run(() => api("/templates/sync", { body: {} }), "Templates are up to date"); q.reload(); setBusy(false); }}>Sync from Meta</Button><Button onClick={() => setOpen(true)}>New template</Button></>}>
      <div className="flex gap-2">
        <select aria-label="Status" className={`${inputCls} !w-auto`} value={st} onChange={(e) => setSt(e.target.value)}><option value="">Any status</option>{[...new Set(q.data?.map((t) => t.status))].map((s) => <option key={s} value={s}>{label(s)}</option>)}</select>
        <select aria-label="Category" className={`${inputCls} !w-auto`} value={cat} onChange={(e) => setCat(e.target.value)}><option value="">Any category</option>{["MARKETING", "UTILITY", "AUTHENTICATION"].map((s) => <option key={s} value={s}>{label(s)}</option>)}</select>
      </div>
      <Load q={q}>{() => list.length ? (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {list.map((t) => (
            <Card key={t.id}>
              <div className="mb-3 flex items-start justify-between gap-2"><div className="min-w-0"><h2 className="break-all font-medium">{t.name}</h2><p className="text-xs text-mut">{label(t.category)}, {t.language}, {t.account_name}</p></div><Badge status={t.status} /></div>
              <TemplatePreview t={t} />
              {t.rejected_reason && <p className="mt-2 text-xs text-bad">Reason: {label(t.rejected_reason)}</p>}
              {!t.spec.supported && <p className="mt-2 text-xs text-warn">{t.spec.reason}</p>}
            </Card>
          ))}
        </div>
      ) : <Card><Empty title="No templates">{live.length ? "Sync from Meta or create one." : "Connect a WhatsApp account first."}</Empty></Card>}</Load>
      {open && <Create accounts={live} close={() => setOpen(false)} done={() => { setOpen(false); q.reload(); }} />}
    </Page>
  );
}
