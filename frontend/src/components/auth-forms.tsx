"use client";
import { zodResolver } from "@hookform/resolvers/zod";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState, useSyncExternalStore } from "react";
import { useForm } from "react-hook-form";
import { z } from "zod";
import { api, ApiError, errText } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { Button, Input, Problem, Skeleton } from "./ui";

export const password = z.string().min(10, "Use at least 10 characters").refine((s) => new TextEncoder().encode(s).length <= 72, "Use at most 72 characters");
const email = z.email("Enter a valid email address");
const H = ({ t, s }: { t: string; s?: string }) => (
  <div className="mb-6">
    <h1 className="text-2xl font-semibold tracking-tight">{t}</h1>
    {s && <p className="mt-1 text-sm text-mut">{s}</p>}
  </div>
);
const A = ({ href, children }: { href: string; children: React.ReactNode }) => <Link href={href} className="font-medium text-brand-ink hover:underline">{children}</Link>;
const Err = ({ m }: { m?: string }) => (m ? <p role="alert" className="rounded-lg bg-bad/10 px-3 py-2 text-sm text-bad">{m}</p> : null);

// The token sits in the URL fragment, which browsers never send to servers or in Referer headers.
const noop = () => () => {};
function useToken() {
  return useSyncExternalStore(noop, () => new URLSearchParams(window.location.hash.slice(1)).get("token") ?? "", () => null);
}

function Resend({ email }: { email: string }) {
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  return (
    <div className="space-y-2">
      <Button kind="ghost" className="w-full" busy={busy} onClick={async () => {
        setBusy(true);
        setNote(await api("/auth/resend", { body: { email } }).then(() => "Verification email sent. Check your spam folder too.", errText));
        setBusy(false);
      }}>Resend verification email</Button>
      {note && <p role="status" className="text-sm text-mut">{note}</p>}
    </div>
  );
}

export function Login() {
  const { me, refresh } = useAuth();
  const router = useRouter();
  const [unverified, setUnverified] = useState("");
  const f = useForm({ resolver: zodResolver(z.object({ email, password: z.string().min(1, "Enter your password") })), defaultValues: { email: "", password: "" } });
  const dest = () => {
    let to = null;
    try {
      to = sessionStorage.getItem("invite");
    } catch {}
    return to ? `/accept-invite/#token=${to}` : "/dashboard/";
  };
  useEffect(() => {
    if (me) router.replace(dest());
  }, [me, router]);
  return (
    <>
      <H t="Sign in" s="Welcome back to AXIONTEL Automation." />
      <form
        noValidate
        className="space-y-4"
        onSubmit={f.handleSubmit(async (d) => {
          setUnverified("");
          try {
            await api("/auth/login", { body: d });
            await refresh();
          } catch (e) {
            if (e instanceof ApiError && e.errors?.email === "unverified") setUnverified(d.email);
            f.setError("root", { message: errText(e) });
          }
        })}
      >
        <Input label="Email" type="email" autoComplete="email" error={f.formState.errors.email?.message} {...f.register("email")} />
        <Input label="Password" type="password" autoComplete="current-password" error={f.formState.errors.password?.message} {...f.register("password")} />
        <Err m={f.formState.errors.root?.message} />
        {unverified && <Resend email={unverified} />}
        <Button type="submit" className="w-full" busy={f.formState.isSubmitting}>Sign in</Button>
      </form>
      <p className="mt-6 flex justify-between text-sm"><A href="/forgot-password/">Forgot password?</A><A href="/register/">Create account</A></p>
    </>
  );
}

export function Register() {
  const [sent, setSent] = useState("");
  const f = useForm({ resolver: zodResolver(z.object({ name: z.string().trim().min(1, "Enter your name").max(120), email, password })), defaultValues: { name: "", email: "", password: "" } });
  if (sent) return <><H t="Check your email" s={`If ${sent} can be registered, an email with a link is on its way. It can take a minute. Check your spam folder too.`} /><Resend email={sent} /><p className="mt-6 text-sm"><A href="/login/">Back to sign in</A></p></>;
  return (
    <>
      <H t="Create your account" />
      <form noValidate className="space-y-4" onSubmit={f.handleSubmit(async (d) => { try { await api("/auth/register", { body: d }); setSent(d.email); } catch (e) { f.setError("root", { message: errText(e) }); } })}>
        <Input label="Full name" autoComplete="name" error={f.formState.errors.name?.message} {...f.register("name")} />
        <Input label="Work email" type="email" autoComplete="email" error={f.formState.errors.email?.message} {...f.register("email")} />
        <Input label="Password" type="password" autoComplete="new-password" hint="At least 10 characters" error={f.formState.errors.password?.message} {...f.register("password")} />
        <Err m={f.formState.errors.root?.message} />
        <Button type="submit" className="w-full" busy={f.formState.isSubmitting}>Create account</Button>
      </form>
      <p className="mt-6 text-sm">Already registered? <A href="/login/">Sign in</A></p>
    </>
  );
}

