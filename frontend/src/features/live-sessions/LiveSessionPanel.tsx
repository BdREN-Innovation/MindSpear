"use client";

import { useState } from "react";
import Link from "next/link";
import { toast } from "react-toastify";
import { BarChart3, MonitorPlay, Square, Users } from "lucide-react";
import { Modal } from "@/components/ui";
import { ShowQrButton } from "@/components/ui/JoinQr";
import { joinQrUrl } from "@/features/deck-presenter/lib/join";
import { cn } from "@/lib/utils";
import { toDeckApiError } from "@/features/deck/api/errors";
import { productCopy } from "@/features/deck/productCopy";
import type { DeckProduct } from "@/features/deck/types";
import { endDeckSession } from "./api";
import { liveFor, people } from "./format";
import { refreshLiveSessions } from "./store";

const focusRing = "focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-dark";
const button = cn("inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg px-3 text-sm font-medium transition", focusRing);
const plain = "border border-stroke bg-white text-dark hover:bg-gray-2 dark:border-stroke-dark dark:bg-dark-2 dark:text-white";

export interface LiveSessionPanelProps {
	product: DeckProduct;
	deckId: number;
	session: { id: number; join_code: string; started_at: string | null; participant_count: number };
	/** Shown as "Live results" when set (the deck page); the results page leaves it out. */
	resultsHref?: string;
	/** The quiz's title, on the full-screen join card and the downloaded QR. */
	title: string;
	onEnded(): void;
}

/**
 * The one live session of a quiz or quest, with the way back in: Return to live (the presenter
 * reconnects to the running session), its live results, and End session for a host who won't
 * go back (a closed presenter tab otherwise leaves the session open).
 */
export function LiveSessionPanel({ product, deckId, session, resultsHref, title, onEnded }: LiveSessionPanelProps) {
	const copy = productCopy(product);
	const [confirming, setConfirming] = useState(false);
	const [ending, setEnding] = useState(false);

	const end = async () => {
		setConfirming(false);
		setEnding(true);
		try {
			await endDeckSession(product, session.id);
			toast.success("Session ended. Its results are saved.");
			void refreshLiveSessions();
			onEnded();
		} catch (reason) {
			const err = toDeckApiError(reason);
			if (err.code === "invalid_state") {
				toast.info("This session had already ended.");
				void refreshLiveSessions();
				onEnded();
			} else toast.error(err.message || "The session could not be ended. Try again.");
		} finally {
			setEnding(false);
		}
	};

	const since = liveFor(session.started_at);
	const joinInfo = { url: joinQrUrl(session.join_code), code: session.join_code, title: title || `Join the ${copy.noun}`, people: session.participant_count };
	return (
		<section
			aria-label="Live session"
			className="flex flex-col gap-3 rounded-xl border border-stroke bg-white px-4 py-3 dark:border-stroke-dark dark:bg-gray-dark sm:flex-row sm:items-center sm:justify-between"
		>
			<div className="min-w-0">
				<p className="flex items-center gap-2 text-[15px] font-semibold text-dark dark:text-white">
					<span className="relative flex h-2.5 w-2.5" aria-hidden>
						<span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-red opacity-50 motion-reduce:animate-none" />
						<span className="relative inline-flex h-2.5 w-2.5 rounded-full bg-red" />
					</span>
					This {copy.noun} is live now
				</p>
				<p className="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-dark-5 dark:text-dark-6">
					{since && <span>Live {since}</span>}
					<span className="inline-flex items-center gap-1">
						<Users className="h-3.5 w-3.5" aria-hidden /> {people(session.participant_count)} in the room
					</span>
					<span>
						Code <strong className="tracking-wide text-dark dark:text-white">{session.join_code}</strong>
					</span>
				</p>
			</div>
			<div className="flex flex-wrap items-center gap-2">
				<Link href={copy.presentHref(deckId)} className={cn(button, "bg-primary font-semibold text-dark hover:bg-primary-500")}>
					<MonitorPlay className="h-4 w-4" aria-hidden /> Return to live
				</Link>
				<ShowQrButton info={joinInfo} className="min-h-9 px-3 font-medium" />
				{resultsHref && (
					<Link href={resultsHref} className={cn(button, plain)}>
						<BarChart3 className="h-4 w-4" aria-hidden /> Live results
					</Link>
				)}
				<button
					type="button"
					onClick={() => setConfirming(true)}
					disabled={ending}
					className={cn(button, "text-[#B42318] hover:bg-red-light-6 disabled:opacity-60 dark:hover:bg-dark-2")}
				>
					<Square className="h-4 w-4" aria-hidden /> {ending ? "Ending…" : "End session"}
				</button>
			</div>

			<Modal
				title="End this session?"
				open={confirming}
				onClose={() => setConfirming(false)}
				size="sm"
				footer={
					<div className="flex justify-end gap-2">
						<button
							type="button"
							onClick={() => setConfirming(false)}
							className="min-h-11 rounded-lg border border-stroke px-4 text-sm font-medium text-dark hover:bg-gray-2 dark:border-stroke-dark dark:text-white"
						>
							Keep it live
						</button>
						<button
							type="button"
							onClick={end}
							className="min-h-12 rounded-lg bg-[#B42318] px-5 text-sm font-semibold text-white hover:bg-red-dark focus:outline-none focus-visible:ring-2 focus-visible:ring-[#B42318] focus-visible:ring-offset-2"
						>
							End session
						</button>
					</div>
				}
			>
				<p className="text-sm text-dark-4 dark:text-dark-6">
					Everyone in the room is told the {copy.noun} has ended and can&apos;t answer any more. The answers so far stay in the results.
				</p>
			</Modal>
		</section>
	);
}
