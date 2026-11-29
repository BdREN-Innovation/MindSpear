"use client";

import { useEffect, useRef, useState } from "react";
import { ChevronDown, Download, FileSpreadsheet, FileText, Printer } from "lucide-react";
import { cn } from "@/lib/utils";

export type DownloadChoice = "xlsx" | "csv" | "pdf";

const CHOICES: { value: DownloadChoice; label: string; hint: string; icon: typeof Download }[] = [
	{ value: "xlsx", label: "Excel (.xlsx)", hint: "Summary, leaderboard, every answer and question stats", icon: FileSpreadsheet },
	{ value: "pdf", label: "PDF report", hint: "A one-page summary to print or share", icon: Printer },
	{ value: "csv", label: "CSV", hint: "Every answer, for other tools", icon: FileText },
];

/** "Download ▾": Excel, PDF report or CSV. Closes on a choice, a click outside or Escape. */
export function DownloadMenu({ busy, onSelect }: { busy?: boolean; onSelect(choice: DownloadChoice): void }) {
	const [open, setOpen] = useState(false);
	const root = useRef<HTMLDivElement>(null);

	useEffect(() => {
		if (!open) return;
		const close = (event: MouseEvent | KeyboardEvent) => {
			if (event instanceof KeyboardEvent ? event.key === "Escape" : !root.current?.contains(event.target as Node)) setOpen(false);
		};
		document.addEventListener("mousedown", close);
		document.addEventListener("keydown", close);
		return () => {
			document.removeEventListener("mousedown", close);
			document.removeEventListener("keydown", close);
		};
	}, [open]);

	return (
		<div ref={root} className="relative">
			<button
				type="button"
				aria-haspopup="menu"
				aria-expanded={open}
				disabled={busy}
				onClick={() => setOpen((value) => !value)}
				className="inline-flex min-h-11 items-center gap-1.5 rounded-lg border border-stroke bg-white px-4 text-sm font-semibold text-dark hover:bg-gray-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 disabled:opacity-60 dark:border-stroke-dark dark:bg-dark-2 dark:text-white"
			>
				<Download className="h-4 w-4" aria-hidden /> {busy ? "Preparing…" : "Download"} <ChevronDown className="h-4 w-4" aria-hidden />
			</button>
			{open && (
				<ul role="menu" className="absolute right-0 z-30 mt-1 w-72 rounded-xl border border-stroke bg-white p-1 shadow-lg dark:border-stroke-dark dark:bg-gray-dark">
					{CHOICES.map(({ value, label, hint, icon: Icon }) => (
						<li key={value} role="none">
							<button
								type="button"
								role="menuitem"
								onClick={() => {
									setOpen(false);
									onSelect(value);
								}}
								className={cn("flex w-full items-start gap-3 rounded-lg px-3 py-2.5 text-left hover:bg-gray-2 focus:bg-gray-2 focus:outline-none dark:hover:bg-dark-2 dark:focus:bg-dark-2")}
							>
								<Icon className="mt-0.5 h-5 w-5 shrink-0 text-dark-5" aria-hidden />
								<span>
									<span className="block text-sm font-semibold text-dark dark:text-white">{label}</span>
									<span className="block text-xs text-dark-5 dark:text-dark-6">{hint}</span>
								</span>
							</button>
						</li>
					))}
				</ul>
			)}
		</div>
	);
}
