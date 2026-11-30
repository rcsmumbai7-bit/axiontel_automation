export type TagT = { id: number; name: string; color: string; contacts?: number };
export type Contact = { id: number; name: string; phone: string | null; email: string | null; company: string | null; opt_in_status: "unknown" | "opted_in" | "opted_out"; source: string; created_at: string; tags: TagT[] };
export type Paged<T> = { items: T[]; total: number; page: number; per_page: number };
export type NumberT = { id: number; whatsapp_account_id: number; phone_number_id: string; display_number: string | null; verified_name: string | null; quality_rating: string | null; messaging_limit: number | null; status: string | null };
export type Account = { id: number; waba_id: string; name: string | null; status: string; last_error: string | null; last_checked_at: string | null; last_success_at: string | null; token_status: string; token_expires_at: string | null; templates_synced_at: string | null; numbers: NumberT[] };
export type TemplateT = {
  id: number; whatsapp_account_id: number; name: string; language: string; category: string; status: string; rejected_reason: string | null; account_name: string | null;
  components: { type: string; format?: string; text?: string; buttons?: { type: string; text?: string }[] }[];
  spec: { supported: boolean; reason: string | null; variables: { key: string; label: string }[] };
};
export type Vars = Record<string, { source: string; value: string }>;
export type Stats = { total: number; pending: number; skipped: number; queued: number; sent: number; delivered: number; read: number; failed: number; cancelled: number };
export type Campaign = { id: number; name: string; status: string; pause_reason: string | null; scheduled_at: string | null; started_at: string | null; created_at: string; template: string; stats: Stats };
export type Member = { id: number; name: string; email: string; role: "owner" | "admin" | "manager" | "agent"; created_at: string };
export type Totals = { total: number; received: number; sent: number; delivered: number; read: number; failed: number; unconfirmed: number; queued: number };
export type Day = { date: string; sent: number; received: number; delivered: number; read: number; failed: number; contacts: number };
