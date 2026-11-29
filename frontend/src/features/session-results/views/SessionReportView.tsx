"use client";

import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import Image from "next/image";
import { ArrowLeft, Printer } from "lucide-react";
import { toDeckApiError } from "@/features/deck/api/errors";
import { productCopy } from "@/features/deck/productCopy";
import type { DeckProduct } from "@/features/deck/types";
import { sessionResultsApiFor, type SessionReport } from "../api";

type Cell = string | number | null;

function Table({ caption, rows }: { caption: string; rows: Cell[][] }) {
	const [header, ...body] = rows;
	return (
		<section className="mt-8 break-inside-avoid-page">
			<h2 className="mb-2 text-base font-bold text-[#111928]">{caption}</h2>
			{body.length === 0 ? (
				<p className="text-sm text-[#637381]">Nothing to show.</p>
			) : (
				<table className="w-full border-collapse text-[13px]">
					<thead>
						<tr>
							{header.map((cell, i) => (
								<th key={i} scope="col" className="border-b-2 border-[#111928] px-2 py-1.5 text-left font-semibold text-[#111928]">
									{cell}
								</th>
							))}
						</tr>
					</thead>
					<tbody>
						{body.map((row, r) => (
							<tr key={r} className="break-inside-avoid border-b border-[#E5E7EB]">
								{row.map((cell, c) => (
									<td key={c} className={`px-2 py-1.5 align-top text-[#111928] ${typeof cell === "number" ? "text-right tabular-nums" : ""}`}>
										{cell ?? ""}
									</td>
								))}
							</tr>
						))}
					</tbody>
				</table>
			)}
		</section>
	);
}

/**
 * A session's one-page report (summary, leaderboard, question stats: the same numbers as the Excel
 * download), laid out for paper. Opens the print dialog once loaded, where "Save as PDF" makes the PDF.
 */
export function SessionReportView({ product, deckId, sessionId }: { product: DeckProduct; deckId: number; sessionId: number }) {
	const copy = productCopy(product);
	const [report, setReport] = useState<SessionReport | null>(null);
	const [error, setError] = useState<string | null>(null);
	const printed = useRef(false);

	useEffect(() => {
		const controller = new AbortController();
		sessionResultsApiFor(product)
			.getReport(sessionId, controller.signal)
			.then(setReport)
			.catch((reason) => {
				const err = toDeckApiError(reason);
				if (err.code !== "cancelled") setError(err.code === "not_found" ? "This session could not be found." : err.message);
			});
		return () => controller.abort();
	}, [product, sessionId]);

	useEffect(() => {
		if (!report || printed.current) return;
		printed.current = true;
		document.title = `${report.title} – session ${sessionId} report`;
		const timer = setTimeout(() => window.print(), 400);
		return () => clearTimeout(timer);
	}, [report, sessionId]);

	return (
		<div className="mx-auto max-w-4xl px-6 py-6 print:max-w-none print:p-0">
			<style>{"@page { size: A4; margin: 14mm; } @media print { body { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }"}</style>
			<div className="mb-6 flex flex-wrap items-center justify-between gap-3 print:hidden">
				<Link href={copy.sessionResultsHref(deckId, sessionId)} className="inline-flex min-h-11 items-center gap-1 text-sm text-[#637381] hover:text-[#111928]">
					<ArrowLeft className="h-4 w-4" aria-hidden /> Back to results
				</Link>
				<button
					type="button"
					onClick={() => window.print()}
					disabled={!report}
					className="inline-flex min-h-11 items-center gap-1.5 rounded-lg bg-primary px-4 text-sm font-semibold text-dark hover:bg-primary-dark disabled:opacity-60"
				>
					<Printer className="h-4 w-4" aria-hidden /> Print or save as PDF
				</button>
			</div>

			{error ? (
				<p role="alert" className="rounded-lg border border-red-light-3 bg-red-light-5 px-4 py-3 text-sm text-[#B42318]">
					{error}
				</p>
			) : !report ? (
				<p role="status" className="text-sm text-[#637381]">
					Preparing the report…
				</p>
			) : (
				<article>
					<header className="flex items-start justify-between gap-4 border-b border-[#E5E7EB] pb-4">
						<div>
							<p className="text-xs font-semibold uppercase tracking-wide text-[#637381]">{copy.Noun} session report</p>
							<h1 className="mt-1 text-2xl font-bold text-[#111928]">{report.title}</h1>
						</div>
						<Image src="/images/logo/logo.svg" alt="MindSpear" width={132} height={24} />
					</header>
					<dl className="mt-4 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
						{report.summary.slice(1).map(([label, value]) => (
							<div key={label}>
								<dt className="text-[#637381]">{label}</dt>
								<dd className="font-semibold text-[#111928]">{value}</dd>
							</div>
						))}
					</dl>
					<Table caption={report.people.title} rows={report.people.rows} />
					<Table caption="Question stats" rows={report.stats} />
					<p className="mt-8 text-xs text-[#637381]">Every answer is in the Excel download.</p>
				</article>
			)}
		</div>
	);
}
