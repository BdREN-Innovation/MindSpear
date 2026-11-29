"use client";

import Link from "next/link";
import { MonitorPlay, Radio, Users } from "lucide-react";
import { cn } from "@/lib/utils";
import { liveFor, people } from "./format";
import { useLiveSessions } from "./store";

/** Dashboard: everything the host is running right now, each with Return to live. Nothing when idle. */
export function LiveNowCard() {
	const { items } = useLiveSessions();
	if (items.length === 0) return null;
	return (
		<section aria-labelledby="live-now-heading" className="rounded-xl border border-red-light-3 bg-white p-4 dark:border-red/40 dark:bg-gray-dark sm:p-5">
			<h2 id="live-now-heading" className="flex items-center gap-2 text-lg font-bold text-dark dark:text-white">
				<Radio className="h-5 w-5 animate-pulse text-red motion-reduce:animate-none" aria-hidden /> Live now
			</h2>
			<ul className="mt-3 divide-y divide-stroke dark:divide-stroke-dark">
				{items.map((item) => (
					<li key={item.key} className="flex flex-wrap items-center gap-3 py-3">
						<div className="min-w-0 flex-1">
							<p className="truncate font-semibold text-dark dark:text-white">{item.title}</p>
							<p className="mt-0.5 flex flex-wrap items-center gap-x-3 text-sm text-dark-5 dark:text-dark-6">
								<span>{item.label}</span>
								<span className="inline-flex items-center gap-1">
									<Users className="h-3.5 w-3.5" aria-hidden /> {people(item.people)}
								</span>
								{liveFor(item.startedAt) && <span>Live {liveFor(item.startedAt)}</span>}
								<span>Code {item.joinCode}</span>
							</p>
						</div>
						<Link
							href={item.returnHref}
							className={cn(
								"inline-flex min-h-11 items-center gap-1.5 rounded-lg bg-primary px-4 text-sm font-semibold text-dark hover:bg-primary-dark",
								"focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 focus-visible:ring-offset-2"
							)}
						>
							<MonitorPlay className="h-4 w-4" aria-hidden /> Return to live
						</Link>
					</li>
				))}
			</ul>
		</section>
	);
}
