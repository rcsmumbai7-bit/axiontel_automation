"use client";
import { createContext, useCallback, useContext, useEffect, useId, useMemo, useRef, useState } from "react";
import { createColumnHelper, tableFeatures, useTable } from "@tanstack/react-table";
import { AlertCircle, CheckCircle2, Inbox, Loader2, X } from "lucide-react";
import { errText } from "@/lib/api";
import { label } from "@/lib/format";

export const cx = (...c: (string | false | null | undefined)[]) => c.filter(Boolean).join(" ");

// ---- toasts and confirmation ----
type Ui = { toast: (m: string, bad?: boolean) => void; confirm: (m: string, yes?: string) => Promise<boolean>; run: (f: () => Promise<unknown>, ok?: string) => Promise<boolean> };
const C = createContext<Ui>({ toast: () => {}, confirm: async () => false, run: async () => false });
export const useUi = () => useContext(C);

export function UiProvider({ children }: { children: React.ReactNode }) {
  const [toasts, setToasts] = useState<{ id: number; m: string; bad: boolean }[]>([]);
  const [ask, setAsk] = useState<{ m: string; yes: string; done: (b: boolean) => void } | null>(null);
  const next = useRef(0);
  const tray = useRef<HTMLDivElement>(null);
  // Re-showing the popover lifts toasts above any open <dialog>.
  useEffect(() => {
    tray.current?.hidePopover?.();
    if (toasts.length) tray.current?.showPopover?.();
  }, [toasts, ask]);
  const toast = useCallback((m: string, bad = false) => {
    const id = next.current++;
    setToasts((t) => [...t, { id, m, bad }]);
    setTimeout(() => setToasts((t) => t.filter((x) => x.id !== id)), bad ? 7000 : 4000);
  }, []);
  const confirm = useCallback((m: string, yes = "Confirm") => new Promise<boolean>((done) => setAsk({ m, yes, done })), []);
  const run = useCallback(
    async (f: () => Promise<unknown>, ok?: string) => {
      try {
        await f();
        if (ok) toast(ok);
        return true;
      } catch (e) {
        toast(errText(e), true);
        return false;
      }
    },
    [toast],
  );
  const v = useMemo(() => ({ toast, confirm, run }), [toast, confirm, run]);
  const answer = (b: boolean) => {
    ask?.done(b);
    setAsk(null);
  };
  return (
    <C.Provider value={v}>
      {children}
      {ask && (
        <Modal title="Please confirm" onClose={() => answer(false)}>
          <p className="text-sm text-mut">{ask.m}</p>
          <div className="mt-5 flex justify-end gap-2">
            <Button kind="ghost" onClick={() => answer(false)}>Cancel</Button>
            <Button kind="danger" onClick={() => answer(true)}>{ask.yes}</Button>
          </div>
        </Modal>
      )}
      <div ref={tray} popover="manual" role="status" aria-live="polite" className="fixed inset-auto bottom-4 right-4 m-0 flex-col items-end gap-2 bg-transparent open:flex [&:popover-open]:flex">
        {toasts.map((t) => (
          <div key={t.id} className="flex max-w-sm items-start gap-2 rounded-lg border border-line bg-card px-4 py-3 text-sm shadow-lg">
            {t.bad ? <AlertCircle className="mt-0.5 size-4 shrink-0 text-bad" /> : <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-good" />}
            <span className="break-words">{t.m}</span>
          </div>
        ))}
      </div>
    </C.Provider>
  );
}

// ---- controls ----
const KIND = {
  primary: "bg-brand text-white hover:brightness-110",
  ghost: "border border-line bg-card text-ink hover:bg-soft",
  danger: "bg-[#c42b2b] text-white hover:brightness-110",
  plain: "text-mut hover:bg-soft hover:text-ink",
};
export function Button({ kind = "primary", busy, className, children, ...p }: React.ButtonHTMLAttributes<HTMLButtonElement> & { kind?: keyof typeof KIND; busy?: boolean }) {
  return (
    <button type="button" {...p} disabled={busy || p.disabled} className={cx("inline-flex min-h-9 items-center justify-center gap-2 rounded-lg px-3.5 py-1.5 text-sm font-medium transition disabled:opacity-50", KIND[kind], className)}>
      {busy && <Loader2 className="size-4 animate-spin" aria-hidden />}
      {children}
    </button>
  );
}

export const linkBtn = "inline-flex min-h-9 items-center justify-center rounded-lg bg-brand px-3.5 py-1.5 text-sm font-medium text-white transition hover:brightness-110";

export const inputCls = "w-full min-h-9 rounded-lg border border-line bg-card px-3 py-1.5 text-sm text-ink placeholder:text-mut/70 focus:border-brand";

export function Field({ label: l, error, hint, children }: { label: string; error?: string; hint?: string; children: (p: { id: string; "aria-invalid": boolean; "aria-describedby"?: string }) => React.ReactNode }) {
  const id = useId();
  const d = error || hint ? `${id}-d` : undefined;
  return (
    <div>
      <label htmlFor={id} className="mb-1 block text-sm font-medium">{l}</label>
      {children({ id, "aria-invalid": !!error, "aria-describedby": d })}
      {(error || hint) && <p id={d} className={cx("mt-1 text-xs", error ? "text-bad" : "text-mut")}>{error || hint}</p>}
    </div>
  );
}
type FP = { label: string; error?: string; hint?: string };
export function Input({ label: l, error, hint, ref, className, ...p }: FP & React.ComponentProps<"input">) {
  return <Field label={l} error={error} hint={hint}>{(a) => <input {...a} {...p} ref={ref} className={cx(inputCls, className)} />}</Field>;
}
export function Textarea({ label: l, error, hint, ref, ...p }: FP & React.ComponentProps<"textarea">) {
  return <Field label={l} error={error} hint={hint}>{(a) => <textarea rows={4} {...a} {...p} ref={ref} className={inputCls} />}</Field>;
}
export function Select({ label: l, error, hint, options, ref, ...p }: FP & React.ComponentProps<"select"> & { options: readonly (readonly [string | number, string])[] }) {
  return (
    <Field label={l} error={error} hint={hint}>
      {(a) => (
        <select {...a} {...p} ref={ref} className={inputCls}>
          {options.map(([v, t]) => <option key={v} value={v}>{t}</option>)}
        </select>
      )}
    </Field>
  );
}
export function Check({ label: l, ref, ...p }: { label: string } & React.ComponentProps<"input">) {
  return (
    <label className="flex items-center gap-2 text-sm">
      <input type="checkbox" {...p} ref={ref} className="size-4 accent-[var(--brand)]" />
      {l}
    </label>
  );
}

// ---- surfaces ----
export function Card({ title, action, children, className }: { title?: string; action?: React.ReactNode; children: React.ReactNode; className?: string }) {
  return (
    <section className={cx("min-w-0 rounded-xl border border-line bg-card p-5 shadow-sm", className)}>
      {(title || action) && (
        <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
          {title && <h2 className="font-semibold">{title}</h2>}
          {action}
        </div>
      )}
      {children}
    </section>
  );
}
export function Page({ title, sub, action, children }: { title: string; sub?: string; action?: React.ReactNode; children: React.ReactNode }) {
  return (
    <div className="mx-auto max-w-7xl space-y-5 p-4 sm:p-6">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
          {sub && <p className="mt-1 text-sm text-mut">{sub}</p>}
        </div>
        <div className="flex flex-wrap gap-2">{action}</div>
      </div>
      {children}
    </div>
  );
}

const TONE: Record<string, string> = {
  good: "bg-good/10 text-good", warn: "bg-warn/10 text-warn", bad: "bg-bad/10 text-bad", info: "bg-brand/10 text-brand-ink", mut: "bg-soft text-mut",
};
const STATUS: Record<string, string> = {
  connected: "good", active: "good", approved: "good", completed: "good", success: "good", opted_in: "good", open: "good", read: "good", delivered: "good", green: "good", processed: "good",
  running: "info", scheduled: "info", sent: "info", trialing: "info", processing: "info",
  pending: "warn", paused: "warn", valid: "good", invalid: "bad", expired: "bad", partial: "warn", past_due: "warn", yellow: "warn", queued: "warn", skipped: "warn", in_appeal: "warn",
  failed: "bad", error: "bad", rejected: "bad", opted_out: "bad", suspended: "bad", disabled: "bad", red: "bad", cancelled: "mut",
};
export function Badge({ status, children }: { status?: string | null; children?: React.ReactNode }) {
  return <span className={cx("inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium", TONE[STATUS[(status ?? "").toLowerCase()] ?? "mut"])}>{children ?? label(status)}</span>;
}
export function Tag({ t }: { t: { name: string; color: string } }) {
  return (
    <span className="inline-flex items-center gap-1.5 rounded-full border border-line px-2 py-0.5 text-xs">
      <span className="size-2 rounded-full" style={{ background: t.color }} aria-hidden />
      {t.name}
    </span>
  );
}

export function Modal({ title, onClose, children, wide }: { title: string; onClose: () => void; children: React.ReactNode; wide?: boolean }) {
  const ref = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    const d = ref.current;
    d?.showModal?.();
    return () => d?.close?.();
  }, []);
  return (
    // <dialog> gives focus trapping, Escape and inert background for free.
    <dialog ref={ref} aria-label={title} onCancel={(e) => { e.preventDefault(); onClose(); }} className={cx("m-auto max-h-[90dvh] w-[calc(100%-2rem)] overflow-y-auto rounded-xl border border-line bg-card p-5 text-ink shadow-2xl backdrop:bg-navy/60", wide ? "max-w-3xl" : "max-w-lg")}>
      <div className="mb-4 flex items-center justify-between gap-4">
        <h2 className="text-lg font-semibold">{title}</h2>
        <Button kind="plain" aria-label="Close" onClick={onClose}><X className="size-4" /></Button>
      </div>
      {children}
    </dialog>
  );
}

