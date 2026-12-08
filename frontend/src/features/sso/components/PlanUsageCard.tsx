"use client";

import type { LucideIcon } from "lucide-react";
import { ArrowUpRight, FileText, HardDrive, Infinity as InfinityIcon, Layers, Sparkles, Users } from "lucide-react";
import type { PlanFeature, PlanUsage, PlanWindow } from "../api";

const FEATURES: Record<string, { label: string; hint: string; icon: LucideIcon; tint: string }> = {
	ai_generations: { label: "AI generations", hint: "Quizzes, quests and slides written by AI", icon: Sparkles, tint: "bg-primary-50 text-primary-700" },
	document_imports: { label: "Document uploads", hint: "PDF, Word, PowerPoint and text in My Files", icon: FileText, tint: "bg-secondary-50 text-secondary-600" },
	decks: { label: "Quizzes and quests", hint: "How many you can keep at once", icon: Layers, tint: "bg-primary-50 text-primary-700" },
	storage_mb: { label: "My Files storage", hint: "Images, documents and videos", icon: HardDrive, tint: "bg-secondary-50 text-secondary-600" },
	live_players: { label: "Players per game", hint: "Who can join one live game at once", icon: Users, tint: "bg-primary-50 text-primary-700" },
};

const PERIOD: Record<PlanWindow["period"], string> = {
	daily: "Today",
	weekly: "This week",
	monthly: "This month",
	yearly: "This year",
	lifetime: "In total",
};

function amount(feature: string, value: number): string {
	if (feature !== "storage_mb") return value.toLocaleString();
	return value >= 1024 ? `${Number((value / 1024).toFixed(1))} GB` : `${value} MB`;
}

function renews(window: PlanWindow): string | null {
	if (!window.reset_at) return null;
	if (window.period === "daily") return "renews tomorrow";
	return `renews ${new Date(window.reset_at).toLocaleDateString(undefined, { day: "numeric", month: "short" })}`;
}

function barTone(percent: number): string {
	if (percent >= 90) return "bg-red";
	if (percent >= 70) return "bg-yellow-dark";
	return "bg-primary";
}

function WindowMeter({ feature, window }: { feature: string; window: PlanWindow }) {
	const used = window.used ?? 0;
	const percent = window.limit > 0 ? Math.min(100, Math.round((used / window.limit) * 100)) : 100;
	const caption = [window.period === "lifetime" ? null : PERIOD[window.period], renews(window)].filter(Boolean).join(" · ");
	const full = window.remaining === 0;
	return (
		<div>
			<div className="flex items-baseline justify-between gap-2">
				<p className="tabular-nums">
					<span className="text-lg font-semibold text-dark dark:text-white">{amount(feature, used)}</span>
					<span className="text-sm text-dark-5 dark:text-dark-6"> / {amount(feature, window.limit)}</span>
				</p>
				<span className={`text-xs font-medium ${full ? "text-red" : "text-dark-5 dark:text-dark-6"}`}>
					{full ? "None left" : `${amount(feature, window.remaining)} left`}
				</span>
			</div>
			<div
				className="mt-1.5 h-2 overflow-hidden rounded-full bg-gray-2 dark:bg-dark-3"
				role="progressbar"
				aria-valuemin={0}
				aria-valuemax={window.limit}
				aria-valuenow={used}
				aria-label={`${FEATURES[feature]?.label ?? feature}${caption ? `, ${caption}` : ""}`}
			>
				<div className={`h-full rounded-full transition-[width] ${barTone(percent)}`} style={{ width: `${percent}%` }} />
			</div>
			{caption ? <p className="mt-1 text-xs text-dark-5 dark:text-dark-6">{caption}</p> : null}
		</div>
	);
}

function UsageTile({ item }: { item: PlanFeature }) {
	const meta = FEATURES[item.feature] ?? { label: item.feature, hint: "", icon: Layers, tint: "bg-primary-50 text-primary-700" };
	const Icon = meta.icon;
	const windows = item.windows?.length
		? item.windows
		: item.limit !== null && item.period
			? [{ period: item.period, limit: item.limit, used: item.used, remaining: item.remaining ?? 0, reset_at: item.reset_at }]
			: [];

	let body: React.ReactNode;
	if (item.limit === null) {
		body = (
			<p className="flex items-center gap-1.5 text-lg font-semibold text-dark dark:text-white">
				<InfinityIcon className="h-5 w-5 text-primary" aria-hidden /> Unlimited
				{item.used !== null ? <span className="text-sm font-normal text-dark-5 dark:text-dark-6">· {amount(item.feature, item.used)} used</span> : null}
			</p>
		);
	} else if (item.used === null) {
		body = (
			<p className="text-lg font-semibold text-dark dark:text-white">
				Up to {amount(item.feature, item.limit)} <span className="text-sm font-normal text-dark-5 dark:text-dark-6">in each game</span>
			</p>
		);
	} else {
		body = (
			<div className="space-y-3">
				{windows.map((window) => (
					<WindowMeter key={window.period} feature={item.feature} window={window} />
				))}
			</div>
		);
	}

	return (
		<li className="flex flex-col gap-3 rounded-xl border border-stroke bg-white p-4 dark:border-dark-3 dark:bg-gray-dark">
			<div className="flex items-start gap-3">
				<span className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${meta.tint} dark:bg-dark-3 dark:text-primary-light`}>
					<Icon className="h-[18px] w-[18px]" aria-hidden />
				</span>
				<div className="min-w-0">
					<h4 className="text-sm font-semibold text-dark dark:text-white">{meta.label}</h4>
					{meta.hint ? <p className="text-xs leading-snug text-dark-5 dark:text-dark-6">{meta.hint}</p> : null}
				</div>
			</div>
			{body}
		</li>
	);
}

/** The BDREN plan's Mindspear limits and how much of each is used (Profile page). */
export default function PlanUsageCard({ usage }: { usage: PlanUsage }) {
	const nearLimit = usage.features.some((f) => f.limit !== null && f.used !== null && f.remaining !== null && f.limit > 0 && f.remaining / f.limit <= 0.1);
	return (
		<section className="mt-8 rounded-xl border border-stroke bg-gray-1 p-5 sm:p-6 dark:border-dark-3 dark:bg-dark-2" aria-labelledby="plan-usage-title">
			<div className="flex flex-wrap items-center justify-between gap-4">
				<div>
					<p className="text-xs font-medium uppercase tracking-wide text-dark-5 dark:text-dark-6">Your plan</p>
					<h2 id="plan-usage-title" className="mt-0.5 flex items-center gap-2 text-xl font-semibold text-dark dark:text-white">
						{usage.plan ?? "BDREN plan"}
						<span className="rounded-full bg-primary-50 px-2.5 py-0.5 text-xs font-medium text-primary-700 dark:bg-dark-3 dark:text-primary-light">
							BDREN AI Suite
						</span>
					</h2>
					<p className="mt-1 text-sm text-dark-5 dark:text-dark-6">
						{nearLimit ? "You're close to a limit. A bigger plan gives you more room." : "What your plan includes in Mindspear, and how much you've used."}
					</p>
				</div>
				<a
					href={usage.upgrade_url}
					target="_blank"
					rel="noopener noreferrer"
					className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-opacity-90"
				>
					Upgrade plan <ArrowUpRight className="h-4 w-4" aria-hidden />
				</a>
			</div>
			<ul className="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
				{usage.features.map((item) => (
					<UsageTile key={item.feature} item={item} />
				))}
			</ul>
		</section>
	);
}
