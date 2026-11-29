"""The HTTP surface of the service: health, models, metrics and limits. The embeddings endpoint comes with its own change."""

from __future__ import annotations

import threading
from collections.abc import AsyncIterator
from contextlib import asynccontextmanager

from fastapi import FastAPI, Response
from fastapi.responses import JSONResponse

from . import __version__
from .backend import BackendFactory, sentence_transformer_factory
from .config import Settings, load_settings
from .health import HealthMonitor
from .metrics import Metrics
from .registry import ModelRegistry


def create_app(
    settings: Settings | None = None,
    backend_factory: BackendFactory = sentence_transformer_factory,
    warm_up: bool = True,
) -> FastAPI:
    settings = settings or load_settings()
    registry = ModelRegistry(settings, backend_factory)
    health = HealthMonitor(settings, registry)
    metrics = Metrics(registry, health)

    @asynccontextmanager
    async def lifespan(_: FastAPI) -> AsyncIterator[None]:
        if warm_up:
            # The default model loads in the background: the port answers at once and /health says "not ready" until it works.
            threading.Thread(target=health.check, name="warm-up", daemon=True).start()
        yield
        registry.close()

    app = FastAPI(title="XCrawler embedding service", version=__version__, lifespan=lifespan)
    app.state.settings = settings
    app.state.registry = registry
    app.state.health = health

    @app.get("/health")
    def get_health() -> JSONResponse:
        readiness = health.current()
        body = {"status": "ready" if readiness.ready else "not_ready", "reason": readiness.reason, "default_model": settings.default_model, "version": __version__}
        return JSONResponse(body, status_code=200 if readiness.ready else 503)

    @app.get("/v1/models")
    def list_models() -> dict[str, object]:
        return {
            "object": "list",
            "data": [
                {
                    "id": status.name,
                    "object": "model",
                    "owned_by": "jooservices",
                    "dimensions": status.dimensions,
                    "model_version": status.version,
                    "loaded": status.loaded,
                    "default": status.name == (settings.model(settings.default_model) or status).name,
                    "aliases": list(settings.model(status.name).aliases if settings.model(status.name) else ()),
                }
                for status in registry.status()
            ],
        }

    @app.get("/v1/limits")
    def get_limits() -> dict[str, object]:
        return {
            "max_text_chars": settings.max_text_chars,
            "max_batch_size": settings.max_batch_size,
            "max_batch_chars": settings.max_batch_chars,
            "default_model": settings.default_model,
        }

    @app.get("/metrics")
    def get_metrics() -> Response:
        return Response(content=metrics.render(), media_type="text/plain; version=0.0.4; charset=utf-8")

    return app
