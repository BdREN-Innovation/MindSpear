/** "for 25 min", "for 2 h 5 min", or "" without a start time. */
export function liveFor(startedAt: string | null, now: number = Date.now()): string {
	if (!startedAt) return "";
	const minutes = Math.max(0, Math.floor((now - new Date(startedAt).getTime()) / 60_000));
	if (minutes < 1) return "just started";
	if (minutes < 60) return `for ${minutes} min`;
	const hours = Math.floor(minutes / 60);
	const rest = minutes % 60;
	return rest ? `for ${hours} h ${rest} min` : `for ${hours} h`;
}

export function people(count: number): string {
	return `${count} ${count === 1 ? "person" : "people"}`;
}
