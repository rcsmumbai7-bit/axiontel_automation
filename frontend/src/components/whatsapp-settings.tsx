"use client";
import { useEffect, useRef, useState } from "react";
import { api, useApi } from "@/lib/api";
import { dateTime } from "@/lib/format";
import { Account } from "@/lib/types";
import { useAuth } from "@/lib/auth";
import { Badge, Button, Card, Empty, Input, Load, useUi } from "./ui";

type Cfg = { app_id: string; config_id: string; graph_version: string; webhook_url: string; ready: boolean; webhook_ready: boolean; missing: string[]; server_account: boolean; embedded_signup: boolean; last_webhook_at: string | null };
type FBT = { init: (o: object) => void; login: (cb: (r: { authResponse?: { code?: string } | null }) => void, o: object) => void };
declare global {
  interface Window {
    FB?: FBT;
  }
}

type Step = { name: string; status: "ok" | "fail" | "skip"; detail: string };
function Steps({ steps }: { steps: Step[] }) {
  return (
    <ul role="status" className="space-y-1 rounded-lg bg-soft p-3 text-sm">
      {steps.map((s) => <li key={s.name} className="flex flex-wrap items-start gap-2"><Badge status={{ ok: "valid", fail: "failed", skip: "pending" }[s.status]}>{{ ok: "Passed", fail: "Failed", skip: "Not checked" }[s.status]}</Badge><span className="font-medium">{s.name}</span><span className="text-mut">{s.detail}</span></li>)}
    </ul>
  );
}
function TestButton({ path, after }: { path: string; after?: () => void }) {
  const [steps, setSteps] = useState<Step[]>([]);
  const [busy, setBusy] = useState(false);
  const { run } = useUi();
  return (
    <div className="space-y-2">
      <Button kind="ghost" busy={busy} onClick={async () => { setBusy(true); setSteps([]); await run(async () => setSteps(await api<Step[]>(path, { body: {} }))); after?.(); setBusy(false); }}>Test connection with Meta</Button>
      {steps.length > 0 && <Steps steps={steps} />}
    </div>
  );
}

/** The operator's own account, whose token stays on the server. */
function ServerAccount({ cfg, done }: { cfg: Cfg; done: () => void }) {
  const [busy, setBusy] = useState(false);
  const { run } = useUi();
  return (
    <Card title="Server settings">
      <div className="space-y-3">
        {cfg.missing.length > 0 && <p className="text-sm text-warn">Not set on the server: {cfg.missing.join(", ")}</p>}
        <TestButton path="/whatsapp/server/test" />
        {cfg.server_account && <Button busy={busy} onClick={async () => { setBusy(true); if (await run(() => api("/whatsapp/server/connect", { body: {} }), "WhatsApp connected")) done(); setBusy(false); }}>Connect this account to the workspace</Button>}
      </div>
    </Card>
  );
}

