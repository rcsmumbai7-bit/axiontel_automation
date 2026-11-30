"use client";
import { useState } from "react";
import { api, useApi } from "@/lib/api";
import { dateTime, label, phone } from "@/lib/format";
import { Member, TagT, TemplateT, Vars } from "@/lib/types";
import { sendable, VarsEditor } from "@/components/template";
import { Badge, Button, Card, Check, Col, DataTable, Empty, Input, Load, Modal, Page, Select, Textarea, useUi } from "@/components/ui";

type Action = { type: string; config: { text?: string; template_id?: number; variables?: Vars; user_id?: number; tag_id?: number; status?: string } };
type Cond = { type: string; value: string | number };
type Rule = { id: number; name: string; trigger_type: string; trigger_config: { keywords?: string; match?: string; tag_id?: number; time?: string }; conditions: Cond[]; actions: Action[]; is_active: number | boolean; priority: number; runs?: number };
type Exec = { id: number; rule: string; contact: string | null; phone: string | null; status: string; created_at: string; detail: { action: string; ok: boolean; detail: string }[] };

const TRIGGERS = [["keyword", "Keyword detected"], ["incoming_message", "Any incoming message"], ["new_contact", "New contact"], ["tag_added", "Tag added by a person"], ["scheduled", "Every day at a set time"]] as const;
const CONDS = [["contains", "Message contains"], ["exact", "Message is exactly"], ["tag", "Contact has tag"], ["business_hours", "Business hours"], ["conversation_status", "Conversation is"]] as const;
const ACTIONS = [["send_text", "Send text reply"], ["send_template", "Send template"], ["assign", "Assign conversation"], ["add_tag", "Add tag"], ["update_status", "Set conversation status"], ["notify", "Notify managers"]] as const;
const ST = [["open", "Open"], ["pending", "Pending"], ["closed", "Closed"]] as const;
const name = (l: readonly (readonly [string, string])[], k: string) => l.find(([x]) => x === k)?.[1] ?? k;

