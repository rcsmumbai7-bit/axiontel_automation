"use client";
import { useCallback, useEffect, useRef, useState } from "react";

export const BASE = "/api/v1";
let csrf = "";
export const setCsrf = (t: string) => {
  csrf = t;
};

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public errors: Record<string, string> | null = null,
  ) {
    super(message);
  }
}

export async function api<T = unknown>(path: string, opts: { method?: string; body?: unknown; signal?: AbortSignal } = {}): Promise<T> {
  const form = opts.body instanceof FormData;
  let res: Response;
  try {
    res = await fetch(BASE + path, {
      method: opts.method ?? (opts.body === undefined ? "GET" : "POST"),
      credentials: "same-origin",
      signal: opts.signal,
      headers: {
        "X-Requested-With": "axiontel",
        "X-CSRF-Token": csrf,
        ...(opts.body !== undefined && !form ? { "Content-Type": "application/json" } : {}),
      },
      body: opts.body === undefined ? undefined : form ? (opts.body as FormData) : JSON.stringify(opts.body),
    });
  } catch (e) {
    if (e instanceof DOMException && e.name === "AbortError") throw e;
    throw new ApiError(0, "Cannot reach the server. Check your connection.");
  }
  const j = await res.json().catch(() => null);
  if (!res.ok || !j?.success) {
    // The session ended elsewhere; a full load clears all in-memory data.
    if (res.status === 401 && !path.startsWith("/auth/")) window.location.assign("/login/");
    throw new ApiError(res.status, j?.message ?? "The server returned an unexpected response.", j?.errors ?? null);
  }
  return j.data as T;
}

export const errText = (e: unknown) => (e instanceof Error ? e.message : "Something went wrong");

/** Loads a path, optionally polling. Never overlaps requests and pauses while the tab is hidden. */
export function useApi<T>(path: string | null, poll = 0) {
  const [state, setState] = useState<{ path: string | null; data?: T; error?: string }>({ path: null });
  const [tick, setTick] = useState(0);
  const loaded = useRef<string | null>(null);

  useEffect(() => {
    if (!path) return;
    const ac = new AbortController();
    let timer: ReturnType<typeof setTimeout> | undefined;
    const run = async () => {
      if (!document.hidden || loaded.current !== path) {
        try {
          const data = await api<T>(path, { signal: ac.signal });
          loaded.current = path;
          setState({ path, data });
        } catch (e) {
          if (ac.signal.aborted) return;
          // Keep showing good data through a failed poll.
          setState((s) => (s.path === path && s.data !== undefined ? s : { path, error: errText(e) }));
        }
      }
      if (poll && !ac.signal.aborted) timer = setTimeout(run, poll);
    };
    run();
    return () => {
      ac.abort();
      clearTimeout(timer);
    };
  }, [path, poll, tick]);

  const reload = useCallback(() => setTick((t) => t + 1), []);
  const mine = state.path === path;
  return { data: mine ? state.data : undefined, error: mine ? state.error : undefined, loading: !!path && (!mine || (state.data === undefined && !state.error)), reload };
}
