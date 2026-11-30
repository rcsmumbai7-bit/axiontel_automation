// Run after `npm run build`. Produces deploy/build/public_html (web root) and deploy/build/axiontel_private (outside the web root).
import { cpSync, existsSync, mkdirSync, readdirSync, renameSync, rmSync, writeFileSync } from "node:fs";
import { dirname, join, relative, sep } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(root, "deploy/build");
const web = join(out, "public_html");
const priv = join(out, "axiontel_private");
if (!existsSync(join(root, "frontend/out/index.html"))) throw new Error("Run `npm run build` in frontend first");
rmSync(out, { recursive: true, force: true });
cpSync(join(root, "frontend/out"), web, { recursive: true });
// Built on Windows, Next writes prefetch files as __next.a/b/c.txt but the browser asks for __next.a.b.c.txt.
for (const e of readdirSync(web, { recursive: true, withFileTypes: true })) {
  if (!e.isFile()) continue;
  const parts = relative(web, join(e.parentPath, e.name)).split(sep);
  const i = parts.findIndex((s) => s.startsWith("__next."));
  if (i >= 0 && i < parts.length - 1) renameSync(join(web, ...parts), join(web, ...parts.slice(0, i), parts.slice(i).join(".")));
}
cpSync(join(root, "deploy/htaccess"), join(web, ".htaccess"));
mkdirSync(join(web, "api"));
cpSync(join(root, "backend/public/api/index.php"), join(web, "api/index.php"));
writeFileSync(join(web, "api/backend-path.php"), "<?php\n// Absolute path of the private folder. Edit for your hosting account.\nreturn '/home/CHANGE_ME/axiontel_private';\n");
for (const d of ["app", "routes", "cron", "bin"]) cpSync(join(root, "backend", d), join(priv, d), { recursive: true });
for (const d of ["config", "storage/logs", "storage/mail", "storage/tmp"]) mkdirSync(join(priv, d), { recursive: true });
cpSync(join(root, "backend/config/config.example.php"), join(priv, "config/config.example.php"));
cpSync(join(root, "backend/config/.env.example"), join(priv, "config/.env.example"));
cpSync(join(root, "database/migrations"), join(priv, "database/migrations"), { recursive: true });
// Second line of defence if this folder is ever uploaded inside a web root by mistake.
writeFileSync(join(priv, ".htaccess"), "Require all denied\n");
console.log("Packaged in", out);
