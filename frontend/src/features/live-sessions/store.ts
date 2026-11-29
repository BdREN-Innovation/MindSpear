"use client";

import { useEffect, useSyncExternalStore } from "react";
import { productCopy } from "@/features/deck/productCopy";
import type { DeckProduct } from "@/features/deck/types";
import { getHostApi } from "@/features/fun-games/api";
import { listLiveDeckSessions } from "./api";

/** Something the host is running right now: a quiz, a quest or a fun game. */
export interface LiveItem {
	key: string;
	kind: DeckProduct | "fun-game";
	/** "Quiz", "Quest" or "Fun game" */
	label: string;
	title: string;
	sessionId: number | string;
	/** The deck, for quizzes and quests (one live session per deck). */
	deckId?: number;
	joinCode: string;
	people: number;
	startedAt: string | null;
	/** Back to the presenter (quiz/quest) or the live control page (fun game). */
	returnHref: string;
	/** Pages that already show this session with its own Return to live (the bar leaves it out there). */
	shownOn: string[];
}

// One shared poll for every component that shows live sessions (the bar, the dashboard,
// library badges, the deck page): every 30 s while the tab is visible, at once when the
// host comes back to the tab, and on demand after ending a session.
const POLL_MS = 30_000;
let items: LiveItem[] = [];
let loaded = false;
let inFlight: Promise<void> | null = null;
let timer: ReturnType<typeof setInterval> | null = null;
let subscribers = 0;
const listeners = new Set<() => void>();

function emit(): void {
	listeners.forEach((listener) => listener());
}

async function fetchFunGames(): Promise<LiveItem[]> {
	try {
		const sessions = await (await getHostApi()).listSessions({ status: ["waiting", "live", "finishing"] });
		return sessions.map((s) => ({
			key: `fun-game:${s.id}`,
			kind: "fun-game" as const,
			label: "Fun game",
			title: s.quizTitle || "Untitled game",
			sessionId: s.id,
			joinCode: s.joinCode,
			people: s.participantCount,
			startedAt: s.startedAt ?? s.startsAt ?? null,
			returnHref: `/fun-games/sessions/${encodeURIComponent(String(s.id))}`,
			shownOn: ["/fun-games", "/fun-games/sessions", `/fun-games/sessions/${encodeURIComponent(String(s.id))}`],
		}));
	} catch {
		return []; // Fun games off or unreachable: show the rest.
	}
}

async function fetchDecks(): Promise<LiveItem[] | null> {
	try {
		const sessions = await listLiveDeckSessions();
		return sessions.map((s) => {
			const copy = productCopy(s.product);
			return {
				key: `${s.product}:${s.id}`,
				kind: s.product,
				label: copy.Noun,
				title: s.deck.title || "Untitled",
				sessionId: s.id,
				deckId: s.deck.id,
				joinCode: s.join_code,
				people: s.participant_count,
				startedAt: s.started_at,
				returnHref: copy.presentHref(s.deck.id),
				shownOn: [copy.sessionsHref(s.deck.id), copy.sessionResultsHref(s.deck.id, s.id), "/dashboard"],
			};
		});
	} catch {
		return null; // Keep what we had; the next poll tries again.
	}
}

/** Fetches the live sessions now (shared: calls made while one is running wait for it). */
export function refreshLiveSessions(): Promise<void> {
	if (typeof window === "undefined" || !window.localStorage.getItem("auth_token")) return Promise.resolve();
	inFlight ??= (async () => {
		const [decks, games] = await Promise.all([fetchDecks(), fetchFunGames()]);
		items = [...(decks ?? items.filter((i) => i.kind !== "fun-game")), ...games];
		loaded = true;
		emit();
	})().finally(() => {
		inFlight = null;
	});
	return inFlight;
}

function onVisible(): void {
	if (document.visibilityState === "visible") void refreshLiveSessions();
}

function start(): void {
	void refreshLiveSessions();
	timer = setInterval(() => {
		if (document.visibilityState === "visible") void refreshLiveSessions();
	}, POLL_MS);
	document.addEventListener("visibilitychange", onVisible);
	window.addEventListener("focus", onVisible);
}

function stop(): void {
	if (timer) clearInterval(timer);
	timer = null;
	document.removeEventListener("visibilitychange", onVisible);
	window.removeEventListener("focus", onVisible);
}

function subscribe(listener: () => void): () => void {
	listeners.add(listener);
	return () => listeners.delete(listener);
}

const EMPTY: LiveItem[] = [];

/** The host's live sessions (empty until the first answer). `active: false` skips polling. */
export function useLiveSessions(active = true): { items: LiveItem[]; loaded: boolean } {
	useEffect(() => {
		if (!active) return;
		if (subscribers++ === 0) start();
		return () => {
			if (--subscribers === 0) stop();
		};
	}, [active]);
	const current = useSyncExternalStore(subscribe, () => items, () => EMPTY);
	const isLoaded = useSyncExternalStore(subscribe, () => loaded, () => false);
	return { items: active ? current : EMPTY, loaded: isLoaded };
}
