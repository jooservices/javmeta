import time

from fastapi.testclient import TestClient

from embedder_service.app import create_app


def wait_until(condition, timeout=3.0):
    deadline = time.time() + timeout
    while time.time() < deadline:
        if condition():
            return True
        time.sleep(0.01)
    return False


def test_health_is_not_ready_before_the_default_model_loads_and_ready_after(settings, behaviour):
    behaviour.hold_load = True
    with TestClient(create_app(settings, behaviour.factory)) as client:
        assert behaviour.loading.wait(timeout=3), "the warm-up did not start loading"
        before = client.get("/health")
        assert before.status_code == 503
        assert before.json()["status"] == "not_ready"
        behaviour.release_load.set()

        assert wait_until(lambda: client.get("/health").status_code == 200)
        after = client.get("/health").json()

    assert after["status"] == "ready" and after["default_model"] == "alpha"
    assert behaviour.loads == {"alpha": 1}


def test_health_stays_not_ready_while_the_default_model_cannot_load(settings, behaviour):
    behaviour.fail_load = True
    with TestClient(create_app(settings, behaviour.factory)) as client:
        assert wait_until(lambda: "failed" in client.get("/health").json()["reason"])
        response = client.get("/health")

    assert response.status_code == 503
    assert response.json()["reason"] == "the default model failed: RuntimeError"


def test_health_is_not_ready_when_the_model_returns_an_unexpected_vector(settings, behaviour):
    behaviour.wrong_size = 3
    with TestClient(create_app(settings, behaviour.factory)) as client:
        assert wait_until(lambda: "unexpected" in client.get("/health").json()["reason"])


def test_health_recovers_when_the_model_works_again_after_the_cache_time(settings, behaviour):
    from dataclasses import replace

    quick = replace(settings, health_cache_seconds=0.0)
    behaviour.fail_encode = True
    with TestClient(create_app(quick, behaviour.factory)) as client:
        assert wait_until(lambda: client.get("/health").status_code == 503 and "failed" in client.get("/health").json()["reason"])
        behaviour.fail_encode = False
        assert wait_until(lambda: client.get("/health").status_code == 200)


def test_models_lists_every_configured_model_and_what_is_loaded(settings, behaviour):
    with TestClient(create_app(settings, behaviour.factory)) as client:
        assert wait_until(lambda: client.get("/health").status_code == 200)
        body = client.get("/v1/models").json()

    assert body["object"] == "list"
    by_id = {m["id"]: m for m in body["data"]}
    assert set(by_id) == {"alpha", "beta", "gamma"}
    assert by_id["alpha"]["loaded"] is True and by_id["beta"]["loaded"] is False
    assert by_id["alpha"]["default"] is True and by_id["beta"]["default"] is False
    assert by_id["alpha"]["dimensions"] == 4 and by_id["alpha"]["model_version"] == "org/alpha@1"
    assert by_id["alpha"]["aliases"] == ["alpha-passage", "alpha-query"]


def test_limits_report_the_configured_limits(settings, behaviour):
    with TestClient(create_app(settings, behaviour.factory, warm_up=False)) as client:
        body = client.get("/v1/limits").json()

    assert body == {
        "max_text_chars": 4000,
        "max_batch_size": 64,
        "max_batch_chars": 64000,
        "default_model": "alpha",
        "max_concurrent": 2,
        "max_queue": 64,
        "max_queue_per_tenant": 16,
        "max_wait_seconds": 30.0,
        "running": 0,
        "waiting": {"interactive": 0, "bulk": 0},
    }


def test_metrics_report_readiness_and_the_models_in_memory(settings, behaviour):
    with TestClient(create_app(settings, behaviour.factory)) as client:
        assert "embedder_ready 0.0" in client.get("/metrics").text or "embedder_ready 1.0" in client.get("/metrics").text
        assert wait_until(lambda: client.get("/health").status_code == 200)
        response = client.get("/metrics")

    assert response.status_code == 200
    assert response.headers["content-type"].startswith("text/plain")
    text = response.text
    assert "embedder_ready 1.0" in text
    assert 'embedder_model_loaded{model="alpha"} 1.0' in text
    assert 'embedder_model_loaded{model="beta"} 0.0' in text
    assert 'embedder_model_load_seconds{model="alpha"}' in text
    assert 'embedder_info{version="0.1.0"} 1.0' in text


def test_a_service_without_warm_up_is_not_ready_until_asked(settings, behaviour):
    with TestClient(create_app(settings, behaviour.factory, warm_up=False)) as client:
        assert client.get("/health").status_code == 503
        assert behaviour.loads == {}
