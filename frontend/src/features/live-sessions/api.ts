import axiosInstance from "@/utils/axiosInstance";
import { deckRequest } from "@/features/deck/api/errors";
import { DECK_TIMEOUTS, sessionsBase } from "@/features/deck/api/routes";
import type { ApiEnvelope, DeckProduct, IsoDateTime, SessionStatus } from "@/features/deck/types";

// The host's live quiz and quest sessions across every deck (backend: routes/deck/live.php),
// and ending one from outside the presenter. Both throw DeckApiError.

export interface LiveDeckSession {
	id: number;
	product: DeckProduct;
	status: SessionStatus;
	join_code: string;
	started_at: IsoDateTime | null;
	/** People still in the room. */
	participant_count: number;
	deck: { id: number; title: string };
}

export function listLiveDeckSessions(signal?: AbortSignal): Promise<LiveDeckSession[]> {
	return deckRequest(async () => {
		const res = await axiosInstance.get<ApiEnvelope<LiveDeckSession[]>>("/live-sessions", { signal, timeout: DECK_TIMEOUTS.default });
		return res.data.data;
	});
}

export function endDeckSession(product: DeckProduct, sessionId: number | string): Promise<void> {
	return deckRequest(async () => {
		await axiosInstance.post(`${sessionsBase(product)}/${sessionId}/end`, {}, { timeout: DECK_TIMEOUTS.default });
	});
}
