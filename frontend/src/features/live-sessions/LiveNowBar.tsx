"use client";

import { useState } from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { ChevronDown, ChevronUp, MonitorPlay, Radio } from "lucide-react";
import { cn } from "@/lib/utils";
import { liveFor, people } from "./format";
import { useLiveSessions, type LiveItem } from "./store";

const focusRing = "focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 focus-visible:ring-offset-1";

function Row({ item }: { item: LiveItem }) {
	const since = liveFor(item.startedAt);
	return (
		<li className="flex flex-wrap items-center gap-x-3 gap-y-1 py-1.5">
			<span className="min-w-0 flex-1 truncate text-sm text-dark dark:text-white">
				<span className="font-semibold">{item.title}</span>
				<span className="text-dark-5 dark:text-dark-6">
					{" "}
					· {item.label} · {people(item.people)}
					{since ? ` · ${since}` : ""} · Code {item.joinCode}
				</span>
			</span>
			<Link
				href={item.returnHref}
				className={cn("inline-flex min-h-9 items-center gap-1.5 rounded-lg bg-primary px-3 text-sm font-semibold text-dark hover:bg-primary-dark", focusRing)}
			>
				<MonitorPlay className="h-4 w-4" aria-hidden /> Return to live
			</Link>
		</li>
	);
}

/**
 * A slim strip under the app header while the host has something live, so a closed presenter
 * or control tab is one click away from anywhere. Left out on pages that already show that session.
 */
export function LiveNowBar() {
	const pathname = usePathname();
	const { items } = useLiveSessions();
	const [open, setOpen] = useState(false);
	const shown = items.filter((item) => item.returnHref !== pathname && !item.shownOn.includes(pathname));
	if (shown.length === 0) return null;

	const [first, ...rest] = shown;
	return (
		<div role="region" aria-label="Live now" className="border-b border-red-light-3 bg-red-light-6 px-4 dark:border-red/40 dark:bg-red/10 sm:px-6">
			<div className="mx-auto flex max-w-screen-2xl items-start gap-3">
				<span className="mt-2.5 inline-flex shrink-0 items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-red">
					<Radio className="h-4 w-4 animate-pulse motion-reduce:animate-none" aria-hidden /> Live now
				</span>
				<div className="min-w-0 flex-1">
					<ul>
						<Row item={first} />
						{open && rest.map((item) => <Row key={item.key} item={item} />)}
					</ul>
				</div>
				{rest.length > 0 && (
					<button
						type="button"
						onClick={() => setOpen((value) => !value)}
						aria-expanded={open}
						className={cn("mt-1.5 inline-flex min-h-9 shrink-0 items-center gap-1 rounded-lg px-2 text-sm font-semibold text-dark hover:bg-white/60 dark:text-white dark:hover:bg-dark-2", focusRing)}
					>
						{open ? (
							<>
								Show less <ChevronUp className="h-4 w-4" aria-hidden />
							</>
						) : (
							<>
								+{rest.length} more <ChevronDown className="h-4 w-4" aria-hidden />
							</>
						)}
					</button>
				)}
			</div>
		</div>
	);
}