function Editor({ rule, close, done }: { rule: Rule; close: () => void; done: () => void }) {
  const [r, set] = useState(rule);
  const [busy, setBusy] = useState(false);
  const tags = useApi<TagT[]>("/tags");
  const members = useApi<{ members: Member[] }>("/members");
  const tpls = useApi<TemplateT[]>("/templates");
  const { run } = useUi();
  const tagOpts = [[0, "Choose a tag"] as const, ...(tags.data ?? []).map((t) => [t.id, t.name] as const)];
  const tc = (x: Rule["trigger_config"]) => set({ ...r, trigger_config: { ...r.trigger_config, ...x } });
  const cond = (i: number, c: Cond | null) => set({ ...r, conditions: r.conditions.flatMap((x, j) => (j === i ? (c ? [c] : []) : [x])) });
  const act = (i: number, a: Action | null) => set({ ...r, actions: r.actions.flatMap((x, j) => (j === i ? (a ? [a] : []) : [x])) });
  const start: Record<string, string | number> = { business_hours: "inside", conversation_status: "open", tag: 0 };
  return (
    <Modal title={r.id ? "Edit automation" : "New automation"} onClose={close} wide>
      <div className="space-y-5">
        <div className="grid gap-3 sm:grid-cols-3">
          <div className="sm:col-span-2"><Input label="Name" value={r.name} onChange={(e) => set({ ...r, name: e.target.value })} /></div>
          <Input label="Priority" type="number" min={-100} max={100} hint="Higher runs first" value={r.priority} onChange={(e) => set({ ...r, priority: Number(e.target.value) })} />
        </div>
        <section className="space-y-3 rounded-lg border border-line p-4">
          <h3 className="text-sm font-semibold">When</h3>
          <Select label="Trigger" value={r.trigger_type} onChange={(e) => set({ ...r, trigger_type: e.target.value, trigger_config: {} })} options={TRIGGERS} />
          {r.trigger_type === "keyword" && <div className="grid gap-3 sm:grid-cols-2"><Input label="Keywords" hint="Separate with commas. Capitals do not matter." value={r.trigger_config.keywords ?? ""} onChange={(e) => tc({ keywords: e.target.value })} /><Select label="Match" value={r.trigger_config.match ?? "word"} onChange={(e) => tc({ match: e.target.value })} options={[["word", "Word appears in the message"], ["exact", "Message is only the keyword"]]} /></div>}
          {r.trigger_type === "scheduled" && <Input label="Time (workspace timezone)" type="time" value={r.trigger_config.time ?? ""} onChange={(e) => tc({ time: e.target.value })} />}
          {["tag_added", "scheduled"].includes(r.trigger_type) && <Select label={r.trigger_type === "scheduled" ? "For contacts tagged" : "Tag"} value={r.trigger_config.tag_id ?? 0} onChange={(e) => tc({ tag_id: Number(e.target.value) })} options={tagOpts} />}
        </section>
        <section className="space-y-3 rounded-lg border border-line p-4">
          <h3 className="text-sm font-semibold">Only if all of these hold</h3>
          {r.conditions.map((c, i) => (
            <div key={i} className="grid items-end gap-2 sm:grid-cols-[1fr_1fr_auto]">
              <Select label="Condition" value={c.type} onChange={(e) => cond(i, { type: e.target.value, value: start[e.target.value] ?? "" })} options={CONDS} />
              {c.type === "tag" ? <Select label="Tag" value={c.value} onChange={(e) => cond(i, { ...c, value: Number(e.target.value) })} options={tagOpts} />
                : c.type === "business_hours" ? <Select label="Time" value={c.value} onChange={(e) => cond(i, { ...c, value: e.target.value })} options={[["inside", "Inside business hours"], ["outside", "Outside business hours"]]} />
                : c.type === "conversation_status" ? <Select label="Status" value={c.value} onChange={(e) => cond(i, { ...c, value: e.target.value })} options={ST} />
                : <Input label="Text" value={c.value} onChange={(e) => cond(i, { ...c, value: e.target.value })} />}
              <Button kind="plain" onClick={() => cond(i, null)}>Remove</Button>
            </div>
          ))}
          <Button kind="ghost" disabled={r.conditions.length >= 10} onClick={() => set({ ...r, conditions: [...r.conditions, { type: "contains", value: "" }] })}>Add condition</Button>
        </section>
        <section className="space-y-3 rounded-lg border border-line p-4">
          <h3 className="text-sm font-semibold">Then</h3>
          {r.actions.map((a, i) => {
            const cfg = (x: Action["config"]) => act(i, { ...a, config: { ...a.config, ...x } });
            const t = tpls.data?.find((x) => x.id === a.config.template_id);
            return (
              <div key={i} className="space-y-2 border-b border-line pb-3 last:border-0">
                <div className="grid items-end gap-2 sm:grid-cols-[1fr_1fr_auto]">
                  <Select label={`Step ${i + 1}`} value={a.type} onChange={(e) => act(i, { type: e.target.value, config: e.target.value === "update_status" ? { status: "open" } : {} })} options={ACTIONS} />
                  {a.type === "assign" && <Select label="To" value={a.config.user_id ?? 0} onChange={(e) => cfg({ user_id: Number(e.target.value) })} options={[[0, "Choose a person"], ...(members.data?.members ?? []).map((m) => [m.id, m.name] as const)]} />}
                  {a.type === "add_tag" && <Select label="Tag" value={a.config.tag_id ?? 0} onChange={(e) => cfg({ tag_id: Number(e.target.value) })} options={tagOpts} />}
                  {a.type === "update_status" && <Select label="Status" value={a.config.status} onChange={(e) => cfg({ status: e.target.value })} options={ST} />}
                  {a.type === "send_template" && <Select label="Template" value={a.config.template_id ?? 0} onChange={(e) => cfg({ template_id: Number(e.target.value), variables: {} })} options={[[0, "Choose a template"], ...(tpls.data ?? []).filter(sendable).map((x) => [x.id, x.name] as const)]} />}
                  {["send_text", "notify"].includes(a.type) && <span />}
                  <Button kind="plain" onClick={() => act(i, null)}>Remove</Button>
                </div>
                {a.type === "send_text" && <Textarea label="Reply" maxLength={4000} hint="Sent only inside the 24-hour window. {{name}} becomes the contact's name." value={a.config.text ?? ""} onChange={(e) => cfg({ text: e.target.value })} />}
                {a.type === "notify" && <Input label="Notification text" maxLength={200} value={a.config.text ?? ""} onChange={(e) => cfg({ text: e.target.value })} />}
                {t && <VarsEditor t={t} vars={a.config.variables ?? {}} set={(variables) => cfg({ variables })} />}
              </div>
            );
          })}
          <Button kind="ghost" disabled={r.actions.length >= 10} onClick={() => set({ ...r, actions: [...r.actions, { type: "send_text", config: {} }] })}>Add step</Button>
        </section>
        <div className="flex items-center justify-between">
          <Check label="Active" checked={!!r.is_active} onChange={(e) => set({ ...r, is_active: e.target.checked })} />
          <Button busy={busy} onClick={async () => { setBusy(true); if (await run(() => api(r.id ? `/automations/${r.id}` : "/automations", { method: r.id ? "PUT" : "POST", body: r }), "Automation saved")) done(); setBusy(false); }}>Save</Button>
        </div>
      </div>
    </Modal>
  );
}

