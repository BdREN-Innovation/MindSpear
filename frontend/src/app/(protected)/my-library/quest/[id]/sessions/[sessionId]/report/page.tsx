"use client";

import { notFound, useParams } from "next/navigation";
import { SessionReportView } from "@/features/session-results/views/SessionReportView";

/** My Library > a quest > one session > its printable report (Save as PDF). */
export default function QuestSessionReportPage() {
	const params = useParams<{ id: string; sessionId: string }>();
	const id = Number(params.id);
	const sessionId = Number(params.sessionId);
	if (!Number.isInteger(id) || id <= 0 || !Number.isInteger(sessionId) || sessionId <= 0) notFound();

	return <SessionReportView key={sessionId} product="quest" deckId={id} sessionId={sessionId} />;
}
