"use client";
import { TemplateT, Vars } from "@/lib/types";
import { cx, inputCls, Select } from "./ui";

/** Shows a template the way a customer would see it. */
export function TemplatePreview({ t, vars = {} }: { t: TemplateT; vars?: Vars }) {
  const fill = (k: string, s = "") =>
    s.replace(/\{\{\s*(\w+)\s*\}\}/g, (m, n) => {
      const v = vars[`${k}:${n}`];
      return !v ? m : v.source === "static" ? v.value || m : `[${v.source}]`;
    });
  return (
    <div className="rounded-xl bg-[#e7f3ec] p-3 text-sm text-[#0b1437] dark:bg-[#16302a] dark:text-[#edf1ff]">
      {t.components.map((c, i) => {
        const type = c.type.toUpperCase();
        if (type === "HEADER") return <p key={i} className="mb-1 font-semibold">{c.format && c.format !== "TEXT" ? `[${c.format.toLowerCase()}]` : fill("header", c.text)}</p>;
        if (type === "BODY") return <p key={i} className="whitespace-pre-wrap break-words">{fill("body", c.text)}</p>;
        if (type === "FOOTER") return <p key={i} className="mt-1 text-xs opacity-75">{c.text}</p>;
        if (type === "BUTTONS") return <div key={i} className="mt-2 space-y-1">{c.buttons?.map((b, j) => <p key={j} className="rounded-md border border-current/20 px-2 py-1 text-center text-xs font-medium">{b.text ?? b.type}</p>)}</div>;
        return null;
      })}
    </div>
  );
}

export function VarsEditor({ t, vars, set }: { t: TemplateT; vars: Vars; set: (v: Vars) => void }) {
  if (!t.spec.supported) return <p className="text-sm text-bad">{t.spec.reason}</p>;
  return (
    <div className="space-y-3">
      {t.spec.variables.map(({ key, label }) => {
        const v = vars[key] ?? { source: "static", value: "" };
        const media = key.startsWith("media:");
        return (
          <div key={key} className={cx("grid gap-2", !media && "sm:grid-cols-2")}>
            {!media && <Select label={label} value={v.source} onChange={(e) => set({ ...vars, [key]: { ...v, source: e.target.value } })} options={[["static", "Fixed text"], ["name", "Contact name"], ["phone", "Contact phone"], ["email", "Contact email"], ["company", "Contact company"]]} />}
            <label className="block text-sm">
              <span className="mb-1 block font-medium">{media ? label : v.source === "static" ? "Text" : "Used if the contact has none"}</span>
              <input className={inputCls} value={v.value} onChange={(e) => set({ ...vars, [key]: { ...v, value: e.target.value } })} />
            </label>
          </div>
        );
      })}
    </div>
  );
}

export const sendable = (t: TemplateT) => t.status === "APPROVED" && t.spec.supported;