/** Meta Embedded Signup v4. The code and the account ids arrive separately, in either order. */
function EmbeddedSignup({ cfg, done }: { cfg: Cfg; done: () => void }) {
  const [ready, setReady] = useState(false);
  const [pin, setPin] = useState("");
  const [busy, setBusy] = useState(false);
  const got = useRef<{ code?: string; waba?: string; num?: string; sent?: boolean }>({});
  const { run, toast } = useUi();
  const go = useRef(() => {});
  useEffect(() => {
    go.current = async () => {
      const g = got.current;
      if (!g.code || !g.waba || g.sent) return;
      g.sent = true;
      setBusy(true);
      if (await run(() => api("/whatsapp", { body: { code: g.code, waba_id: g.waba, phone_number_id: g.num ?? "", ...(pin ? { pin } : {}) } }), "WhatsApp connected")) done();
      setBusy(false);
    };
  });
  useEffect(() => {
    const onMsg = (e: MessageEvent) => {
      if (!/^https:\/\/([a-z0-9-]+\.)*facebook\.com$/.test(e.origin)) return;
      try {
        const d = JSON.parse(e.data);
        if (d.type !== "WA_EMBEDDED_SIGNUP") return;
        if (String(d.event).startsWith("FINISH")) {
          got.current.waba = d.data?.waba_id ?? d.data?.messaging_account_ids?.[0];
          got.current.num = d.data?.phone_number_id;
          go.current();
        } else if (d.event === "ERROR") toast(d.data?.error_message ?? "Meta reported an error", true);
      } catch {
        // Other Facebook messages are not JSON.
      }
    };
    window.addEventListener("message", onMsg);
    const init = () => {
      window.FB?.init({ appId: cfg.app_id, autoLogAppEvents: false, xfbml: false, version: cfg.graph_version });
      setReady(true);
    };
    if (window.FB) queueMicrotask(init);
    else {
      const s = document.createElement("script");
      s.src = "https://connect.facebook.net/en_US/sdk.js";
      s.async = true;
      s.crossOrigin = "anonymous";
      s.onload = init;
      s.onerror = () => toast("Could not load Meta's sign-in. An ad blocker may be blocking it.", true);
      document.body.appendChild(s);
    }
    return () => window.removeEventListener("message", onMsg);
  }, [cfg, toast]);
  return (
    <div className="space-y-3">
      <p className="text-sm text-mut">Sign in with Facebook to choose or create your WhatsApp Business account.</p>
      <Input label="Two-step PIN for the number" inputMode="numeric" maxLength={6} pattern="\d{6}" hint="6 digits. Needed to activate a new number. If the number already has a PIN, enter that one." value={pin} onChange={(e) => setPin(e.target.value)} />
      <Button busy={busy} disabled={!ready || (pin !== "" && !/^\d{6}$/.test(pin))} onClick={() => {
        got.current = {};
        window.FB?.login((r) => {
          if (r.authResponse?.code) {
            got.current.code = r.authResponse.code;
            go.current();
          }
        }, { config_id: cfg.config_id, response_type: "code", override_default_response_type: true, extras: { setup: {} } });
      }}>Connect with Facebook</Button>
    </div>
  );
}

