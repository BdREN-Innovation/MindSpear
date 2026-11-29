import type { DeckProduct } from "@/features/deck/types";

// A small flat illustration for the free space on the right of a deck's header card:
// a quiz card with a timer and trophy for quizzes, a path up to a flag for quests. Decorative only.

const ORANGE = "#F79945";
const ORANGE_SOFT = "#FDE3CC";
const BLUE = "#5B8DEF";
const GREEN = "#3FB37F";
const PURPLE = "#9B7BEA";
const INK = "#1F2A44";
const LINE = "#E5E7EB";

function Plant({ x, y }: { x: number; y: number }) {
	return (
		<g transform={`translate(${x} ${y})`}>
			<path d="M8 0 C 2 -10, 4 -22, 8 -30 C 12 -22, 14 -10, 8 0Z" fill={GREEN} opacity="0.85" />
			<path d="M8 -4 C 0 -8, -4 -16, -4 -22 C 4 -20, 8 -12, 8 -4Z" fill={GREEN} opacity="0.6" />
			<path d="M8 -4 C 16 -8, 20 -16, 20 -22 C 12 -20, 8 -12, 8 -4Z" fill={GREEN} opacity="0.6" />
			<path d="M1 0 H15 L13 12 H3Z" fill={ORANGE} />
		</g>
	);
}

function QuizScene() {
	const tile = (x: number, y: number, color: string, check = false) => (
		<g>
			<rect x={x} y={y} width="50" height="22" rx="6" fill={color} />
			<circle cx={x + 11} cy={y + 11} r="5.5" fill="#fff" opacity="0.9" />
			<rect x={x + 21} y={y + 9} width="20" height="4" rx="2" fill="#fff" opacity="0.85" />
			{check && (
				<>
					<circle cx={x + 48} cy={y + 2} r="7" fill="#fff" stroke={GREEN} strokeWidth="2" />
					<path d={`M${x + 44.5} ${y + 2}l2.3 2.3 4.2-4.3`} stroke={GREEN} strokeWidth="2" fill="none" strokeLinecap="round" strokeLinejoin="round" />
				</>
			)}
		</g>
	);
	return (
		<>
			{/* soft ground */}
			<path d="M0 124 C 50 96, 110 100, 150 112 C 190 96, 225 98, 250 108 V124Z" fill={ORANGE_SOFT} />
			{/* quiz card: a question and four answers, one right */}
			<g transform="rotate(-3 112 62)">
				<rect x="52" y="14" width="124" height="96" rx="10" fill="#fff" stroke={LINE} strokeWidth="2" />
				<circle cx="68" cy="30" r="7" fill={ORANGE} />
				<text x="68" y="34" textAnchor="middle" fontSize="10" fontWeight="700" fill="#fff" fontFamily="inherit">?</text>
				<rect x="80" y="25" width="70" height="5" rx="2.5" fill={INK} opacity="0.8" />
				<rect x="80" y="34" width="44" height="4" rx="2" fill={INK} opacity="0.25" />
				{tile(60, 50, BLUE)}
				{tile(116, 50, ORANGE)}
				{tile(60, 78, GREEN, true)}
				{tile(116, 78, PURPLE)}
			</g>
			{/* stopwatch */}
			<g transform="translate(26 40)">
				<rect x="-3" y="-17" width="6" height="5" rx="1.5" fill={INK} opacity="0.7" />
				<circle r="15" fill="#fff" stroke={INK} strokeOpacity="0.7" strokeWidth="2.5" />
				<path d="M0 0 L0 -15 A15 15 0 0 1 13 7.5Z" fill={ORANGE} opacity="0.35" />
				<path d="M0 0 L0 -9" stroke={INK} strokeWidth="2.2" strokeLinecap="round" />
				<path d="M0 0 L6 3" stroke={INK} strokeWidth="2.2" strokeLinecap="round" />
				<circle r="2" fill={INK} />
			</g>
			{/* trophy */}
			<g transform="translate(210 62)">
				<path d="M-14 -16 H14 V-4 C14 8, -14 8, -14 -4Z" fill={ORANGE} />
				<path d="M-14 -12 C-24 -12, -24 2, -11 2" stroke={ORANGE} strokeWidth="3" fill="none" />
				<path d="M14 -12 C24 -12, 24 2, 11 2" stroke={ORANGE} strokeWidth="3" fill="none" />
				<rect x="-3" y="5" width="6" height="10" fill={ORANGE} opacity="0.85" />
				<rect x="-12" y="15" width="24" height="7" rx="2" fill={INK} opacity="0.8" />
				<path d="M0 -13 l1.8 3.6 4 .6 -2.9 2.8 .7 4 -3.6-1.9 -3.6 1.9 .7-4 -2.9-2.8 4-.6Z" fill="#fff" opacity="0.9" />
			</g>
			<Plant x={226} y={110} />
			<Plant x={14} y={110} />
			{/* sparkles */}
			<path d="M196 24 l2 5 5 2 -5 2 -2 5 -2-5 -5-2 5-2Z" fill={PURPLE} opacity="0.7" />
			<circle cx="234" cy="30" r="2.5" fill={BLUE} opacity="0.6" />
			<circle cx="40" cy="80" r="2.5" fill={GREEN} opacity="0.6" />
			<rect x="186" y="96" width="5" height="5" rx="1" fill={BLUE} opacity="0.5" transform="rotate(20 188 98)" />
		</>
	);
}

