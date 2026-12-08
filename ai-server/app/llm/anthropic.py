"""Claude through the Anthropic API directly (LangChain's ChatAnthropic over the official SDK)."""

from __future__ import annotations

from typing import Any

import httpx2
from langchain_anthropic import ChatAnthropic

from app.config import AnthropicEffort, Settings
from app.errors import ConfigurationError
from app.llm.structured import LangChainStructuredLLM

#: On a safety decline the API re-runs the request on a model it picks, inside the same call.
FALLBACK_BETA = "server-side-fallback-2026-07-01"


class AnthropicStructuredLLM(LangChainStructuredLLM):
    def __init__(
        self,
        *,
        api_key: str,
        model: str,
        base_url: str = "",
        timeout: float = 90.0,
        max_retries: int = 1,
        max_tokens: int | None = None,
        effort: AnthropicEffort = "",
        fallbacks: bool = True,
        http_client: httpx2.AsyncClient | None = None,
    ) -> None:
        """`http_client` (tests) is an httpx2 client: the Anthropic SDK is built on httpx2, not httpx."""
        if not api_key:
            raise ConfigurationError("AI generation is not configured on this server (ANTHROPIC_API_KEY is empty).")
        extra: dict[str, Any] = {}
        if fallbacks:
            extra = {"betas": [FALLBACK_BETA], "model_kwargs": {"fallbacks": "default"}}
        chat = ChatAnthropic(
            model=model,
            api_key=api_key,
            base_url=base_url or None,
            # No temperature: current Claude models reject non-default sampling values.
            timeout=timeout,
            max_retries=max_retries,
            max_tokens=max_tokens or 16_000,
            effort=effort or None,  # empty: the model's own default
            http_async_client=http_client,
            **extra,
        )
        # Native structured output (output_config.format). Not function_calling: that forces a
        # tool choice, which current Claude models reject; and the schema is always enforced, so no strict flag.
        super().__init__(chat, model=model, method="json_schema", strict=False)

    @classmethod
    def from_settings(cls, settings: Settings) -> AnthropicStructuredLLM:
        return cls(
            api_key=settings.anthropic_api_key,
            model=settings.anthropic_model,
            base_url=settings.anthropic_base_url,
            timeout=settings.llm_timeout_seconds,
            max_retries=settings.llm_max_retries,
            max_tokens=settings.llm_max_tokens,
            effort=settings.anthropic_effort,
            fallbacks=settings.anthropic_fallbacks,
        )
