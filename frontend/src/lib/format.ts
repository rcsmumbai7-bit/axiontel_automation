/** The API sends UTC as "YYYY-MM-DD HH:MM:SS". */
export const utc = (s: string) => new Date(s.replace(" ", "T") + "Z");
export const dateTime = (s: string | null | undefined) => (s ? utc(s).toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" }) : "—");
export const ago = (s: string | null | undefined) => {
  if (!s) return "";
  const m = Math.floor((Date.now() - utc(s).getTime()) / 60000);
  if (m < 1) return "now";
  if (m < 60) return `${m}m`;
  if (m < 1440) return `${Math.floor(m / 60)}h`;
  return utc(s).toLocaleDateString(undefined, { day: "numeric", month: "short" });
};
export const label = (s: string | null | undefined) => (s ?? "").replace(/_/g, " ").toLowerCase().replace(/^./, (c) => c.toUpperCase());
export const pct = (a: number, b: number) => (b ? `${((a / b) * 100).toFixed(1)}%` : "—");
export const phone = (p: string | null | undefined) => (p ? `+${p}` : "Number hidden");
export const isoDay = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
export const daysBack = (n: number) => {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return isoDay(d);
};
