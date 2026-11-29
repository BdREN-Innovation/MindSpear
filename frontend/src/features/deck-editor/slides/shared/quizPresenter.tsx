/* eslint-disable @next/next/no-img-element -- option images are My Files URLs on arbitrary hosts. */
"use client";

import type { CSSProperties, ReactNode } from "react";
import { motion, type Transition } from "framer-motion";
import { Check, Users, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { chartColor, type DeckTheme } from "@/features/deck/theme";
import type { RunState } from "@/features/deck/types";
import type { PresenterQuizInfo } from "../types";
import { usePrefersReducedMotion } from "./hooks";
import { optionLetter } from "./quizLabels";
import { TIMER_CHIP_CLEARANCE } from "./stageLayout";
import { SlideTitle } from "./presenter";
import { SOFT_SPRING, SparkleBurst } from "./softMotion";

// Big-screen pieces of the quiz Presenters (plan §3.2 / §3.3). Everything
// sizes in cqw (PresenterStage is the container) so the editor canvas and the
// projector match. Reveal choreography: bars / rows slide up first, then the
// ✅ / ❌ badges fade in REVEAL_BADGE_GAP_S later; reduced motion shows the
// end state at once.

/** Bar / row entrance length (s). */
export const REVEAL_BAR_S = 0.6;
/** Per-item stagger (s). */
export const REVEAL_STAGGER_S = 0.06;
/** Badges fade in this long after the bars finished (plan §3.3: 400 ms). */
export const REVEAL_BADGE_GAP_S = 0.4;

export interface RevealTiming {
	reduced: boolean;
	/** Entrance of item `index` (slide up + fade). */
	item: (index: number) => Transition;
	/** Delay (s) of the ✅ / ❌ badges for `count` staggered items. */
	badgeDelay: (count: number) => number;
	/** Badge transition for `count` staggered items. */
	badge: (count: number) => Transition;
}

export function useRevealTiming(): RevealTiming {
	const reduced = usePrefersReducedMotion();
	const badgeDelay = (count: number) => (reduced ? 0 : REVEAL_BAR_S + Math.max(0, count - 1) * REVEAL_STAGGER_S + REVEAL_BADGE_GAP_S);
	return {
		reduced,
		item: (index) => (reduced ? { duration: 0 } : { duration: REVEAL_BAR_S, delay: index * REVEAL_STAGGER_S, ease: [0.22, 1, 0.36, 1] }),
		badgeDelay,
		badge: (count) => (reduced ? { duration: 0 } : { duration: 0.3, delay: badgeDelay(count), ease: "easeOut" }),
	};
}

/* ------------------------------------------------------------------ */
/* Header                                                              */
/* ------------------------------------------------------------------ */

/** Question row; keeps the shell's top-right timer chip area (≈ 220 × 56 px) free. */
export function QuizHeader({ title, fallback, aside }: { title: string | null | undefined; fallback: string; aside?: ReactNode }) {
	return (
		<header className="flex shrink-0 items-start justify-between gap-[2cqw]" style={TIMER_CHIP_CLEARANCE}>
			<SlideTitle title={title} fallback={fallback} size="md" />
			{aside ? <div className="flex shrink-0 items-center gap-[1cqw] pt-[0.4cqw]">{aside}</div> : null}
		</header>
	);
}

/** "12 / 30 answered" while answering (public submitted count); nothing without live info. */
export function SubmittedCount({ quiz, className }: { quiz: PresenterQuizInfo | null | undefined; className?: string }) {
	if (!quiz) return null;
	const count = quiz.submitted_count ?? 0;
	const total = quiz.participant_count;
	return (
		<p
			aria-live="polite"
			aria-atomic="true"
			className={cn("m-0 inline-flex items-center gap-[0.6cqw] rounded-full px-[1.2cqw] py-[0.5cqw] font-semibold tabular-nums", className)}
			style={{ background: "var(--deck-surface-muted)", color: "var(--deck-text)", fontSize: "clamp(0.875rem, 1.6cqw, 1.4rem)" }}
		>
			<Users className="h-[1.1em] w-[1.1em]" aria-hidden />
			{total !== null && total !== undefined ? `${count} / ${total}` : count} answered
		</p>
	);
}

/** One-line instruction under the question (waiting / answering). */
export function StageHint({ children }: { children: ReactNode }) {
	return (
		<p className="m-0 shrink-0 font-medium" style={{ color: "var(--deck-text-muted)", fontSize: "clamp(0.9rem, 1.7cqw, 1.4rem)" }}>
			{children}
		</p>
	);
}

/** Short status line for a run state (screen readers + the canvas). */
export function quizStageHint(state: RunState, answering: string): string {
	switch (state) {
		case "waiting":
			return "Get your phones ready — the question starts soon.";
		case "get_ready":
			return "Get ready…";
		case "voting":
			return answering;
		default:
			return "";
	}
}

/* ------------------------------------------------------------------ */
/* Badges                                                              */
/* ------------------------------------------------------------------ */

/** ✅ / ❌ disc, faded in after the bars (pass the badge transition). */
export function RevealMark({
	correct,
	transition,
	reduced,
	size = "2.6cqw",
	label,
}: {
	correct: boolean;
	transition: Transition;
	reduced: boolean;
	size?: string;
	/** Screen reader text (default "correct" / "incorrect"). */
	label?: string;
}) {
	const Icon = correct ? Check : X;
	return (
		<motion.span
			initial={reduced ? false : { opacity: 0, scale: 0.6 }}
			animate={{ opacity: 1, scale: 1 }}
			transition={transition}
			className="inline-flex shrink-0 items-center justify-center rounded-full"
			style={{
				width: size,
				height: size,
				minWidth: 20,
				minHeight: 20,
				background: correct ? "var(--deck-success)" : "var(--deck-danger)",
				color: "#fff",
			}}
		>
			<Icon className="h-[62%] w-[62%]" strokeWidth={3} aria-hidden />
			<span className="sr-only">{label ?? (correct ? "correct" : "incorrect")}</span>
		</motion.span>
	);
}

/** A plain letter disc (A, B, C…): light neutral fill, dark letter. The option's colour stays on its bar. */
export function LetterBadge({ index, size = "3.4cqw", muted = false }: { index: number; theme?: DeckTheme; size?: string; muted?: boolean }) {
	return (
		<span
			aria-hidden
			className="flex shrink-0 items-center justify-center rounded-full font-bold"
			style={{
				width: size,
				height: size,
				fontSize: `calc(${size} * 0.48)`,
				background: "var(--deck-surface-muted)",
				color: muted ? "var(--deck-text-muted)" : "var(--deck-text)",
			}}
		>
			{optionLetter(index)}
		</span>
	);
}

/* ------------------------------------------------------------------ */
/* Choice tiles (waiting / answering)                                  */
/* ------------------------------------------------------------------ */

export interface ChoiceTile {
	id: string | number;
	label: string;
	imageUrl?: string | null;
}

/**
 * Options as soft tinted cards with letter discs: they pop in one after another, then float very gently
 * while people answer (`idle`). Never a correct-answer hint.
 */
export function ChoiceTiles({ items, ariaLabel, idle = false }: { items: ChoiceTile[]; theme?: DeckTheme; ariaLabel: string; idle?: boolean }) {
	const reduced = usePrefersReducedMotion();
	const n = items.length;
	const columns = n <= 4 ? 2 : n <= 6 ? 3 : n <= 8 ? 4 : 5;
	const rows = Math.ceil(n / columns);
	const big = rows <= 2 && columns <= 2;
	return (
		<ul
			aria-label={ariaLabel}
			className="m-0 grid min-h-0 flex-1 list-none content-center gap-[1.4cqw] p-0"
			style={{ gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))` }}
		>
			{items.map((item, index) => {
				return (
					<motion.li
						key={item.id}
						className="flex min-h-0 items-center gap-[1.2cqw] overflow-hidden rounded-[1.6cqw] p-[1.2cqw]"
						style={{
							background: "var(--deck-surface)",
							boxShadow: "inset 0 0 0 max(1px, 0.1cqw) var(--deck-border), 0 0.5cqw 1.4cqw -0.8cqw rgba(17, 25, 40, 0.18)",
						}}
						initial={reduced ? false : { opacity: 0, y: "2cqw", scale: 0.94 }}
						animate={
							reduced
								? { opacity: 1 }
								: idle
									? { opacity: 1, scale: 1, y: ["0cqw", "-0.35cqw", "0cqw"] }
									: { opacity: 1, y: "0cqw", scale: 1 }
						}
						transition={
							reduced
								? { duration: 0 }
								: {
										opacity: { duration: 0.3, delay: index * 0.07 },
										scale: { ...SOFT_SPRING, delay: index * 0.07 },
										y: idle
											? { duration: 3.6, repeat: Infinity, ease: "easeInOut", delay: 0.6 + index * 0.35 }
											: { ...SOFT_SPRING, delay: index * 0.07 },
									}
						}
					>
						<LetterBadge index={index} size={big ? "4.2cqw" : "3.4cqw"} />
						{item.imageUrl ? (
							<img
								src={item.imageUrl}
								alt=""
								draggable={false}
								className="shrink-0 rounded-[0.8cqw] object-cover"
								style={{ width: big ? "9cqw" : "6cqw", height: big ? "9cqw" : "6cqw" }}
							/>
						) : null}
						<span
							className="line-clamp-3 min-w-0 break-words font-semibold leading-tight"
							style={{ fontSize: big ? "clamp(1rem, 2.6cqw, 2.4rem)" : n > 8 ? "clamp(0.8rem, 1.5cqw, 1.3rem)" : "clamp(0.9rem, 1.9cqw, 1.7rem)" }}
						>
							{item.label}
						</span>
					</motion.li>
				);
			})}
		</ul>
	);
}

/* ------------------------------------------------------------------ */
/* Answers coming in (host, while answering)                            */
/* ------------------------------------------------------------------ */

/**
 * "12 / 30 answered" with a live pulse, a count that pops on every new answer and a thin progress
 * line: the host sees answers arriving. Nothing without live quiz info (editor preview).
 */
export function AnswersIncoming({ quiz }: { quiz: PresenterQuizInfo | null | undefined }) {
	const reduced = usePrefersReducedMotion();
	if (!quiz) return null;
	const count = quiz.submitted_count ?? 0;
	const total = quiz.participant_count ?? null;
	const share = total ? Math.min(1, count / total) : 0;
	return (
		<div
			aria-live="polite"
			aria-atomic="true"
			className="relative inline-flex flex-col overflow-hidden rounded-full font-semibold tabular-nums"
			style={{ background: "var(--deck-surface-muted)", color: "var(--deck-text)", fontSize: "clamp(0.875rem, 1.6cqw, 1.4rem)" }}
		>
			<span className="inline-flex items-center gap-[0.7cqw] px-[1.3cqw] py-[0.55cqw]">
				<span className="relative inline-flex h-[0.8em] w-[0.8em]" aria-hidden>
					{reduced ? null : (
						<motion.span
							className="absolute inset-0 rounded-full"
							style={{ background: "var(--deck-success)" }}
							animate={{ scale: [1, 2.4], opacity: [0.5, 0] }}
							transition={{ duration: 1.6, repeat: Infinity, ease: "easeOut" }}
						/>
					)}
					<span className="relative inline-flex h-full w-full rounded-full" style={{ background: "var(--deck-success)" }} />
				</span>
				<span className="relative inline-flex overflow-hidden">
					<motion.span
						key={count}
						initial={reduced ? false : { y: "-0.9em", opacity: 0, scale: 1.3 }}
						animate={{ y: 0, opacity: 1, scale: 1 }}
						transition={reduced ? { duration: 0 } : SOFT_SPRING}
					>
						{count}
					</motion.span>
				</span>
				{total !== null ? <span style={{ color: "var(--deck-text-muted)" }}>/ {total}</span> : null}
				<span>answered</span>
			</span>
			{total ? (
				<motion.span
					aria-hidden
					className="absolute bottom-0 left-0 h-[0.3cqw] min-h-[3px] rounded-full"
					style={{ background: "var(--deck-success)" }}
					animate={{ width: `${share * 100}%` }}
					transition={reduced ? { duration: 0 } : { duration: 0.5, ease: [0.22, 1, 0.36, 1] }}
				/>
			) : null}
		</div>
	);
}

/* ------------------------------------------------------------------ */
/* Reveal bars                                                         */
/* ------------------------------------------------------------------ */

export interface RevealBarItem {
	id: string | number;
	label: string;
	imageUrl?: string | null;
	/** Bar length driver (e.g. count). */
	value: number;
	/** Text above the bar, e.g. "42%". */
	display: string;
	/** Extra muted line under the label, e.g. "12 players". */
	detail?: string;
	correct: boolean;
}

/**
 * Reveal column chart: bars grow up with a soft bounce (staggered), then the correct answer's value
 * turns into a green ✓ pill with a little sparkle burst while the other bars fade back. Bars keep the
 * option's colour so they match the answering cards; a hidden table carries the numbers.
 */
export function RevealBars({ items, theme, ariaLabel }: { items: RevealBarItem[]; theme: DeckTheme; ariaLabel: string }) {
	const timing = useRevealTiming();
	const max = Math.max(1, ...items.map((item) => item.value));
	const hasImages = items.some((item) => !!item.imageUrl);
	const dense = items.length > 6;
	const settle = timing.badgeDelay(items.length);
	const sparkColors = ["var(--deck-success)", "#FDBA74", "#93C5FD", "#F9A8D4"];

	return (
		<figure aria-label={ariaLabel} className="m-0 flex min-h-0 flex-1 flex-col">
			<div className="flex min-h-0 flex-1 items-stretch gap-[1.6cqw]" aria-hidden>
				{items.map((item, index) => {
					// Up to 84% so the value pill above the tallest bar stays on the stage.
					const height = Math.max(1.5, (item.value / max) * 84);
					const color = chartColor(theme, index);
					return (
						<div key={item.id} className="relative flex min-w-0 flex-1 flex-col justify-end">
							<motion.div
								className="absolute inset-x-[12%] bottom-0"
								style={{ height: `${height}%`, transformOrigin: "bottom" }}
								initial={timing.reduced ? false : { scaleY: 0 }}
								animate={{ scaleY: 1, opacity: item.correct ? 1 : 0.38, filter: item.correct ? "saturate(1)" : "saturate(0.55)" }}
								transition={{
									scaleY: timing.reduced ? { duration: 0 } : { type: "spring", stiffness: 140, damping: 15, delay: index * REVEAL_STAGGER_S },
									opacity: timing.reduced ? { duration: 0 } : { duration: 0.4, delay: settle },
									filter: timing.reduced ? { duration: 0 } : { duration: 0.4, delay: settle },
								}}
							>
								<div className="h-full w-full rounded-t-[1.4cqw] rounded-b-[0.4cqw]" style={{ background: color }} />
							</motion.div>
							<motion.span
								className="absolute inset-x-0 flex justify-center"
								style={{ bottom: `calc(${height}% + 0.6cqw)` }}
								initial={timing.reduced ? false : { opacity: 0, y: 10 }}
								animate={{ opacity: 1, y: 0 }}
								transition={timing.reduced ? { duration: 0 } : { duration: 0.3, delay: REVEAL_BAR_S * 0.7 + index * REVEAL_STAGGER_S }}
							>
								<span className="relative inline-flex">
									{item.correct ? (
										<>
											<motion.span
												className="inline-flex items-center gap-[0.35em] rounded-full font-bold tabular-nums"
												style={{ fontSize: dense ? "clamp(0.85rem, 1.6cqw, 1.4rem)" : "clamp(1rem, 2.1cqw, 1.9rem)", padding: "0.15em 0.6em" }}
												initial={false}
												animate={{ background: "var(--deck-success)", color: "#fff", scale: timing.reduced ? 1 : [1, 1.18, 1] }}
												transition={timing.reduced ? { duration: 0 } : { delay: settle, duration: 0.5, ease: "easeOut" }}
											>
												<Check className="h-[0.9em] w-[0.9em]" strokeWidth={3.5} />
												{item.display}
											</motion.span>
											<SparkleBurst delay={settle} colors={sparkColors} style={{ left: "50%", top: "50%" }} />
										</>
									) : (
										<span className="font-bold tabular-nums" style={{ fontSize: dense ? "clamp(0.85rem, 1.6cqw, 1.4rem)" : "clamp(1rem, 2.1cqw, 1.9rem)", color: "var(--deck-text-muted)" }}>
											{item.display}
										</span>
									)}
								</span>
							</motion.span>
						</div>
					);
				})}
			</div>
			<div className="flex shrink-0 gap-[1.6cqw] pt-[1.2cqw]" style={{ minHeight: hasImages ? "13cqw" : "6.5cqw" }} aria-hidden>
				{items.map((item, index) => (
					<motion.div
						key={item.id}
						className="flex min-w-0 flex-1 flex-col items-center gap-[0.5cqw] text-center"
						initial={false}
						animate={{ opacity: item.correct ? 1 : 0.6 }}
						transition={timing.reduced ? { duration: 0 } : { duration: 0.4, delay: settle }}
					>
						<div className="flex max-w-full items-center justify-center gap-[0.6cqw]">
							<LetterBadge index={index} size={dense ? "2.4cqw" : "2.8cqw"} />
							<span
								className="line-clamp-2 min-w-0 break-words text-left font-semibold leading-tight"
								style={{ fontSize: dense ? "clamp(0.75rem, 1.3cqw, 1.1rem)" : "clamp(0.85rem, 1.7cqw, 1.5rem)" }}
							>
								{item.label}
							</span>
						</div>
						{item.imageUrl ? (
							<img src={item.imageUrl} alt="" draggable={false} className="rounded-[0.6cqw] object-cover" style={{ width: "6cqw", height: "6cqw" }} />
						) : null}
						{item.detail ? (
							<span style={{ color: "var(--deck-text-muted)", fontSize: "clamp(0.7rem, 1.1cqw, 0.95rem)" }}>{item.detail}</span>
						) : null}
					</motion.div>
				))}
			</div>
			<table className="sr-only">
				<caption>{ariaLabel}</caption>
				<tbody>
					{items.map((item) => (
						<tr key={item.id}>
							<th scope="row">{item.label}</th>
							<td>
								{item.display}
								{item.detail ? `, ${item.detail}` : ""}
							</td>
							<td>{item.correct ? "correct" : "incorrect"}</td>
						</tr>
					))}
				</tbody>
			</table>
		</figure>
	);
}

/* ------------------------------------------------------------------ */
/* Rows and summary                                                    */
/* ------------------------------------------------------------------ */

/** A thin 0..100 % bar (per-pair / per-item correctness). */
export function PercentBar({ value, tone = "success", delay = 0, reduced }: { value: number; tone?: "success" | "primary" | "muted"; delay?: number; reduced: boolean }) {
	const width = Math.max(0, Math.min(100, Number.isFinite(value) ? value : 0));
	const color = tone === "success" ? "var(--deck-success)" : tone === "primary" ? "var(--deck-primary)" : "var(--deck-text-muted)";
	return (
		<span className="block h-[0.8cqw] min-h-1.5 w-full overflow-hidden rounded-full" style={{ background: "var(--deck-surface-muted)" }} aria-hidden>
			<motion.span
				className="block h-full rounded-full"
				style={{ background: color, transformOrigin: "left", width: `${width}%` }}
				initial={reduced ? false : { scaleX: 0 }}
				animate={{ scaleX: 1 }}
				transition={reduced ? { duration: 0 } : { duration: REVEAL_BAR_S, delay, ease: [0.22, 1, 0.36, 1] }}
			/>
		</span>
	);
}

/** "18 of 30 fully correct" summary chip of a revealed run. */
export function CorrectSummary({ correct, total, partial }: { correct: number; total: number; partial?: number }) {
	const style: CSSProperties = { background: "var(--deck-surface-muted)", color: "var(--deck-text)", fontSize: "clamp(0.875rem, 1.5cqw, 1.3rem)" };
	return (
		<p aria-live="polite" className="m-0 inline-flex items-center gap-[0.6cqw] rounded-full px-[1.2cqw] py-[0.5cqw] font-semibold tabular-nums" style={style}>
			<Check className="h-[1.1em] w-[1.1em]" style={{ color: "var(--deck-success)" }} aria-hidden />
			{total > 0 ? `${correct} / ${total} correct` : "No answers"}
			{partial ? <span style={{ color: "var(--deck-text-muted)" }}> · {partial} partly</span> : null}
		</p>
	);
}

/** Centered message on the stage (e.g. "Revealing…" while a slim reveal refetches). */
export function StageMessage({ children }: { children: ReactNode }) {
	return (
		<div role="status" className="flex min-h-0 flex-1 items-center justify-center text-center font-medium" style={{ color: "var(--deck-text-muted)", fontSize: "clamp(1rem, 2.2cqw, 1.75rem)" }}>
			{children}
		</div>
	);
}
