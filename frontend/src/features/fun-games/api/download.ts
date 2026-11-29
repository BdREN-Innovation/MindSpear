import axios from "axios";
import { funGamesConfig } from "../config";
import { FunGamesApiError, toFunGamesError } from "./http";

export type ResultsFormat = "xlsx" | "csv";

/**
 * Downloads a finished session's results (GET /host/sessions/{id}/export; ?format=xlsx for Excel)
 * and saves it. Needs the host's login token, so it goes through axios rather than a plain link.
 */
export async function downloadSessionResults(sessionId: string | number, format: ResultsFormat, fileName: string): Promise<void> {
	if (!funGamesConfig.apiBaseUrl) throw new FunGamesApiError("notConfigured");
	const token = typeof window !== "undefined" ? window.localStorage.getItem("auth_token") : null;
	try {
		const res = await axios.get<Blob>(`/host/sessions/${encodeURIComponent(String(sessionId))}/export`, {
			baseURL: funGamesConfig.apiBaseUrl,
			params: format === "xlsx" ? { format } : undefined,
			headers: token ? { Authorization: `Bearer ${token}` } : undefined,
			responseType: "blob",
			timeout: 60_000,
		});
		const url = URL.createObjectURL(res.data);
		const link = document.createElement("a");
		link.href = url;
		link.download = fileName;
		document.body.appendChild(link);
		link.click();
		link.remove();
		setTimeout(() => URL.revokeObjectURL(url), 1000);
	} catch (error) {
		throw toFunGamesError(error);
	}
}
