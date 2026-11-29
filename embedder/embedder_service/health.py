"""Readiness: the service is ready only when its default model is loaded and has just embedded a probe text."""

from __future__ import annotations

import threading
import time
from dataclasses import dataclass

from .config import Settings
from .registry import ModelRegistry


@dataclass(frozen=True)
class Readiness:
    ready: bool
    reason: str
    checked_at: float | None


class HealthMonitor:
    def __init__(self, settings: Settings, registry: ModelRegistry) -> None:
        self._settings = settings
        self._registry = registry
        self._lock = threading.Lock()
        self._result = Readiness(False, "the default model is loading", None)

    def check(self) -> Readiness:
        """Load the default model if needed and embed the probe text; the result is what /health reports."""
        try:
            backend = self._registry.get(self._settings.default_model)
            vectors = backend.encode([self._settings.health_probe_text], True)
            spec = self._registry.resolve(self._settings.default_model)
            if len(vectors) != 1 or len(vectors[0]) != spec.dimensions:
                result = Readiness(False, "the default model returned an unexpected vector", time.time())
            else:
                result = Readiness(True, "the default model works", time.time())
        except Exception as error:  # noqa: BLE001 - whatever the model does wrong makes the service not ready
            result = Readiness(False, f"the default model failed: {type(error).__name__}", time.time())
        with self._lock:
            self._result = result
        return result

    def current(self) -> Readiness:
        """The last result, checked again when it is older than the cache time (never before the first check ended)."""
        with self._lock:
            result = self._result
        if result.checked_at is None:
            return result
        if time.time() - result.checked_at > self._settings.health_cache_seconds:
            return self.check()
        return result
