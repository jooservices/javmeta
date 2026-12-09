"""Lazy loading of the models with a limit on how many stay in memory (least recently used leaves first)."""

from __future__ import annotations

import threading
import time
from collections import Counter, OrderedDict
from collections.abc import Iterator
from contextlib import contextmanager
from dataclasses import dataclass

from .backend import BackendFactory, EmbeddingBackend
from .config import ModelSpec, Settings


class UnknownModel(KeyError):
    """The name is neither a model nor an alias."""


@dataclass(frozen=True)
class ModelStatus:
    name: str
    dimensions: int
    version: str
    loaded: bool
    load_seconds: float | None


class ModelRegistry:
    def __init__(self, settings: Settings, factory: BackendFactory) -> None:
        self._settings = settings
        self._factory = factory
        self._lock = threading.RLock()
        self._loaded: OrderedDict[str, EmbeddingBackend] = OrderedDict()
        self._load_seconds: dict[str, float] = {}
        # Backends in use by a request are not closed under it: an evicted one closes when its last request is done.
        self._leases: Counter[int] = Counter()
        self._evicted: dict[int, EmbeddingBackend] = {}

    def resolve(self, name: str) -> ModelSpec:
        spec = self._settings.model(name)
        if spec is None:
            raise UnknownModel(name)
        return spec

    def get(self, name: str) -> EmbeddingBackend:
        """The loaded backend of a model, loading it first when needed. One load at a time, whoever asks."""
        spec = self.resolve(name)
        with self._lock:
            backend = self._loaded.get(spec.name)
            if backend is not None:
                self._loaded.move_to_end(spec.name)
                return backend
            started = time.monotonic()
            backend = self._factory(spec, self._settings)
            backend.load()
            self._load_seconds[spec.name] = time.monotonic() - started
            self._loaded[spec.name] = backend
            while len(self._loaded) > self._settings.max_loaded_models:
                evicted_name, evicted = self._loaded.popitem(last=False)
                self._load_seconds.pop(evicted_name, None)
                if self._leases[id(evicted)] > 0:
                    self._evicted[id(evicted)] = evicted
                else:
                    evicted.close()
            return backend

    @contextmanager
    def lease(self, name: str) -> Iterator[EmbeddingBackend]:
        """The backend of a model for the length of one request: it cannot be closed under the caller."""
        with self._lock:
            backend = self.get(name)
            self._leases[id(backend)] += 1
        try:
            yield backend
        finally:
            with self._lock:
                self._leases[id(backend)] -= 1
                if self._leases[id(backend)] <= 0:
                    del self._leases[id(backend)]
                    evicted = self._evicted.pop(id(backend), None)
                    if evicted is not None:
                        evicted.close()

    def status(self) -> list[ModelStatus]:
        with self._lock:
            return [
                ModelStatus(
                    name=spec.name,
                    dimensions=spec.dimensions,
                    version=spec.version,
                    loaded=spec.name in self._loaded,
                    load_seconds=self._load_seconds.get(spec.name),
                )
                for spec in self._settings.models
            ]

    def close(self) -> None:
        with self._lock:
            for backend in self._loaded.values():
                backend.close()
            self._loaded.clear()