// ---- states ----
export function Skeleton({ rows = 4 }: { rows?: number }) {
  return (
    <div role="status" aria-label="Loading" className="space-y-3">
      {Array.from({ length: rows }, (_, i) => <div key={i} className="h-9 animate-pulse rounded-lg bg-soft" />)}
    </div>
  );
}
export function Empty({ title, children }: { title: string; children?: React.ReactNode }) {
  return (
    <div className="flex flex-col items-center gap-2 px-4 py-10 text-center">
      <Inbox className="size-8 text-mut" aria-hidden />
      <p className="font-medium">{title}</p>
      <div className="max-w-md text-sm text-mut">{children}</div>
    </div>
  );
}
export function Problem({ error, retry }: { error: string; retry?: () => void }) {
  return (
    <div role="alert" className="flex flex-col items-center gap-3 px-4 py-10 text-center">
      <AlertCircle className="size-8 text-bad" aria-hidden />
      <p className="text-sm">{error}</p>
      {retry && <Button kind="ghost" onClick={retry}>Try again</Button>}
    </div>
  );
}
/** Loading, error and loaded, in one place. */
export function Load<T>({ q, rows, children }: { q: { data?: T; error?: string; loading: boolean; reload: () => void }; rows?: number; children: (d: T) => React.ReactNode }) {
  if (q.error) return <Problem error={q.error} retry={q.reload} />;
  if (q.data === undefined) return <Skeleton rows={rows} />;
  return <>{children(q.data)}</>;
}

