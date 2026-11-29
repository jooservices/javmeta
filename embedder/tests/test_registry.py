import threading

import pytest

from embedder_service.registry import ModelRegistry, UnknownModel


def test_a_model_loads_when_it_is_first_asked_for_and_only_once(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)

    first = registry.get("alpha")
    second = registry.get("alpha")

    assert first is second
    assert behaviour.loads == {"alpha": 1}
    assert [s.loaded for s in registry.status()] == [True, False, False]


def test_an_alias_is_the_same_model(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)

    assert registry.get("alpha-query") is registry.get("alpha")


def test_an_unknown_model_is_refused(settings, behaviour):
    with pytest.raises(UnknownModel):
        ModelRegistry(settings, behaviour.factory).get("nothing")


def test_the_least_recently_used_model_leaves_when_the_limit_is_passed(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)
    alpha = registry.get("alpha")
    beta = registry.get("beta")
    registry.get("alpha")  # alpha is now the most recent, so beta is the one that leaves

    registry.get("gamma")

    assert beta.closed and not alpha.closed
    assert [(s.name, s.loaded) for s in registry.status()] == [("alpha", True), ("beta", False), ("gamma", True)]
    registry.get("beta")
    assert behaviour.loads["beta"] == 2


def test_a_failed_load_is_not_remembered(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)
    behaviour.fail_load = True
    with pytest.raises(RuntimeError):
        registry.get("alpha")
    assert not registry.status()[0].loaded

    behaviour.fail_load = False
    assert registry.get("alpha").loaded


def test_many_threads_asking_for_one_model_load_it_once(settings, behaviour):
    behaviour.load_delay = 0.05
    registry = ModelRegistry(settings, behaviour.factory)
    results = []

    def ask() -> None:
        results.append(registry.get("alpha"))

    threads = [threading.Thread(target=ask) for _ in range(8)]
    [t.start() for t in threads]
    [t.join() for t in threads]

    assert behaviour.loads == {"alpha": 1}
    assert len({id(r) for r in results}) == 1


def test_closing_the_registry_closes_every_loaded_model(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)
    registry.get("alpha"); registry.get("beta")

    registry.close()

    assert len(behaviour.backends) == 2
    assert all(instance.closed for instance in behaviour.backends)
    assert not any(s.loaded for s in registry.status())


def test_a_model_in_use_is_not_closed_when_it_is_evicted_but_when_its_request_ends(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)
    with registry.lease("alpha") as alpha:
        registry.get("beta")
        registry.get("gamma")   # alpha is the least recently used and leaves the registry ...

        assert not alpha.closed, "... but a request still uses it"
        assert [s.name for s in registry.status() if s.loaded] == ["beta", "gamma"]

    assert alpha.closed


def test_a_model_that_is_not_in_use_is_closed_at_once_when_it_is_evicted(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)
    with registry.lease("alpha") as alpha:
        pass
    registry.get("beta"); registry.get("alpha"); registry.get("gamma")   # beta leaves

    assert not alpha.closed
    assert behaviour.backends[1].closed


def test_two_requests_on_one_model_keep_it_open_until_both_end(settings, behaviour):
    registry = ModelRegistry(settings, behaviour.factory)
    with registry.lease("alpha") as first:
        with registry.lease("alpha"):
            registry.get("beta"); registry.get("gamma")
        assert not first.closed
    assert first.closed
