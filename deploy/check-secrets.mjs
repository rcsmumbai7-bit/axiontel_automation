// Blocks commits that contain secrets. Checks what Git would commit: patterns everywhere, plus the real values in .local on this computer.
// Never prints a secret, only the file and the kind.
import { execFileSync } from "node:child_process";
import { existsSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const git = (...a) => execFileSync("git", a, { cwd: root, maxBuffer: 1 << 28 });
const values = new Map();
for (const f of ["config.php", "mail.php", ".env", "login.txt"]) {
  const p = join(root, ".local", f);
  if (!existsSync(p)) continue;
  const t = readFileSync(p, "utf8");
  for (const m of t.matchAll(/['"](app_secret|app_key|pass|access_token|verify_token)['"]\s*=>\s*(?:'((?:\\.|[^'\\]){6,})'|"([^"]{6,})")/g)) values.set(`${f} ${m[1]}`, m[2] ?? m[3]);
  for (const m of t.matchAll(/^(\w*(?:SECRET|TOKEN)\w*)\s*=\s*(\S{6,})/gm)) values.set(`${f} ${m[1]}`, m[2]);
  const pw = t.match(/password: (\S{6,})/);
  if (pw) values.set(f, pw[1]);
}
const patterns = [
  ["Meta access token", /\bEAA[A-Za-z0-9]{40,}/],
  ["GitHub token", /\b(gh[pousr]_[A-Za-z0-9]{30,}|github_pat_\w{30,})/],
  ["private key", /-----BEGIN [A-Z ]*PRIVATE KEY-----/],
  ["filled-in password or secret", /['"](pass|app_secret|app_key|access_token|verify_token)['"]\s*=>\s*['"](?!\$|[A-Z_]+['"])[^'"]+['"]/],
  ["filled-in environment value", /^(META_APP_SECRET|WHATSAPP_ACCESS_TOKEN|WHATSAPP_WEBHOOK_VERIFY_TOKEN)=\S/m],
];
// Test fixtures hold made-up values on purpose; real values and tokens are still checked there.
const fixtures = /^backend\/tests\//;
const never = /(^|\/)(\.local\/|config\.php$|backend-path\.php$|mail\.php$)|(^|\/)\.env(?!\.example$)|\.(pem|key|sql\.gz)$/;
const bad = [];
for (const f of git("ls-files", "-z", "--cached").toString().split("\0").filter(Boolean)) {
  if (never.test(f)) bad.push(`${f}: this file must never be committed`);
  const t = git("show", `:${f}`).toString("latin1");
  for (const [k, v] of values) if (t.includes(v)) bad.push(`${f}: contains your real ${k}`);
  for (const [k, re] of patterns) if (!(k.startsWith("filled-in") && fixtures.test(f)) && re.test(t)) bad.push(`${f}: ${k}`);
}
if (bad.length) {
  console.error("BLOCKED, secrets found:\n  " + [...new Set(bad)].join("\n  "));
  process.exit(1);
}
console.log(`No secrets found (${values.size} local values checked)`);
