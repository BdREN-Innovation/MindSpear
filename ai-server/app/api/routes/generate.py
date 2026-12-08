from fastapi import APIRouter

from app.api.deps import BearerToken, CurrentUser, Generation, Meter
from app.generation.schemas.request import GenerateRequest
from app.generation.schemas.response import GenerateResponse, TargetsResponse

router = APIRouter(prefix="/v1", tags=["generation"])


@router.get("/targets", response_model=TargetsResponse)
def targets(generation: Generation) -> TargetsResponse:
    """The targets this server can write for, their question types and the size limits."""
    return generation.targets()


@router.post("/generate", response_model=GenerateResponse)
async def generate(
    body: GenerateRequest, user: CurrentUser, generation: Generation, meter: Meter, token: BearerToken
) -> GenerateResponse:
    """Writes questions / tasks / slides of `target` from `textData`. Needs the user's Laravel bearer token.
    Counts as one of the plan's AI generations when it works (429 when none are left)."""
    run = await meter.start(token)
    try:
        result = await generation.generate(body, user_id=user.id)
    except BaseException:
        await meter.cancel(token, run)
        raise
    await meter.done(token, run)
    return result
