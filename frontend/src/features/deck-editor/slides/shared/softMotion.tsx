"use client";

import type { CSSProperties, ReactNode } from "react";
import { motion } from "framer-motion";
import { usePrefersReducedMotion } from "./hooks";

// Small, soft motion pieces shared by the big screen and the phones: the playful feel of a game
// without getting in the way. Every piece stands still when the device asks for reduced motion.

/** A gentle spring for things popping into place. */
export const SOFT_SPRING = { type: "spring", stiffness: 260, damping: 20 } as const;

/**
 * Soft rings pulsing out from behind `children` (an avatar, an icon): "something is about to happen".
 * `color` defaults to the deck's primary colour.
 */
export function PulseRings({ children, size, color = "var(--deck-primary, var(--color-primary))", className }: { children: ReactNode; size: string; color?: string; className?: string }) {
	const reduced = usePrefersReducedMotion();
	return (
		<span className={`relative inline-flex items-center justify-center ${className ?? ""}`} style={{ width: size, height: size }}>
			{reduced
				? null
				: [0, 1, 2].map((ring) => (
						<motion.span
							key={ring}
							aria-hidden
							className="absolute inset-0 rounded-full"
							style={{ border: `2px solid ${color}` }}
							initial={{ scale: 0.9, opacity: 0 }}
							animate={{ scale: [0.9, 1.7], opacity: [0.45, 0] }}
							transition={{ duration: 2.4, repeat: Infinity, delay: ring * 0.8, ease: "easeOut" }}
						/>
					))}
			<motion.span
				className="relative inline-flex items-center justify-center"
				animate={reduced ? undefined : { y: [0, -6, 0] }}
				transition={reduced ? undefined : { duration: 2.8, repeat: Infinity, ease: "easeInOut" }}
			>
				{children}
			</motion.span>
		</span>
	);
}

/** Three dots that bounce in turn: "waiting". */
export function BouncingDots({ color = "currentColor", size = "0.45em" }: { color?: string; size?: string }) {
	const reduced = usePrefersReducedMotion();
	return (
		<span aria-hidden className="inline-flex items-end gap-[0.25em]" style={{ height: `calc(${size} * 2)` }}>
			{[0, 1, 2].map((dot) => (
				<motion.span
					key={dot}
					className="inline-block rounded-full"
					style={{ width: size, height: size, background: color }}
					animate={reduced ? { opacity: 0.6 } : { y: [0, `calc(${size} * -0.9)`, 0], opacity: [0.5, 1, 0.5] }}
					transition={reduced ? undefined : { duration: 1.1, repeat: Infinity, delay: dot * 0.16, ease: "easeInOut" }}
				/>
			))}
		</span>
	);
}

/** A little burst of dots from a point (a correct answer, a celebration). Plays once after `delay` s. */
export function SparkleBurst({ delay = 0, colors, style }: { delay?: number; colors: string[]; style?: CSSProperties }) {
	const reduced = usePrefersReducedMotion();
	if (reduced) return null;
	const sparks = 10;
	return (
		<span aria-hidden className="pointer-events-none absolute" style={{ width: 0, height: 0, ...style }}>
			{Array.from({ length: sparks }, (_, i) => {
				const angle = (i / sparks) * Math.PI * 2 - Math.PI / 2;
				const distance = 3.2 + (i % 3) * 0.9; // cqw
				return (
					<motion.span
						key={i}
						className="absolute rounded-full"
						style={{ width: "0.7cqw", height: "0.7cqw", minWidth: 5, minHeight: 5, left: 0, top: 0, background: colors[i % colors.length] }}
						initial={{ x: 0, y: 0, scale: 0, opacity: 0 }}
						animate={{
							x: [`0cqw`, `${Math.cos(angle) * distance}cqw`],
							y: [`0cqw`, `${Math.sin(angle) * distance}cqw`],
							scale: [0, 1, 0.4],
							opacity: [0, 1, 0],
						}}
						transition={{ duration: 0.9, delay, ease: [0.22, 1, 0.36, 1] }}
					/>
				);
			})}
		</span>
	);
}