// ---- table ----
export type Col<T> = { head: string; cell: (r: T) => React.ReactNode };
const features = tableFeatures({});
export function DataTable<T extends { id: number }>({ cols, rows }: { cols: Col<T>[]; rows: T[] }) {
  const columns = useMemo(() => {
    const h = createColumnHelper<typeof features, T>();
    return cols.map((c, i) => h.display({ id: `${i}`, header: c.head, cell: (x) => c.cell(x.row.original) }));
  }, [cols]);
  const table = useTable({ features, columns, data: rows, getRowId: (r: T) => String(r.id) });
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead>
          {table.getHeaderGroups().map((g) => (
            <tr key={g.id} className="border-b border-line text-xs text-mut">
              {g.headers.map((h) => <th key={h.id} scope="col" className="whitespace-nowrap px-3 py-2 font-medium"><table.FlexRender header={h} /></th>)}
            </tr>
          ))}
        </thead>
        <tbody>
          {table.getRowModel().rows.map((r) => (
            <tr key={r.id} className="border-b border-line last:border-0 hover:bg-soft/50">
              {r.getAllCells().map((c) => <td key={c.id} className="px-3 py-2.5 align-middle"><table.FlexRender cell={c} /></td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
export function Pager({ page, per, total, go }: { page: number; per: number; total: number; go: (p: number) => void }) {
  const last = Math.max(1, Math.ceil(total / per));
  if (last === 1) return null;
  return (
    <nav aria-label="Pages" className="mt-4 flex items-center justify-between text-sm text-mut">
      <span>Page {page} of {last} ({total} total)</span>
      <span className="flex gap-2">
        <Button kind="ghost" disabled={page <= 1} onClick={() => go(page - 1)}>Previous</Button>
        <Button kind="ghost" disabled={page >= last} onClick={() => go(page + 1)}>Next</Button>
      </span>
    </nav>
  );
}
