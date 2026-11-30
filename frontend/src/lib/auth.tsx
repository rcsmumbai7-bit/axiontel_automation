"use client";
import { createContext, useCallback, useContext, useEffect, useState } from "react";
import { api, errText, setCsrf } from "./api";

export type Role = "agent" | "manager" | "admin" | "owner";
export type Me = {
  user: { id: number; name: string; email: string; is_super_admin: boolean; notification_prefs: Record<string, boolean> };
  csrf: string;
  role: Role | null;
  workspace: { id: number; name: string; timezone: string } | null;
  workspaces: { id: number; name: string; role: Role }[];
};
const RANK: Record<Role, number> = { agent: 1, manager: 2, admin: 3, owner: 4 };

type Ctx = { me: Me | null; loading: boolean; error: string; refresh: () => Promise<Me | null>; can: (r: Role) => boolean };
const C = createContext<Ctx>({ me: null, loading: true, error: "", refresh: async () => null, can: () => false });
export const useAuth = () => useContext(C);

const load = () =>
  api<Me | null>("/auth/me").then((m) => {
    setCsrf(m?.csrf ?? "");
    return m;
  });

export function AuthProvider({ children }: { children: React.ReactNode }) {
  const [s, set] = useState<{ me: Me | null; loading: boolean; error: string }>({ me: null, loading: true, error: "" });
  const refresh = useCallback(async () => {
    const me = await load();
    set({ me, loading: false, error: "" });
    return me;
  }, []);
  useEffect(() => {
    load().then(
      (me) => set({ me, loading: false, error: "" }),
      (e) => set({ me: null, loading: false, error: errText(e) }),
    );
  }, []);
  // Hides controls only. The server enforces every permission.
  const can = (r: Role) => !!s.me?.role && RANK[s.me.role] >= RANK[r];
  return <C.Provider value={{ ...s, refresh, can }}>{children}</C.Provider>;
}

export async function logout() {
  await api("/auth/logout", { method: "POST", body: {} }).catch(() => {});
  window.location.assign("/login/");
}
