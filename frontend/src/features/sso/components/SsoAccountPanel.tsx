"use client";

import { useCallback, useEffect, useState } from "react";
import { KeyRound, Loader2, Unlink } from "lucide-react";
import { toast } from "react-toastify";
import { ssoApi, ssoErrorMessage, type PlanUsage, type SsoStatus } from "../api";
import PlanUsageCard from "./PlanUsageCard";
import { redirectToSso } from "../session";

/** Profile section: connect / disconnect BDREN SSO and see the plan's limits. Hidden while SSO is off. */
export default function SsoAccountPanel() {
	const [status, setStatus] = useState<SsoStatus | null>(null);
	const [usage, setUsage] = useState<PlanUsage | null>(null);
	const [busy, setBusy] = useState(false);

	const load = useCallback(async () => {
		try {
			const next = await ssoApi.status();
			setStatus(next);
			setUsage(next.enabled ? await ssoApi.plan().catch(() => null) : null);
		} catch {
			setStatus(null);
		}
	}, []);

	useEffect(() => {
		load();
	}, [load]);

	if (!status?.enabled) return null;

	const connect = async () => {
		setBusy(true);
		try {
			await redirectToSso("link");
		} catch (error) {
			toast.error(ssoErrorMessage(error, "Could not start connecting BDREN."));
			setBusy(false);
		}
	};

	const disconnect = async () => {
		setBusy(true);
		try {
			await ssoApi.unlink();
			toast.success("BDREN account disconnected. Use your password or another sign-in method from now on.");
			await load();
		} catch (error) {
			toast.error(ssoErrorMessage(error, "Could not disconnect BDREN."));
		} finally {
			setBusy(false);
		}
	};

	return (
		<>
		<section className="mt-8 rounded-lg border border-stroke p-6 dark:border-dark-3" aria-labelledby="sso-panel-title">
			<div className="flex flex-wrap items-start justify-between gap-4">
				<div>
					<h2 id="sso-panel-title" className="flex items-center gap-2 text-lg font-semibold text-dark dark:text-white">
						<KeyRound className="h-5 w-5 text-secondary" aria-hidden />
						{status.provider_name}
					</h2>
					<p className="mt-1 text-sm text-dark-5 dark:text-dark-6">
						{status.linked && status.identity
							? `Connected${status.identity.email ? ` as ${status.identity.email}` : ""}. You can sign in with ${status.provider_name}.`
							: `Connect your ${status.provider_name} account to sign in with it and use your BDREN plan here.`}
					</p>
				</div>
				{status.linked ? (
					<button
						type="button"
						onClick={disconnect}
						disabled={busy}
						className="inline-flex items-center gap-2 rounded-lg border border-stroke px-4 py-2 text-sm font-medium text-dark hover:border-red hover:text-red disabled:opacity-60 dark:border-dark-3 dark:text-white"
					>
						{busy ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden /> : <Unlink className="h-4 w-4" aria-hidden />}
						Disconnect
					</button>
				) : (
					<button
						type="button"
						onClick={connect}
						disabled={busy}
						className="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-opacity-90 disabled:opacity-60"
					>
						{busy ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden /> : <KeyRound className="h-4 w-4" aria-hidden />}
						Connect
					</button>
				)}
			</div>

		</section>
		{usage?.configured && usage.known ? <PlanUsageCard usage={usage} /> : null}
		</>
	);
}
