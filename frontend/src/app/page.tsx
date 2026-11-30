"use client";
import { useRouter } from "next/navigation";
import { useEffect } from "react";
import { Skeleton } from "@/components/ui";

export default function Home() {
  const router = useRouter();
  useEffect(() => router.replace("/dashboard/"), [router]);
  return <div className="p-8"><Skeleton /></div>;
}
