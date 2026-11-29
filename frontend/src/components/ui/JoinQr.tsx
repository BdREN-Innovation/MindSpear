"use client";

import { useEffect, useRef, useState } from "react";
import { QRCodeCanvas } from "qrcode.react";
import { Check, Copy, Download, Maximize2, Users, X } from "lucide-react";
import { cn } from "@/lib/utils";

// The join QR for a live session (quiz, quest or fun game): shown full screen for a projector,
// downloaded as a PNG to send (WhatsApp, email, a slide), or its link copied.

export interface JoinQrInfo {
	/** What the QR opens: straight to the join step with the code filled in. */
	url: string;
	code: string;
	/** The session's title, on the full-screen card and the PNG. */
	title: string;
	/** People already in, on the full-screen card (optional). */
	people?: number;
}

const button =
	"inline-flex min-h-11 items-center justify-center gap-1.5 rounded-lg border border-stroke bg-white px-4 text-sm font-semibold text-dark hover:bg-gray-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 dark:border-stroke-dark dark:bg-dark-2 dark:text-white";

/** The join link without "https://", code included: "mindspear.app/play/P56HJV". */
function shownLink(url: string): string {
	return url.replace(/^https?:\/\//, "");
}

function fileSlug(text: string): string {
	return text.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "") || "session";
}

/** Wraps `text` onto lines no wider than `max` px (at most `lines` lines, the last ellipsised). */
function wrap(ctx: CanvasRenderingContext2D, text: string, max: number, lines: number): string[] {
	const words = text.split(/\s+/);
	const out: string[] = [];
	let line = "";
	for (const word of words) {
		const next = line ? `${line} ${word}` : word;
		if (ctx.measureText(next).width <= max || !line) line = next;
		else {
			out.push(line);
			line = word;
		}
	}
	if (line) out.push(line);
	if (out.length > lines) {
		const kept = out.slice(0, lines);
		let last = kept[lines - 1];
		while (ctx.measureText(`${last}…`).width > max && last.length > 1) last = last.slice(0, -1);
		kept[lines - 1] = `${last}…`;
		return kept;
	}
	return out;
}

/**
 * Saves a shareable PNG: the title, the QR, "Scan or go to … and enter" and the code. Drawn from the
 * hidden high-resolution QR canvas `qr` onto a white card.
 */
export function downloadJoinQrPng(qr: HTMLCanvasElement, info: JoinQrInfo): void {
	const width = 1200;
	const height = 1560;
	const canvas = document.createElement("canvas");
	canvas.width = width;
	canvas.height = height;
	const ctx = canvas.getContext("2d");
	if (!ctx) return;
	const font = getComputedStyle(document.body).fontFamily || "sans-serif";

	ctx.fillStyle = "#ffffff";
	ctx.fillRect(0, 0, width, height);
	ctx.fillStyle = "#111928";
	ctx.textAlign = "center";
	ctx.textBaseline = "top";

	ctx.font = `700 64px ${font}`;
	const titleLines = wrap(ctx, info.title || "Join the session", width - 160, 2);
	titleLines.forEach((line, i) => ctx.fillText(line, width / 2, 80 + i * 78));

	const qrSize = 860;
	const qrTop = 80 + titleLines.length * 78 + 50;
	ctx.imageSmoothingEnabled = false;
	ctx.drawImage(qr, (width - qrSize) / 2, qrTop, qrSize, qrSize);

	ctx.fillStyle = "#4B5563";
	ctx.font = `400 40px ${font}`;
	ctx.fillText(`Scan, or open ${shownLink(info.url)}`, width / 2, qrTop + qrSize + 48);
	ctx.fillStyle = "#111928";
	ctx.font = `700 120px ui-monospace, SFMono-Regular, Menlo, monospace`;
	ctx.fillText(info.code, width / 2, qrTop + qrSize + 118);

	const link = document.createElement("a");
	link.href = canvas.toDataURL("image/png");
	link.download = `${fileSlug(info.title)}-join-${fileSlug(info.code)}.png`;
	document.body.appendChild(link);
	link.click();
	link.remove();
}

