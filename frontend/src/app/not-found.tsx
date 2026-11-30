import Link from "next/link";
import { Brand } from "@/components/brand";

export default function NotFound() {
  return (
    <main className="flex min-h-dvh flex-col items-center justify-center gap-4 p-6 text-center">
      <Brand />
      <h1 className="text-2xl font-semibold">Page not found</h1>
      <p className="text-mut">The address may be mistyped, or the page has moved.</p>
      <Link href="/dashboard/" className="font-medium text-brand-ink hover:underline">Go to the dashboard</Link>
    </main>
  );
}
