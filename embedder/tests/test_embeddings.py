import asyncio
import threading
from dataclasses import replace

import httpx
import pytest
from fastapi.testclient import TestClient

from embedder_service.app import create_app
from embedder_service.config import ModelSpec


@pytest.fixture
def client(settings, behaviour):
    with TestClient(create_app(settings, behaviour.factory, warm_up=False)) as test_client:
        yield test_client


def post(client, body, headers=None):
    return client.post("/v1/embeddings", json=body, headers=headers or {})


def test_a_text_is_embedded_with_the_contract_of_the_api(client, behaviour):
    response = post(client, {"model": "alpha", "input": "hello world"})

    assert response.status_code == 200
    body = response.json()
    assert body["object"] == "list" and body["model"] == "alpha"
    assert body["dimensions"] == 4 and body["model_version"] == "org/alpha@1"
    assert body["data"] == [{"object": "embedding", "index": 0, "embedding": [1.0, 1.0, 1.0, 1.0]}]
    assert body["usage"] == {"prompt_tokens": 3, "total_tokens": 3}  # "passage: hello world" is three words to the fake tokenizer


def test_a_list_keeps_its_order_and_an_alias_names_the_model(client):
    body = post(client, {"model": "alpha-query", "input": ["one", "two", "three"]}).json()

    assert [item["index"] for item in body["data"]] == [0, 1, 2]
    assert body["model"] == "alpha"


def test_e5_models_get_their_prefix_and_other_models_do_not(client, behaviour):
    post(client, {"model": "alpha", "input": "text"})
    post(client, {"model": "alpha-query", "input": "text"})
    post(client, {"model": "alpha", "input": "text", "prefix_mode": "query"})
    post(client, {"model": "alpha", "input": "text", "prefix_mode": "none"})
    post(client, {"model": "beta", "input": "text", "prefix_mode": "query"})

    sent = {instance.spec.name: [e for batch in instance.encoded for e in batch] for instance in behaviour.backends}
    assert sent["alpha"] == ["passage: text", "query: text", "query: text", "text"]
    assert sent["beta"] == ["text"]


def test_an_unknown_prefix_mode_is_refused(client):
    response = post(client, {"model": "alpha", "input": "x", "prefix_mode": "document"})

    assert response.status_code == 400 and response.json()["error"]["type"] == "invalid_request"


def test_normalize_can_be_switched_off(client, behaviour):
    seen = []
    original = behaviour.factory

    def factory(spec, settings):
        backend = original(spec, settings)
        encode = backend.encode
        backend.encode = lambda texts, normalize: (seen.append(normalize), encode(texts, normalize))[1]
        return backend

    with TestClient(create_app(client.app.state.settings, factory, warm_up=False)) as other:
        post(other, {"model": "alpha", "input": "x"})
        post(other, {"model": "alpha", "input": "x", "normalize": False})

    assert seen == [True, False]


def test_an_unknown_model_is_404(client):
    response = post(client, {"model": "nothing", "input": "x"})

    assert response.status_code == 404 and response.json()["error"]["type"] == "model_not_found"


@pytest.mark.parametrize("payload", [{"model": "alpha", "input": []}, {"model": "alpha", "input": ""}, {"model": "alpha", "input": ["fine", "  "]}])
def test_an_empty_input_is_refused(client, payload):
    response = post(client, payload)

    assert response.status_code == 400 and "input" in response.json()["error"]["message"]


def test_a_malformed_request_is_422(client):
    assert client.post("/v1/embeddings", json={"input": "x"}).status_code == 422


def test_a_text_above_the_maximum_length_is_413_and_nothing_is_embedded(settings, behaviour):
    limited = replace(settings, max_text_chars=10)
    with TestClient(create_app(limited, behaviour.factory, warm_up=False)) as client:
        response = post(client, {"model": "alpha", "input": ["short", "this one is far too long"]})

    assert response.status_code == 413
    error = response.json()["error"]
    assert error["type"] == "payload_too_large" and error["reason"] == "text_too_long" and error["index"] == 1
    assert behaviour.loads == {}, "an oversized request must not reach the model"


def test_a_batch_above_the_limits_is_413(settings, behaviour):
    limited = replace(settings, max_batch_size=2, max_batch_chars=12)
    with TestClient(create_app(limited, behaviour.factory, warm_up=False)) as client:
        too_many = post(client, {"model": "alpha", "input": ["a", "b", "c"]})
        too_long = post(client, {"model": "alpha", "input": ["aaaaaaa", "bbbbbbb"]})
        exactly = post(client, {"model": "alpha", "input": ["aaaaaa", "bbbbbb"]})

    assert (too_many.status_code, too_many.json()["error"]["reason"]) == (413, "batch_too_large")
    assert (too_long.status_code, too_long.json()["error"]["reason"]) == (413, "batch_too_long")
    assert exactly.status_code == 200


def test_the_priority_header_is_checked(client):
    response = post(client, {"model": "alpha", "input": "x"}, {"X-Embedder-Priority": "urgent"})

    assert response.status_code == 400
    assert post(client, {"model": "alpha", "input": "x"}, {"X-Embedder-Priority": "interactive"}).status_code == 200


def test_a_model_that_fails_answers_503_with_retry_after_and_frees_its_place(settings, behaviour):
    behaviour.fail_encode = True
    with TestClient(create_app(settings, behaviour.factory, warm_up=False)) as client:
        response = post(client, {"model": "alpha", "input": "x"})
        running = client.get("/v1/limits").json()["running"]

    assert response.status_code == 503 and response.headers["retry-after"] == "5"
    assert running == 0


