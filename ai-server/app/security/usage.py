"""
Each generation counts against the person's BDREN plan (`ai_generations`).
Laravel holds the plan and the count; this server only asks, with the
person's own bearer token: start before writing (refused when none are
left), done when it worked, cancel when it didn't. The run token Laravel
hands back stays on this server, so the browser can't cancel a run that
worked. If Laravel can't be asked, the generation goes ahead unmetered:
Laravel itself decides how strict to be when bdren.ai is down.
"""

from __future__ import annotations

import logging

import httpx

from app.errors import AuthError, QuotaError

log = logging.getLogger(__name__)

PATH = "/sso/plan/generations"


class UsageMeter:
    def __init__(self, *, api_url: str, timeout: float) -> None:
        self._api_url = api_url.rstrip("/")
        self._timeout = timeout

    async def start(self, bearer: str) -> str | None:
        """The run's token, or None when the generation isn't metered. Raises QuotaError when none are left."""
        res = await self._send("POST", PATH, bearer)
        if res is None:
            return None
        if res.status_code == 429:
            raise QuotaError(_message(res) or "Your plan has no AI generations left. Upgrade your BDREN plan for more.")
        if res.status_code == 401:
            raise AuthError("Please sign in again to generate questions.")
        if res.status_code == 404:
            # A Laravel without the plan meter: nothing to count against.
            return None
        if res.status_code >= 400:
            log.warning("usage meter refused the start: HTTP %s", res.status_code)
            return None
        try:
            token = res.json()["data"]["token"]
        except (ValueError, KeyError, TypeError):
            log.warning("usage meter answered without a run token")
            return None
        return token if isinstance(token, str) and token else None

    async def done(self, bearer: str, token: str | None) -> None:
        if token:
            await self._send("POST", f"{PATH}/{token}", bearer)

    async def cancel(self, bearer: str, token: str | None) -> None:
        if token:
            await self._send("DELETE", f"{PATH}/{token}", bearer)

    async def _send(self, method: str, path: str, bearer: str) -> httpx.Response | None:
        if not self._api_url:
            return None
        try:
            async with httpx.AsyncClient(timeout=self._timeout) as client:
                return await client.request(
                    method,
                    f"{self._api_url}{path}",
                    headers={"Authorization": f"Bearer {bearer}", "Accept": "application/json"},
                )
        except httpx.HTTPError as exc:
            log.warning("usage meter unreachable (%s %s): %s", method, path, exc)
            return None


class NoMeter:
    """Development (AUTH_DISABLED) or USAGE_METERING=false: nothing is counted."""

    async def start(self, bearer: str) -> str | None:
        return None

    async def done(self, bearer: str, token: str | None) -> None:
        return None

    async def cancel(self, bearer: str, token: str | None) -> None:
        return None


def _message(res: httpx.Response) -> str:
    try:
        message = res.json().get("message")
    except (ValueError, AttributeError):
        return ""
    return message if isinstance(message, str) else ""