/** A hidden 1024 px QR canvas for the PNG (the on-screen one may be small). */
function HiddenQr({ url, canvasRef }: { url: string; canvasRef: React.RefObject<HTMLCanvasElement | null> }) {
	return (
		<div aria-hidden className="pointer-events-none fixed -left-[9999px] top-0 opacity-0">
			<QRCodeCanvas ref={canvasRef} value={url} size={1024} marginSize={2} level="M" />
		</div>
	);
}

function CopyLink({ url }: { url: string }) {
	const [copied, setCopied] = useState(false);
	return (
		<button
			type="button"
			className={button}
			onClick={async () => {
				try {
					await navigator.clipboard.writeText(url);
					setCopied(true);
					setTimeout(() => setCopied(false), 1500);
				} catch {
					// Clipboard blocked: the link is shown to copy by hand.
				}
			}}
		>
			{copied ? <Check className="h-4 w-4" aria-hidden /> : <Copy className="h-4 w-4" aria-hidden />}
			{copied ? "Copied" : "Copy link"}
		</button>
	);
}

/** "Download PNG" for a join QR (renders its own hidden high-resolution QR). */
export function DownloadQrButton({ info, className }: { info: JoinQrInfo; className?: string }) {
	const qr = useRef<HTMLCanvasElement | null>(null);
	return (
		<>
			<HiddenQr url={info.url} canvasRef={qr} />
			<button type="button" className={cn(button, className)} onClick={() => qr.current && downloadJoinQrPng(qr.current, info)}>
				<Download className="h-4 w-4" aria-hidden /> Download PNG
			</button>
		</>
	);
}

/** Full-screen join card for a projector: big QR, the code and who has joined. Escape closes it. */
export function JoinQrFullScreen({ info, onClose }: { info: JoinQrInfo; onClose(): void }) {
	useEffect(() => {
		const onKey = (event: KeyboardEvent) => event.key === "Escape" && onClose();
		window.addEventListener("keydown", onKey);
		return () => window.removeEventListener("keydown", onKey);
	}, [onClose]);
	const size = typeof window !== "undefined" ? Math.min(520, window.innerHeight * 0.5, window.innerWidth * 0.8) : 440;
	return (
		<div role="dialog" aria-modal="true" aria-label="Join screen" className="fixed inset-0 z-[9999] flex flex-col items-center justify-center gap-5 overflow-auto bg-white p-6 text-dark">
			<div className="absolute right-4 top-4 flex flex-wrap justify-end gap-2">
				<DownloadQrButton info={info} />
				<CopyLink url={info.url} />
				<button type="button" onClick={onClose} className={button} autoFocus>
					<X className="h-4 w-4" aria-hidden /> Close
				</button>
			</div>
			<h2 className="max-w-4xl text-center text-3xl font-bold sm:text-5xl">{info.title}</h2>
			<div className="rounded-2xl border border-stroke bg-white p-4">
				<QRCodeCanvas value={info.url} size={size} marginSize={1} aria-label={`QR code for ${info.url}`} />
			</div>
			<p className="break-all text-center text-xl text-dark-4">
				Scan, or open <span className="font-semibold text-dark">{shownLink(info.url)}</span>
			</p>
			<p className="font-mono text-6xl font-semibold tracking-[0.2em] sm:text-8xl">{info.code}</p>
			{info.people !== undefined && (
				<p className="flex items-center gap-2 text-2xl text-dark-4">
					<Users className="h-6 w-6" aria-hidden />
					<span className="font-mono tabular-nums">{info.people}</span> joined
				</p>
			)}
		</div>
	);
}

/** The one "QR code" button: opens the full-screen join card, which has Download PNG and Copy link. */
export function ShowQrButton({ info, className, label = "QR code" }: { info: JoinQrInfo; className?: string; label?: string }) {
	const [open, setOpen] = useState(false);
	return (
		<>
			<button type="button" className={cn(button, className)} onClick={() => setOpen(true)}>
				<Maximize2 className="h-4 w-4" aria-hidden /> {label}
			</button>
			{open && <JoinQrFullScreen info={info} onClose={() => setOpen(false)} />}
		</>
	);
}