export function WhatsAppSettings() {
  const q = useApi<{ accounts: Account[] }>("/whatsapp");
  const cfg = useApi<Cfg>("/whatsapp/config");
  const [f, setF] = useState({ waba_id: "", phone_number_id: "", access_token: "", pin: "" });
  const [busy, setBusy] = useState(false);
  const { run, confirm } = useUi();
  const { me } = useAuth();
  const on = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  return (
    <div className="space-y-5">
      <Card title="Connected accounts">
        <Load q={q}>{(d) => d.accounts.length ? <ul className="space-y-5">{d.accounts.map((a) => (
          <li key={a.id} className="space-y-2 text-sm">
            <div className="flex flex-wrap items-center gap-3"><span className="font-medium">{a.name || a.waba_id}</span><Badge status={a.status} /><span className="flex-1" />
              {a.status !== "disconnected" && <><Button kind="ghost" onClick={async () => { if (await confirm("Disconnect this account? Its access token is deleted, running campaigns pause and new messages stop arriving. History is kept.", "Disconnect")) run(async () => { await api(`/whatsapp/${a.id}`, { method: "DELETE" }); q.reload(); }, "Disconnected"); }}>Disconnect</Button></>}
            </div>
            <dl className="grid gap-x-6 gap-y-1 sm:grid-cols-2">
              <div><dt className="text-mut">Business account ID</dt><dd>{a.waba_id}</dd></div>
              <div><dt className="text-mut">Access token</dt><dd><Badge status={a.token_status} /> {a.token_expires_at ? `Expires ${dateTime(a.token_expires_at)}` : a.token_status === "valid" && "No expiry date"}</dd></div>
              <div><dt className="text-mut">Last successful connection</dt><dd>{a.last_success_at ? dateTime(a.last_success_at) : "Never"}</dd></div>
              <div><dt className="text-mut">Last checked</dt><dd>{a.last_checked_at ? dateTime(a.last_checked_at) : "Never"}</dd></div>
            </dl>
            {a.last_error && <p className="text-bad">{a.last_error}</p>}
            {a.status !== "disconnected" && <TestButton path={`/whatsapp/${a.id}/test`} after={q.reload} />}
            <ul className="space-y-1">{a.numbers.map((n) => <li key={n.id} className="flex flex-wrap gap-3 rounded-lg bg-soft px-3 py-2"><span className="font-medium">{n.display_number}</span><span>{n.verified_name}</span><span className="text-mut">ID {n.phone_number_id}</span>{n.quality_rating && <Badge status={n.quality_rating}>Quality {n.quality_rating.toLowerCase()}</Badge>}<span className="text-mut">{n.messaging_limit === null ? "Limit unknown, 250 assumed" : n.messaging_limit < 0 ? "Unlimited" : `${n.messaging_limit.toLocaleString()} new people per 24 hours`}</span></li>)}</ul>
          </li>))}</ul> : <Empty title="No accounts connected" />}</Load>
      </Card>
      {me?.user.is_super_admin && cfg.data && <ServerAccount cfg={cfg.data} done={q.reload} />}
      {cfg.data?.ready && !cfg.data.webhook_ready && <Card><p className="text-sm text-warn">You can connect and send, but incoming messages and delivery updates need WHATSAPP_WEBHOOK_VERIFY_TOKEN to be set on the server.</p></Card>}
      <Load q={cfg}>{(c) => !c.ready ? <Card title="Connect an account"><p className="text-sm text-warn">The Meta app is not configured on the server yet. The platform operator needs to set: {c.missing.filter((k) => k.startsWith("META_")).join(", ")}.</p></Card> : (
        <div className="grid gap-5 lg:grid-cols-2">
          {c.embedded_signup && <Card title="Connect with Meta"><EmbeddedSignup cfg={c} done={q.reload} /></Card>}
          <Card title="Connect with an access token">
            <form className="space-y-3" onSubmit={async (e) => { e.preventDefault(); setBusy(true); const { pin, ...b } = f; if (await run(() => api("/whatsapp", { body: { ...b, ...(pin ? { pin } : {}) } }), "WhatsApp connected")) { setF({ waba_id: "", phone_number_id: "", access_token: "", pin: "" }); q.reload(); } setBusy(false); }}>
              <p className="text-sm text-mut">For a system user token created in Meta Business Suite for this app. It is encrypted and never shown again.</p>
              <Input label="WhatsApp Business account ID" required inputMode="numeric" value={f.waba_id} onChange={on("waba_id")} />
              <Input label="Phone number ID" required inputMode="numeric" value={f.phone_number_id} onChange={on("phone_number_id")} />
              <Input label="Access token" required type="password" autoComplete="off" value={f.access_token} onChange={on("access_token")} />
              <Input label="Two-step PIN (only to register a new number)" inputMode="numeric" maxLength={6} autoComplete="off" value={f.pin} onChange={on("pin")} />
              <Button type="submit" busy={busy}>Connect</Button>
            </form>
          </Card>
        </div>
      )}</Load>
    </div>
  );
}

/** Platform-wide values. Secrets stay in config.php and are never sent to the browser. */
export function ApiSettings() {
  const cfg = useApi<Cfg>("/whatsapp/config");
  const { me } = useAuth();
  return (
    <Card title="API and webhook">
      <Load q={cfg}>{(c) => (
        <dl className="grid gap-3 text-sm sm:grid-cols-2">
          {([["Webhook URL", c.webhook_url], ["Meta app ID", c.app_id || "Not set"], ["Graph API version", c.graph_version], ["Embedded Signup", c.embedded_signup ? "On" : "Off"], ["Meta app credentials", c.ready ? "Configured" : "Missing"], ["Webhook verify token", c.webhook_ready ? "Configured" : "Missing"]] as const).map(([k, v]) => <div key={k}><dt className="text-mut">{k}</dt><dd className="break-all font-mono">{v}</dd></div>)}
          {me?.user.is_super_admin && <div><dt className="text-mut">Last webhook received</dt><dd>{c.last_webhook_at ? dateTime(c.last_webhook_at) : "Never"}</dd></div>}
        </dl>
      )}</Load>
    </Card>
  );
}