export function Forgot() {
  const [sent, setSent] = useState(false);
  const f = useForm({ resolver: zodResolver(z.object({ email })), defaultValues: { email: "" } });
  if (sent) return <><H t="Check your email" s="If that account exists, a reset link is on its way." /><A href="/login/">Back to sign in</A></>;
  return (
    <>
      <H t="Reset your password" s="We will email you a link." />
      <form noValidate className="space-y-4" onSubmit={f.handleSubmit(async (d) => { try { await api("/auth/forgot", { body: d }); setSent(true); } catch (e) { f.setError("root", { message: errText(e) }); } })}>
        <Input label="Email" type="email" autoComplete="email" error={f.formState.errors.email?.message} {...f.register("email")} />
        <Err m={f.formState.errors.root?.message} />
        <Button type="submit" className="w-full" busy={f.formState.isSubmitting}>Send link</Button>
      </form>
      <p className="mt-6 text-sm"><A href="/login/">Back to sign in</A></p>
    </>
  );
}

export function Reset() {
  const token = useToken();
  const [done, setDone] = useState(false);
  const f = useForm({ resolver: zodResolver(z.object({ password })), defaultValues: { password: "" } });
  if (done) return <><H t="Password changed" s="You have been signed out everywhere." /><A href="/login/">Sign in</A></>;
  if (token === "") return <><H t="Link incomplete" s="Open the link from your email again." /><A href="/forgot-password/">Request a new link</A></>;
  return (
    <>
      <H t="Choose a new password" />
      <form noValidate className="space-y-4" onSubmit={f.handleSubmit(async (d) => { try { await api("/auth/reset", { body: { ...d, token } }); setDone(true); } catch (e) { f.setError("root", { message: errText(e) }); } })}>
        <Input label="New password" type="password" autoComplete="new-password" hint="At least 10 characters" error={f.formState.errors.password?.message} {...f.register("password")} />
        <Err m={f.formState.errors.root?.message} />
        <Button type="submit" className="w-full" busy={f.formState.isSubmitting}>Change password</Button>
      </form>
    </>
  );
}

export function Verify() {
  const token = useToken();
  const [s, set] = useState("");
  const [busy, setBusy] = useState(false);
  if (s === "ok") return <><H t="Email verified" /><A href="/login/">Sign in</A></>;
  // A click, not page load, uses the token: mail scanners open links automatically.
  return (
    <>
      <H t="Verify your email" s={token === "" ? "This link is incomplete. Open it from your email again." : undefined} />
      <Err m={s} />
      {token !== "" && <Button className="mt-4 w-full" busy={busy} onClick={async () => { setBusy(true); try { await api("/auth/verify", { body: { token } }); set("ok"); } catch (e) { set(errText(e)); } setBusy(false); }}>Verify email</Button>}
    </>
  );
}

export function AcceptInvite() {
  const token = useToken();
  const { me, loading } = useAuth();
  const [err, setErr] = useState("");
  useEffect(() => {
    // Remembered so the person lands back here after signing in.
    try {
      if (token) sessionStorage.setItem("invite", token);
    } catch {}
  }, [token]);
  if (loading || token === null) return <Skeleton />;
  if (!token) return <Problem error="This invitation link is incomplete." />;
  if (!me) return <><H t="You are invited" s="Sign in with the email address that received the invitation, or create an account with it." /><p className="flex gap-6"><A href="/login/">Sign in</A><A href="/register/">Create account</A></p></>;
  return (
    <>
      <H t="Join workspace" s={`Signed in as ${me.user.email}`} />
      <Err m={err} />
      <Button className="mt-4 w-full" onClick={async () => { try { await api("/invitations/accept", { body: { token } }); try { sessionStorage.removeItem("invite"); } catch {} window.location.assign("/dashboard/"); } catch (e) { setErr(errText(e)); } }}>Accept invitation</Button>
      <p className="mt-6 text-sm"><Link href="/dashboard/" className="text-mut" onClick={() => { try { sessionStorage.removeItem("invite"); } catch {} }}>Not now</Link></p>
    </>
  );
}

export function Welcome() {
  const { me, loading } = useAuth();
  const router = useRouter();
  const f = useForm({ resolver: zodResolver(z.object({ name: z.string().trim().min(1, "Enter your business name").max(120) })), defaultValues: { name: "" } });
  useEffect(() => {
    if (!loading && !me) router.replace("/login/");
  }, [loading, me, router]);
  if (!me) return <Skeleton />;
  return (
    <>
      <H t="Create a workspace" s="Each business has its own workspace, contacts and WhatsApp accounts." />
      <form noValidate className="space-y-4" onSubmit={f.handleSubmit(async (d) => {
        let timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
        if (timezone === "Asia/Calcutta") timezone = "Asia/Kolkata"; // Chrome's legacy name
        try { await api("/workspaces", { body: { ...d, timezone } }); window.location.assign("/dashboard/"); } catch (e) { f.setError("root", { message: errText(e) }); }
      })}>
        <Input label="Business name" autoComplete="organization" error={f.formState.errors.name?.message} {...f.register("name")} />
        <Err m={f.formState.errors.root?.message} />
        <Button type="submit" className="w-full" busy={f.formState.isSubmitting}>Create workspace</Button>
      </form>
    </>
  );
}
