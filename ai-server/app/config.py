"""Settings, read from the environment (and a local .env file in development)."""

from functools import lru_cache
from typing import Literal

from pydantic import Field, field_validator
from pydantic_settings import BaseSettings, SettingsConfigDict

StructuredMethod = Literal["json_schema", "json_mode", "function_calling"]
#: Claude's output_config.effort; empty = the model's default.
AnthropicEffort = Literal["", "low", "medium", "high", "xhigh", "max"]


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_file=".env", env_file_encoding="utf-8", extra="ignore")

    app_name: str = "MindSpear AI"
    app_env: Literal["development", "production", "test"] = "development"
    log_level: str = "info"
    #: Comma-separated browser origins allowed to call this server; empty = CORS off.
    cors_origins: str = ""

    # Sign-in check against the Laravel API.
    laravel_api_url: str = ""
    auth_disabled: bool = False
    auth_cache_seconds: int = 60
    auth_timeout_seconds: float = 10.0
    rate_limit_per_minute: int = 10
    #: Count each generation against the person's BDREN plan, through the Laravel API (off with AUTH_DISABLED).
    usage_metering: bool = True

    # LLM.
    llm_provider: Literal["openrouter", "openai", "anthropic"] = "openrouter"
    # OpenRouter: any model it lists ("anthropic/claude-sonnet-4.5", "openai/gpt-4o" ...).
    openrouter_api_key: str = ""
    openrouter_model: str = "anthropic/claude-sonnet-4.5"
    openrouter_base_url: str = ""
    #: The site shown for this app in the OpenRouter dashboard (its title is app_name).
    openrouter_app_url: str = ""
    # OpenAI directly.
    openai_api_key: str = ""
    openai_model: str = "gpt-4o"
    openai_base_url: str = ""
    # Claude through the Anthropic API directly.
    anthropic_api_key: str = ""
    anthropic_model: str = "claude-opus-5-5"
    #: A gateway or proxy in front of api.anthropic.com; empty = the API itself.
    anthropic_base_url: str = ""
    anthropic_effort: AnthropicEffort = ""
    #: On a safety decline, let the API re-run the request on a fallback model it picks.
    anthropic_fallbacks: bool = True
    #: Not read by the anthropic provider (current Claude models reject non-default sampling).
    llm_temperature: float = 0.7
    llm_timeout_seconds: float = 90.0
    llm_max_retries: int = 1
    #: Room for the longest answer (30 items); a cut-off answer is broken JSON and yields nothing.
    llm_max_tokens: int = Field(default=16_000, ge=1_000)
    #: function_calling works with every model that has tool use; json_schema needs structured-output support.
    #: The anthropic provider always uses json_schema (Claude's native structured output).
    llm_structured_method: StructuredMethod = "function_calling"
    llm_strict_schema: bool = False

    # Tracing (Langfuse): on when both keys are set.
    langfuse_public_key: str = ""
    langfuse_secret_key: str = ""
    langfuse_base_url: str = "https://cloud.langfuse.com"

    # Generation.
    generation_max_attempts: int = Field(default=2, ge=1, le=5)
    generation_max_topups: int = Field(default=1, ge=0, le=3)
    max_questions: int = Field(default=30, ge=1, le=100)
    max_text_chars: int = Field(default=60_000, ge=1_000)
    min_text_chars: int = Field(default=40, ge=1)

    @property
    def cors_origin_list(self) -> list[str]:
        return [origin.strip() for origin in self.cors_origins.split(",") if origin.strip()]

    @field_validator(
        "laravel_api_url", "openrouter_base_url", "openai_base_url", "anthropic_base_url", "langfuse_base_url", mode="before"
    )
    @classmethod
    def _strip_trailing_slash(cls, value: object) -> object:
        return value.rstrip("/") if isinstance(value, str) else value


@lru_cache
def get_settings() -> Settings:
    return Settings()