const cols: Col<Exec>[] = [
  { head: "When", cell: (e) => <span className="whitespace-nowrap">{dateTime(e.created_at)}</span> },
  { head: "Automation", cell: (e) => e.rule },
  { head: "Contact", cell: (e) => e.contact || (e.phone ? phone(e.phone) : "Deleted contact") },
  { head: "Result", cell: (e) => <Badge status={e.status} /> },
  { head: "Steps", cell: (e) => e.detail.map((d, i) => <span key={i} className={d.ok ? "block" : "block text-bad"}>{name(ACTIONS, d.action)}: {label(d.detail)}</span>) },
];

export default function Automations() {
  const q = useApi<Rule[]>("/automations");
  const h = useApi<Exec[]>("/automations/executions", 20000);
  const [edit, setEdit] = useState<Rule | null>(null);
  const { run, confirm } = useUi();
  return (
    <Page title="Automations" sub="Rules that react to messages, contacts, tags and time" action={<Button onClick={() => setEdit({ id: 0, name: "", trigger_type: "keyword", trigger_config: {}, conditions: [], actions: [{ type: "send_text", config: {} }], is_active: true, priority: 0 })}>New automation</Button>}>
      <Load q={q}>{(rules) => rules.length ? (
        <div className="grid gap-4 lg:grid-cols-2">
          {rules.map((r) => (
            <Card key={r.id} title={r.name} action={<Badge status={r.is_active ? "active" : "off"} />}>
              <p className="text-sm">{name(TRIGGERS, r.trigger_type)}{r.trigger_config.keywords && `: ${r.trigger_config.keywords}`}{r.trigger_config.time && `: ${r.trigger_config.time}`}</p>
              <p className="text-sm text-mut">{r.actions.map((a) => name(ACTIONS, a.type)).join(", then ")}. Ran {r.runs} times.</p>
              <div className="mt-3 flex gap-2">
                <Button kind="ghost" onClick={() => setEdit(r)}>Edit</Button>
                <Button kind="ghost" onClick={() => run(async () => { await api(`/automations/${r.id}/toggle`, { body: { is_active: !r.is_active } }); q.reload(); })}>{r.is_active ? "Turn off" : "Turn on"}</Button>
                <Button kind="plain" onClick={async () => { if (await confirm(`Delete "${r.name}" and its history?`, "Delete")) run(async () => { await api(`/automations/${r.id}`, { method: "DELETE" }); q.reload(); h.reload(); }); }}>Delete</Button>
              </div>
            </Card>
          ))}
        </div>
      ) : <Card><Empty title="No automations yet">For example, reply with your price list when someone sends PRICE.</Empty></Card>}</Load>
      <Card title="History"><Load q={h}>{(d) => d.length ? <DataTable cols={cols} rows={d} /> : <Empty title="Nothing has run yet" />}</Load></Card>
      {edit && <Editor rule={edit} close={() => setEdit(null)} done={() => { setEdit(null); q.reload(); }} />}
    </Page>
  );
}
