// @vitest-environment jsdom
import { cleanup, render, renderHook, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { Login, password, Register } from "./components/auth-forms";
import { TemplatePreview, VarsEditor } from "./components/template";
import { Badge, DataTable, Load, UiProvider, useUi } from "./components/ui";
import { api, ApiError, setCsrf, useApi } from "./lib/api";
import { AuthProvider } from "./lib/auth";
import { label, pct, phone, utc } from "./lib/format";
import { TemplateT } from "./lib/types";

const replace = vi.fn();
const router = { replace, push: vi.fn() };
vi.mock("next/navigation", () => ({ useRouter: () => router }));
const reply = (data: unknown, status = 200, message = "ok", errors: unknown = null) => new Response(JSON.stringify({ success: status < 400, message, data, errors }), { status });
const fetchMock = vi.fn();
beforeEach(() => {
  vi.stubGlobal("fetch", fetchMock);
  fetchMock.mockReset();
  replace.mockReset();
});
afterEach(cleanup);

test("format helpers", () => {
  expect(utc("2026-11-30 10:00:00").toISOString()).toBe("2026-11-30T10:00:00.000Z");
  expect([pct(1, 0), pct(1, 4), label("OPTED_IN"), phone(null), phone("9198")]).toEqual(["—", "25.0%", "Opted in", "Number hidden", "+9198"]);
});

test("password rule counts bytes like the server", () => {
  expect(password.safeParse("short").success).toBe(false);
  expect(password.safeParse("long-enough-1").success).toBe(true);
  expect(password.safeParse("é".repeat(40)).success).toBe(false);
});

test("api sends the CSRF token and turns failures into ApiError", async () => {
  setCsrf("tok");
  fetchMock.mockResolvedValueOnce(reply({ a: 1 }));
  expect(await api("/x", { body: {} })).toEqual({ a: 1 });
  expect(fetchMock.mock.calls[0][1].headers).toMatchObject({ "X-CSRF-Token": "tok", "X-Requested-With": "axiontel" });
  fetchMock.mockResolvedValueOnce(reply(null, 422, "Bad", { f: "no" }));
  await expect(api("/x")).rejects.toMatchObject({ status: 422, errors: { f: "no" } });
  fetchMock.mockResolvedValueOnce(new Response("<html>", { status: 502 }));
  await expect(api("/x")).rejects.toBeInstanceOf(ApiError);
  fetchMock.mockRejectedValueOnce(new TypeError("net"));
  await expect(api("/x")).rejects.toMatchObject({ status: 0 });
});

test("useApi never shows the previous path's data", async () => {
  fetchMock.mockImplementation((u: string) => (u.endsWith("/1") ? Promise.resolve(reply("one")) : new Promise(() => {})));
  const h = renderHook(({ p }) => useApi<string>(p), { initialProps: { p: "/1" } });
  await waitFor(() => expect(h.result.current.data).toBe("one"));
  h.rerender({ p: "/2" });
  expect([h.result.current.data, h.result.current.loading]).toEqual([undefined, true]);
});

test("login validates, shows server errors, then navigates", async () => {
  const u = userEvent.setup();
  fetchMock.mockResolvedValueOnce(reply(null));
  render(<AuthProvider><Login /></AuthProvider>);
  await u.click(screen.getByRole("button", { name: "Sign in" }));
  expect(await screen.findByText("Enter a valid email address")).toBeTruthy();
  expect(fetchMock).toHaveBeenCalledTimes(1);
  await u.type(screen.getByLabelText("Email"), "a@example.com");
  await u.type(screen.getByLabelText("Password"), "x");
  fetchMock.mockResolvedValueOnce(reply(null, 401, "Email or password is incorrect"));
  await u.click(screen.getByRole("button", { name: "Sign in" }));
  expect((await screen.findByRole("alert")).textContent).toContain("incorrect");
  fetchMock.mockResolvedValueOnce(reply([])).mockResolvedValueOnce(reply({ user: {}, csrf: "c", role: null, workspace: null, workspaces: [] }));
  await u.click(screen.getByRole("button", { name: "Sign in" }));
  await waitFor(() => expect(replace).toHaveBeenCalledWith("/dashboard/"));
});

test("registration blocks weak passwords", async () => {
  const u = userEvent.setup();
  render(<Register />);
  await u.type(screen.getByLabelText("Full name"), "A");
  await u.type(screen.getByLabelText("Work email"), "a@example.com");
  await u.type(screen.getByLabelText("Password"), "short");
  await u.click(screen.getByRole("button", { name: "Create account" }));
  expect(await screen.findByText("Use at least 10 characters")).toBeTruthy();
  expect(fetchMock).not.toHaveBeenCalled();
});

test("after registering, the email can be resent", async () => {
  const u = userEvent.setup();
  fetchMock.mockImplementation(async () => reply([]));
  render(<Register />);
  await u.type(screen.getByLabelText("Full name"), "A");
  await u.type(screen.getByLabelText("Work email"), "a@example.com");
  await u.type(screen.getByLabelText("Password"), "correct-horse-1");
  await u.click(screen.getByRole("button", { name: "Create account" }));
  await u.click(await screen.findByRole("button", { name: "Resend verification email" }));
  expect((await screen.findByRole("status")).textContent).toContain("sent");
  expect(fetchMock.mock.calls.at(-1)).toMatchObject(["/api/v1/auth/resend", { body: JSON.stringify({ email: "a@example.com" }) }]);
});

const t = { components: [{ type: "BODY", text: "Hi {{1}}" }], spec: { supported: true, reason: null, variables: [{ key: "body:1", label: "Body {{1}}" }] } } as unknown as TemplateT;
test("template preview and variables", async () => {
  const r = render(<TemplatePreview t={t} vars={{ "body:1": { source: "static", value: "Asha" } }} />);
  expect(r.container.textContent).toBe("Hi Asha");
  const set = vi.fn();
  render(<VarsEditor t={t} vars={{}} set={set} />);
  await userEvent.selectOptions(screen.getByLabelText("Body {{1}}"), "name");
  expect(set).toHaveBeenCalledWith({ "body:1": { source: "name", value: "" } });
});

test("table, states and badges", () => {
  render(<DataTable cols={[{ head: "Name", cell: (r: { id: number; n: string }) => r.n }]} rows={[{ id: 1, n: "Row one" }]} />);
  expect(screen.getByText("Row one")).toBeTruthy();
  render(<Load q={{ error: "Broken", loading: false, reload: () => {} }}>{() => null}</Load>);
  expect(screen.getByRole("alert").textContent).toContain("Broken");
  render(<Badge status="opted_in" />);
  expect(screen.getByText("Opted in")).toBeTruthy();
});

test("confirm resolves with the choice and run reports errors", async () => {
  // jsdom has no showModal; open the dialog directly.
  HTMLDialogElement.prototype.showModal = function () { this.open = true; };
  HTMLDialogElement.prototype.close = function () { this.open = false; };
  const got = vi.fn();
  function T() {
    const { confirm, run } = useUi();
    return <><button onClick={async () => got(await confirm("Sure?", "Yes"))}>ask</button><button onClick={() => run(async () => { throw new Error("Nope"); })}>go</button></>;
  }
  render(<UiProvider><T /></UiProvider>);
  await userEvent.click(screen.getByText("ask"));
  await userEvent.click(screen.getByText("Yes"));
  await waitFor(() => expect(got).toHaveBeenCalledWith(true));
  await userEvent.click(screen.getByText("go"));
  expect(await screen.findByText("Nope")).toBeTruthy();
});
