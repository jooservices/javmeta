"""Prometheus metrics of the service."""

from __future__ import annotations

from prometheus_client import CollectorRegistry, Gauge, generate_latest

from . import __version__
from .health import HealthMonitor
from .registry import ModelRegistry


class Metrics:
    def __init__(self, registry: ModelRegistry, health: HealthMonitor) -> None:
        self._registry = registry
        self._health = health
        self.collector = CollectorRegistry()
        self._info = Gauge("embedder_info", "Version of the service (the value is always 1).", ["version"], registry=self.collector)
        self._ready = Gauge("embedder_ready", "1 when the default model is loaded and works.", registry=self.collector)
        self._loaded = Gauge("embedder_model_loaded", "1 when the model is in memory.", ["model"], registry=self.collector)
        self._load_seconds = Gauge("embedder_model_load_seconds", "How long the model took to load.", ["model"], registry=self.collector)
        self._info.labels(version=__version__).set(1)

    def render(self) -> bytes:
        readiness = self._health.current()
        self._ready.set(1 if readiness.ready else 0)
        for status in self._registry.status():
            self._loaded.labels(model=status.name).set(1 if status.loaded else 0)
            if status.load_seconds is not None:
                self._load_seconds.labels(model=status.name).set(status.load_seconds)
        return generate_latest(self.collector)
