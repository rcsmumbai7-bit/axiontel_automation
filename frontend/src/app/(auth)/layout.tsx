import { Brand, Mark } from "@/components/brand";

export default function AuthLayout({ children }: { children: React.ReactNode }) {
  return (
    <div className="grid min-h-dvh lg:grid-cols-2">
      <div className="relative hidden flex-col justify-between overflow-hidden bg-navy p-10 text-white lg:flex">
        <Brand light />
        <div className="relative z-10 max-w-md">
          <p className="text-3xl font-semibold leading-snug">Every customer conversation on WhatsApp, answered on time.</p>
          <p className="mt-4 text-white/70">Shared inbox, campaigns and automation on the official WhatsApp Cloud API.</p>
        </div>
        <Mark className="pointer-events-none absolute -bottom-24 -right-24 w-[30rem] opacity-15" />
      </div>
      <main className="flex items-center justify-center p-6">
        <div className="w-full max-w-sm">
          <div className="mb-8 lg:hidden"><Brand /></div>
          {children}
        </div>
      </main>
    </div>
  );
}
