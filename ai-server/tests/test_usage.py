import httpx
import pytest

from app.errors import AuthError, QuotaError
from app.security.usage import UsageMeter
from tests.conftest import FakeLLM
from tests.test_api import QUIZ_ANSWER, body

RealAsyncClient = httpx.AsyncClient
API = "http://laravel.test/api/v1"


class Laravel(httpx.AsyncBaseTransport):
    """Answers the plan meter's calls in order and records them."""

    def __init__(self, *answers: httpx.Response):
        self.answers = list(answers)
        self.calls: list[tuple[str, str]] = []

    async def handle_async_request(self, request):
        assert request.headers["Authorization"] == "Bearer tok"
        self.calls.append((request.method, str(request.url)))
        return self.answers.pop(0) if len(self.answers) > 1 else self.answers[0]


def meter_with(monkeypatch, *answers: httpx.Response) -> tuple[UsageMeter, Laravel]:
    laravel = Laravel(*answers)
    monkeypatch.setattr(httpx, "AsyncClient", lambda **kw: RealAsyncClient(transport=laravel))
    return UsageMeter(api_url=f"{API}/", timeout=1), laravel


async def test_start_returns_the_run_token_and_done_reports_it(monkeypatch):
    meter, laravel = meter_with(monkeypatch, httpx.Response(201, json={"data": {"token": "01RUN"}}), httpx.Response(200))
    token = await meter.start("tok")
    await meter.done("tok", token)
    assert token == "01RUN"
    assert laravel.calls == [("POST", f"{API}/sso/plan/generations"), ("POST", f"{API}/sso/plan/generations/01RUN")]


async def test_cancel_deletes_the_run(monkeypatch):
    meter, laravel = meter_with(monkeypatch, httpx.Response(200))
    await meter.cancel("tok", "01RUN")
    await meter.cancel("tok", None)
    assert laravel.calls == [("DELETE", f"{API}/sso/plan/generations/01RUN")]


async def test_no_generations_left_is_a_quota_error_with_laravels_message(monkeypatch):
    message = "You've used all 5 AI generations your Free plan gives this month. More on 1 January, or upgrade your BDREN plan."
    meter, _ = meter_with(monkeypatch, httpx.Response(429, json={"status": False, "message": message, "data": {"code": "plan_limit_reached"}}))
    with pytest.raises(QuotaError) as caught:
        await meter.start("tok")
    assert caught.value.message == message and caught.value.status_code == 429


async def test_signed_out_is_an_auth_error(monkeypatch):
    meter, _ = meter_with(monkeypatch, httpx.Response(401))
    with pytest.raises(AuthError):
        await meter.start("tok")


@pytest.mark.parametrize("answer", [httpx.Response(404), httpx.Response(500), httpx.Response(201, json={"data": {}})])
async def test_unmetered_when_laravel_has_no_meter_or_fails(monkeypatch, answer):
    meter, _ = meter_with(monkeypatch, answer)
    assert await meter.start("tok") is None


async def test_unmetered_when_laravel_is_unreachable(monkeypatch):
    class Down(httpx.AsyncBaseTransport):
        async def handle_async_request(self, request):
            raise httpx.ConnectError("down")

    monkeypatch.setattr(httpx, "AsyncClient", lambda **kw: RealAsyncClient(transport=Down()))
    meter = UsageMeter(api_url=API, timeout=1)
    assert await meter.start("tok") is None
    await meter.done("tok", "01RUN")


class FakeMeter:
    def __init__(self, refuse: str | None = None):
        self.refuse = refuse
        self.events: list[tuple[str, str | None]] = []

    async def start(self, bearer):
        self.events.append(("start", bearer))
        if self.refuse:
            raise QuotaError(self.refuse)
        return "01RUN"

    async def done(self, bearer, token):
        self.events.append(("done", token))

    async def cancel(self, bearer, token):
        self.events.append(("cancel", token))


def client_with(client_factory, llm, meter):
    client = client_factory(llm)
    client.app.state.meter = meter
    return client


def test_a_generation_that_works_counts(client_factory):
    meter = FakeMeter()
    res = client_with(client_factory, FakeLLM(QUIZ_ANSWER), meter).post(
        "/v1/generate", json=body(), headers={"Authorization": "Bearer tok"}
    )
    assert res.status_code == 200
    assert meter.events == [("start", "tok"), ("done", "01RUN")]


def test_a_generation_that_fails_is_cancelled(client_factory):
    meter = FakeMeter()
    res = client_with(client_factory, FakeLLM("no json here"), meter).post("/v1/generate", json=body())
    assert res.status_code == 502
    assert meter.events == [("start", ""), ("cancel", "01RUN")]


def test_no_generations_left_is_a_429_and_nothing_is_written(client_factory):
    llm = FakeLLM(QUIZ_ANSWER)
    meter = FakeMeter(refuse="No AI generations left.")
    res = client_with(client_factory, llm, meter).post("/v1/generate", json=body())
    assert res.status_code == 429
    assert res.json() == {"error": "No AI generations left."}
    assert llm.prompts == []