function QuestScene() {
	return (
		<>
			{/* hills */}
			<path d="M0 124 C 40 80, 80 80, 120 108 C 150 84, 200 70, 250 104 V124Z" fill={ORANGE_SOFT} />
			<path d="M60 124 C 110 96, 170 96, 250 120 V124Z" fill={GREEN} opacity="0.25" />
			{/* sun */}
			<circle cx="40" cy="30" r="14" fill={ORANGE} opacity="0.35" />
			<circle cx="40" cy="30" r="9" fill={ORANGE} opacity="0.8" />
			{/* winding path with checkpoints */}
			<path d="M30 122 C 70 112, 60 96, 100 92 S 150 70, 170 58 S 196 40, 204 34" stroke={INK} strokeOpacity="0.35" strokeWidth="2.5" strokeDasharray="5 5" fill="none" strokeLinecap="round" />
			<circle cx="62" cy="106" r="7" fill="#fff" stroke={GREEN} strokeWidth="2.5" />
			<path d="M59 106l2 2 4-4" stroke={GREEN} strokeWidth="2" fill="none" strokeLinecap="round" strokeLinejoin="round" />
			<circle cx="120" cy="84" r="7" fill="#fff" stroke={GREEN} strokeWidth="2.5" />
			<path d="M117 84l2 2 4-4" stroke={GREEN} strokeWidth="2" fill="none" strokeLinecap="round" strokeLinejoin="round" />
			<circle cx="170" cy="58" r="7" fill="#fff" stroke={BLUE} strokeWidth="2.5" />
			<circle cx="170" cy="58" r="2.5" fill={BLUE} />
			{/* flag */}
			<rect x="203" y="8" width="3" height="30" rx="1.5" fill={INK} />
			<path d="M206 9 H 230 L 223 16 L 230 23 H 206Z" fill={ORANGE} />
			<ellipse cx="204.5" cy="38" rx="9" ry="3" fill={INK} opacity="0.15" />
			{/* star */}
			<path d="M226 50 l2.2 4.5 5 .7 -3.6 3.5 .9 5 -4.5-2.4 -4.5 2.4 .9-5 -3.6-3.5 5-.7Z" fill={PURPLE} opacity="0.7" />
			<Plant x={14} y={112} />
			<circle cx="140" cy="30" r="2.5" fill={BLUE} opacity="0.6" />
			<circle cx="96" cy="50" r="2" fill={PURPLE} opacity="0.6" />
		</>
	);
}

export function DeckHeaderScene({ product, className }: { product: DeckProduct; className?: string }) {
	return (
		<svg viewBox="0 0 250 128" className={className} aria-hidden focusable="false">
			{product === "quest" ? <QuestScene /> : <QuizScene />}
		</svg>
	);
}
