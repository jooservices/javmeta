"""Prometheus metrics of the service."""

from __future__ import annotations

import time

from fastapi.responses import JSONResponse
from prometheus_client import CollectorRegistry, Counter, Gauge, Histogram, generate_latest

from . import __version__
from .admission import Admission
from .health import HealthMonitor
from .registry import ModelRegistry


class Metrics:
    def __init__(self, registry: ModelRegistry, health: HealthMonitor, admission: Admission) -> None:
        self._registry = registry
        self._health = health
        self._admission = admission
        self.collector = CollectorRegistry()
        self._info = Gauge("embedder_info", "Version of the service (the value is always 1).", ["version"], registry=self.collector)
        self._ready = Gauge("embedder_ready", "1 when the default model is loaded and works.", registry=self.collector)
        self._loaded = Gauge("embedder_model_loaded", "1 when the model is in memory.", ["model"], registry=self.collector)
        self._load_seconds = Gauge("embedder_model_load_seconds", "How long the model took to load.", ["model"], registry=self.collector)
        self._running = Gauge("embedder_requests_running", "Requests encoding now.", registry=self.collector)
        self._waiting = Gauge("embedder_requests_waiting", "Requests waiting for a place, by priority.", ["priority"], registry=self.collector)
        self._requests = Counter("embedder_embeddings_requests", "Embeddings requests answered, by HTTP status.", ["status"], registry=self.collector)
        self._rejected = Counter("embedder_embeddings_rejected", "Requests refused because the service was busy, by reason.", ["reason"], registry=self.collector)
        self._seconds = Histogram("embedder_embeddings_seconds", "Time to answer an embeddings request, queue included.", registry=self.collector)
        self._info.labels(version=__version__).set(1)

    def answered(self, response: JSONResponse, started: float) -> JSONResponse:
        """Count a finished embeddings request and hand its response back."""
        self._requests.labels(status=str(response.status_code)).inc()
        self._seconds.observe(time.monotonic() - started)
        return response

    def rejected(self, reason: str) -> None:
        self._rejected.labels(reason=reason).inc()

    def render(self) -> bytes:
        readiness = self._health.current()
        self._ready.set(1 if readiness.ready else 0)
        for status in self._registry.status():
            self._loaded.labels(model=status.name).set(1 if status.loaded else 0)
            if status.load_seconds is not None:
                self._load_seconds.labels(model=status.name).set(status.load_seconds)
        snapshot = self._admission.snapshot()
        self._running.set(snapshot.running)
        for priority, waiting in snapshot.waiting.items():
            self._waiting.labels(priority=priority).set(waiting)
        return generate_latest(self.collector)