def test_overload_is_refused_with_retry_after_and_interactive_requests_are_served_first(settings, behaviour):
    tight = replace(settings, max_concurrent=1, max_queue=2, max_queue_per_tenant=10, max_wait_seconds=10.0)
    behaviour.gate.clear()
    app = create_app(tight, behaviour.factory, warm_up=False)
    order = []

    async def scenario():
        async with httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url="http://embedder") as client:
            async def send(label, priority):
                response = await client.post("/v1/embeddings", json={"model": "alpha", "input": label}, headers={"X-Embedder-Priority": priority})
                if response.status_code == 200:
                    order.append(label)
                return response

            first = asyncio.create_task(send("first", "bulk"))
            await asyncio.get_running_loop().run_in_executor(None, behaviour.started.acquire)   # the first request is encoding
            bulk = asyncio.create_task(send("bulk", "bulk"))
            await asyncio.sleep(0.05)
            interactive = asyncio.create_task(send("interactive", "interactive"))
            await asyncio.sleep(0.05)
            refused = await send("one-too-many", "interactive")
            assert refused.status_code == 503
            assert refused.headers["retry-after"].isdigit() and int(refused.headers["retry-after"]) >= 1
            assert refused.json()["error"]["reason"] == "queue_full"

            behaviour.gate.set()
            await asyncio.gather(first, bulk, interactive)

    asyncio.run(scenario())

    assert order == ["first", "interactive", "bulk"]


def test_a_tenant_over_its_queue_gets_429(settings, behaviour):
    tight = replace(settings, max_concurrent=1, max_queue=10, max_queue_per_tenant=0)
    behaviour.gate.clear()
    app = create_app(tight, behaviour.factory, warm_up=False)

    async def scenario():
        async with httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url="http://embedder") as client:
            first = asyncio.create_task(client.post("/v1/embeddings", json={"model": "alpha", "input": "a"}))
            await asyncio.get_running_loop().run_in_executor(None, behaviour.started.acquire)
            refused = await client.post("/v1/embeddings", json={"model": "alpha", "input": "b"})
            behaviour.gate.set()
            await first
            return refused

    refused = asyncio.run(scenario())

    assert refused.status_code == 429 and refused.headers["retry-after"].isdigit()
    assert refused.json()["error"]["reason"] == "tenant_queue_full"


def test_requests_and_refusals_are_counted_in_the_metrics(settings, behaviour):
    tight = replace(settings, max_text_chars=5)
    with TestClient(create_app(tight, behaviour.factory, warm_up=False)) as client:
        post(client, {"model": "alpha", "input": "ok"})
        post(client, {"model": "alpha", "input": "far too long"})
        text = client.get("/metrics").text

    assert 'embedder_embeddings_requests_total{status="200"} 1.0' in text
    assert 'embedder_embeddings_requests_total{status="413"} 1.0' in text
    assert "embedder_embeddings_seconds_count 2.0" in text
    assert 'embedder_requests_waiting{priority="interactive"} 0.0' in text
    assert "embedder_requests_running 0.0" in text


def test_rejections_are_counted_by_reason(settings, behaviour):
    tight = replace(settings, max_concurrent=1, max_queue=0)
    behaviour.gate.clear()
    app = create_app(tight, behaviour.factory, warm_up=False)

    async def scenario():
        async with httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url="http://embedder") as client:
            first = asyncio.create_task(client.post("/v1/embeddings", json={"model": "alpha", "input": "a"}))
            await asyncio.get_running_loop().run_in_executor(None, behaviour.started.acquire)
            await client.post("/v1/embeddings", json={"model": "alpha", "input": "b"})
            text = (await client.get("/metrics")).text
            behaviour.gate.set()
            await first
            return text

    assert 'embedder_embeddings_rejected_total{reason="queue_full"} 1.0' in asyncio.run(scenario())


def test_an_unknown_prefix_mode_is_refused_for_every_model(client):
    assert post(client, {"model": "beta", "input": "x", "prefix_mode": "document"}).status_code == 400
    assert post(client, {"model": "beta", "input": "x", "prefix_mode": "query"}).status_code == 200


def test_a_body_that_breaks_the_contract_is_422_in_the_documented_envelope_and_counted(settings, behaviour):
    with TestClient(create_app(settings, behaviour.factory, warm_up=False)) as client:
        missing_model = client.post("/v1/embeddings", json={"input": "x"})
        not_text = client.post("/v1/embeddings", json={"model": "alpha", "input": 5})
        metrics = client.get("/metrics").text

    assert missing_model.status_code == 422
    assert missing_model.json()["error"]["type"] == "invalid_request" and "model" in missing_model.json()["error"]["message"]
    assert not_text.status_code == 422 and "input" in not_text.json()["error"]["message"]
    assert 'embedder_embeddings_requests_total{status="422"} 2.0' in metrics
    assert "embedder_embeddings_seconds_count 2.0" in metrics


def test_a_caller_that_is_gone_gets_499_and_nothing_is_embedded(settings, behaviour, monkeypatch):
    from embedder_service.disconnect import ClientGone

    async def gone(*_, **__):
        raise ClientGone

    monkeypatch.setattr("embedder_service.app.acquire_unless_gone", gone)
    with TestClient(create_app(settings, behaviour.factory, warm_up=False)) as client:
        response = post(client, {"model": "alpha", "input": "x"})

    assert response.status_code == 499 and response.json()["error"]["type"] == "client_closed_request"
    assert behaviour.loads == {}
