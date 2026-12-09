from __future__ import annotations

import threading
import time
from collections.abc import Sequence

import pytest

from embedder_service.config import ModelSpec, Settings


class FakeBackend:
    """A model without weights: its load can be slow, fail, or return the wrong shape."""

    def __init__(self, spec: ModelSpec, settings: Settings, behaviour: "Behaviour") -> None:
        self.spec = spec
        self.behaviour = behaviour
        self.closed = False
        self.loaded = False
        self.encoded: list[list[str]] = []

    def load(self) -> None:
        self.behaviour.loads[self.spec.name] = self.behaviour.loads.get(self.spec.name, 0) + 1
        self.behaviour.loading.set()
        if self.behaviour.hold_load:
            # A test that holds the load opens `release_load` when it has looked at the not-ready service.
            self.behaviour.release_load.wait(timeout=5)
        if self.behaviour.load_delay:
            time.sleep(self.behaviour.load_delay)
        if self.behaviour.fail_load:
            raise RuntimeError("the weights are missing")
        self.loaded = True

    def encode(self, texts: Sequence[str], normalize: bool) -> list[list[float]]:
        self.behaviour.started.release()
        self.behaviour.gate.wait(timeout=5)
        if self.behaviour.fail_encode:
            raise RuntimeError("out of memory")
        self.encoded.append(list(texts))
        size = self.behaviour.wrong_size or self.spec.dimensions
        return [[1.0] * size for _ in texts]

    def token_count(self, texts: Sequence[str]) -> int:
        return sum(len(text.split()) for text in texts)

    def close(self) -> None:
        self.closed = True
        self.loaded = False


class Behaviour:
    def __init__(self) -> None:
        self.load_delay = 0.0
        self.fail_load = False
        self.fail_encode = False
        self.hold_load = False
        self.loading = threading.Event()
        self.release_load = threading.Event()
        self.wrong_size = 0
        self.loads: dict[str, int] = {}
        # When set, encode waits for the gate: a test holds the slots busy and opens the gate when it is done.
        self.gate = threading.Event()
        self.gate.set()
        self.started = threading.Semaphore(0)
        self.backends: list[FakeBackend] = []

    def factory(self, spec: ModelSpec, settings: Settings) -> FakeBackend:
        backend = FakeBackend(spec, settings, self)
        self.backends.append(backend)
        return backend


@pytest.fixture
def behaviour() -> Behaviour:
    return Behaviour()


@pytest.fixture
def settings() -> Settings:
    models = (
        ModelSpec("alpha", "org/alpha", 4, "org/alpha@1", prefix_style="e5", aliases=("alpha-passage", "alpha-query")),
        ModelSpec("beta", "org/beta", 6, "org/beta@1"),
        ModelSpec("gamma", "org/gamma", 8, "org/gamma@1"),
    )
    return Settings(default_model="alpha", models=models, max_loaded_models=2, health_cache_seconds=30.0)
