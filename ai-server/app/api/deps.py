"""FastAPI dependencies: the services built at startup, and the signed-in user."""

from __future__ import annotations

from typing import Annotated

from fastapi import Depends, Header, Request

from app.generation.service import GenerationService
from app.errors import AuthError
from app.security.auth import NoAuth, TokenVerifier, User, bearer_token
from app.security.rate_limit import RateLimiter
from app.security.usage import NoMeter, UsageMeter


def get_generation_service(request: Request) -> GenerationService:
    return request.app.state.generation


async def require_user(request: Request, authorization: Annotated[str | None, Header()] = None) -> User:
    verifier: TokenVerifier | NoAuth = request.app.state.verifier
    limiter: RateLimiter = request.app.state.limiter
    token = "" if isinstance(verifier, NoAuth) else bearer_token(authorization)
    user = await verifier.verify(token)
    limiter.hit(user.key)
    return user


def get_meter(request: Request) -> UsageMeter | NoMeter:
    return request.app.state.meter


def request_token(authorization: Annotated[str | None, Header()] = None) -> str:
    """The caller's bearer token (already checked by require_user), or "" without one (AUTH_DISABLED)."""
    try:
        return bearer_token(authorization)
    except AuthError:
        return ""


CurrentUser = Annotated[User, Depends(require_user)]
Generation = Annotated[GenerationService, Depends(get_generation_service)]
Meter = Annotated[UsageMeter | NoMeter, Depends(get_meter)]
BearerToken = Annotated[str, Depends(request_token)]
