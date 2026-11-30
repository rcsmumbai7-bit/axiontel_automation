"use client";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { BarChart3, Bell, LayoutDashboard, LogOut, Megaphone, Menu, MessagesSquare, Moon, Settings, ShieldCheck, FileText, Users, Workflow } from "lucide-react";
import { api, useApi } from "@/lib/api";
import { logout, Role, useAuth } from "@/lib/auth";
import { ago } from "@/lib/format";
import { Brand } from "@/components/brand";
import { Button, cx, Modal, Problem, Skeleton, useUi } from "@/components/ui";

const NAV: [string, string, React.ComponentType<{ className?: string }>, Role][] = [
  ["/dashboard/", "Dashboard", LayoutDashboard, "agent"],
  ["/inbox/", "Inbox", MessagesSquare, "agent"],
  ["/contacts/", "Contacts", Users, "agent"],
  ["/templates/", "Templates", FileText, "agent"],
  ["/campaigns/", "Campaigns", Megaphone, "manager"],
  ["/automations/", "Automations", Workflow, "manager"],
  ["/analytics/", "Analytics", BarChart3, "manager"],
  ["/settings/", "Settings", Settings, "agent"],
];

function Notifications() {
  const q = useApi<{ unread: number; items: { id: number; body: string; link: string | null; read_at: string | null; created_at: string }[] }>("/notifications", 30000);
  const [open, setOpen] = useState(false);
  const { run } = useUi();
  const n = q.data?.unread ?? 0;
  return (
    <>
      <Button kind="plain" aria-label={n ? `Notifications, ${n} unread` : "Notifications"} onClick={() => setOpen(true)} className="relative">
        <Bell className="size-5" />
        {n > 0 && <span className="absolute right-1 top-0 rounded-full bg-[#c42b2b] px-1 text-[10px] text-white">{n > 99 ? "99+" : n}</span>}
      </Button>
      {open && (
        <Modal title="Notifications" onClose={() => setOpen(false)}>
          {n > 0 && <Button kind="ghost" className="mb-3" onClick={() => run(async () => { await api("/notifications/read", { body: {} }); q.reload(); })}>Mark all as read</Button>}
          {!q.data?.items.length && <p className="text-sm text-mut">Nothing yet.</p>}
          <ul className="space-y-1">
            {q.data?.items.map((i) => (
              <li key={i.id}>
                <Link href={i.link ?? "/dashboard/"} onClick={() => setOpen(false)} className={cx("flex justify-between gap-3 rounded-lg px-3 py-2 text-sm hover:bg-soft", !i.read_at && "font-medium")}>
                  <span>{i.body}</span><span className="text-xs text-mut">{ago(i.created_at)}</span>
                </Link>
              </li>
            ))}
          </ul>
        </Modal>
      )}
    </>
  );
}

export default function AppLayout({ children }: { children: React.ReactNode }) {
  const { me, loading, error, can } = useAuth();
  const path = usePathname();
  const router = useRouter();
  const { run } = useUi();
  const [menu, setMenu] = useState(false);
  const isAdmin = path.startsWith("/admin");
  const target = loading || error ? null : !me ? "/login/" : !me.workspace && !isAdmin ? "/welcome/" : null;
  useEffect(() => {
    if (target) router.replace(target);
  }, [target, router]);

  if (error) return <Problem error={error} retry={() => window.location.reload()} />;
  if (loading || !me || target) return <div className="p-8"><Skeleton rows={6} /></div>;

  const links = NAV.filter((n) => can(n[3]));
  return (
    <div className="flex min-h-dvh">
      <aside className={cx("fixed inset-y-0 left-0 z-40 w-60 flex-col bg-navy p-4 text-white lg:sticky lg:top-0 lg:flex lg:h-dvh", menu ? "flex" : "hidden")}>
        <div className="px-2 py-2"><Brand light /></div>
        <nav aria-label="Main" className="mt-5 flex-1 space-y-1 overflow-y-auto">
          {[...links, ...(me.user.is_super_admin ? [["/admin/", "Admin", ShieldCheck, "agent"] as (typeof NAV)[number]] : [])].map(([href, text, Icon]) => (
            <Link key={href} href={href} onClick={() => setMenu(false)} aria-current={path.startsWith(href) ? "page" : undefined} className={cx("flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition", path.startsWith(href) ? "bg-brand text-white" : "text-white/75 hover:bg-white/10 hover:text-white")}>
              <Icon className="size-4" /> {text}
            </Link>
          ))}
        </nav>
        <div className="border-t border-white/15 px-2 pt-3 text-sm">
          <p className="truncate font-medium">{me.user.name}</p>
          <p className="truncate text-xs text-white/60">{me.user.email}</p>
        </div>
      </aside>
      {menu && <button aria-label="Close menu" className="fixed inset-0 z-30 bg-navy/60 lg:hidden" onClick={() => setMenu(false)} />}
      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-20 flex h-14 items-center gap-1 border-b border-line bg-card px-2 sm:px-4">
          <Button kind="plain" className="lg:hidden" aria-label="Open menu" onClick={() => setMenu(true)}><Menu className="size-5" /></Button>
          <select
            aria-label="Workspace"
            value={me.workspace?.id ?? ""}
            className="min-w-0 max-w-48 truncate rounded-lg bg-transparent px-2 py-1 text-sm font-medium"
            onChange={(e) => {
              const v = e.target.value;
              if (v === "new") router.push("/welcome/");
              // A full load drops every cached record from the previous workspace.
              else run(async () => { await api("/workspaces/switch", { body: { workspace_id: Number(v) } }); window.location.assign("/dashboard/"); });
            }}
          >
            {!me.workspace && <option value="">No workspace</option>}
            {me.workspaces.map((w) => <option key={w.id} value={w.id} className="bg-card">{w.name}</option>)}
            <option value="new" className="bg-card">+ New workspace</option>
          </select>
          <span className="flex-1" />
          {me.workspace && <Notifications />}
          <Button kind="plain" aria-label="Toggle dark mode" onClick={() => { const d = document.documentElement.classList.toggle("dark"); try { localStorage.setItem("theme", d ? "dark" : "light"); } catch {} }}><Moon className="size-5" /></Button>
          <Button kind="plain" aria-label="Sign out" onClick={logout}><LogOut className="size-5" /></Button>
        </header>
        <main className="min-w-0 flex-1">{children}</main>
      </div>
    </div>
  );
}
