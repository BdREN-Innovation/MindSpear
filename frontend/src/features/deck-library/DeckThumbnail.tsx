import Image from "next/image";
import { cn } from "@/lib/utils";
import type { DeckProduct } from "@/features/deck/types";

const ICONS: Record<DeckProduct, string> = {
	quiz: "/images/icons/quiz.svg",
	quest: "/images/icons/quest.svg",
};

/**
 * A deck's thumbnail when it has no cover image: the quiz or quest icon on a plain light panel
 * (16:9, like the slides). A cover chosen for the deck is shown instead, where one exists.
 */
export function DeckThumbnail({ product, className }: { product: DeckProduct; className?: string }) {
	return (
		<div className={cn("relative flex aspect-video w-full items-center justify-center rounded-lg bg-gray-1 dark:bg-dark-2", className)} aria-hidden>
			<Image src={ICONS[product]} alt="" width={96} height={96} className="h-[46%] w-auto" />
		</div>
	);
}
