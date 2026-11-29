"""The HTTP surface of the service: embeddings, health, models, metrics and limits."""

from __future__ import annotations

import threading
import time
from collections.abc import AsyncIterator
from contextlib import asynccontextmanager

from fastapi import FastAPI, Request, Response
from fastapi.exceptions import RequestValidationError
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse

from . import __version__
from .admission import PRIORITIES, Admission, Rejected
from .backend import BackendFactory, sentence_transformer_factory
from .config import Settings, load_settings
from .disconnect import ClientGone, acquire_unless_gone
from .embeddings import EmbeddingRequest, check_limits, prefix_for
from .health import HealthMonitor
from .metrics import Metrics
from .registry import ModelRegistry, UnknownModel

ANONYMOUS = "anonymous"


def error(status: int, kind: str, message: str, headers: dict[str, str] | None = None, **extra: object) -> JSONResponse:
    return JSONResponse({"error": {"type": kind, "message": message, **extra}}, status_code=status, headers=headers)


def create_app(
    settings: Settings | None = None,
    backend_factory: BackendFactory = sentence_transformer_factory,
    warm_up: bool = True,
) -> FastAPI:
    settings = settings or load_settings()
    registry = ModelRegistry(settings, backend_factory)
    health = HealthMonitor(settings, registry)
    admission = Admission(settings.max_concurrent, settings.max_queue, settings.max_queue_per_tenant, settings.max_wait_seconds)
    metrics = Metrics(registry, health, admission)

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
    app.state.admission = admission

    def tenant_of(_: Request) -> str:
        """Who is asking. Every request is the same tenant until API keys name the project."""
        return ANONYMOUS

    @app.exception_handler(RequestValidationError)
    async def invalid_request(_: Request, exception: RequestValidationError) -> JSONResponse:
        """A body that does not fit the contract answers 422 in the documented envelope and is counted like any answer."""
        first = exception.errors()[0] if exception.errors() else {}
        where = ".".join(str(part) for part in first.get("loc", ()) if part != "body")
        return metrics.answered(error(422, "invalid_request", f"{where or 'the request'}: {first.get('msg', 'is not valid')}"), time.monotonic())

    @app.post("/v1/embeddings")
    async def create_embeddings(body: EmbeddingRequest, request: Request) -> Response:
        started = time.monotonic()
        priority = request.headers.get("x-embedder-priority", "bulk")
        if priority not in PRIORITIES:
            return metrics.answered(error(400, "invalid_request", f"X-Embedder-Priority must be one of {', '.join(PRIORITIES)}"), started)
        try:
            spec = registry.resolve(body.model)
        except UnknownModel:
            return metrics.answered(error(404, "model_not_found", f"the model {body.model!r} does not exist"), started)
        prefix = prefix_for(spec, body.model, body.prefix_mode)
        if prefix is None:
            return metrics.answered(error(400, "invalid_request", "prefix_mode must be query, passage or none"), started)
        texts = [body.input] if isinstance(body.input, str) else list(body.input)
        if not texts or any(not text.strip() for text in texts):
            return metrics.answered(error(400, "invalid_request", "input must hold at least one text and no text may be empty"), started)
        violation = check_limits(texts, settings)
        if violation is not None:
            return metrics.answered(error(413, "payload_too_large", violation.message, reason=violation.reason, index=violation.index), started)
        try:
            permit = await acquire_unless_gone(admission, request, tenant_of(request), priority)
        except ClientGone:
            return metrics.answered(error(499, "client_closed_request", "the caller closed the connection"), started)
        except Rejected as refusal:
            metrics.rejected(refusal.reason)
            return metrics.answered(
                error(refusal.status, "overloaded", f"the service is busy ({refusal.reason})", {"Retry-After": str(refusal.retry_after)}, reason=refusal.reason),
                started,
            )
        prefixed = [prefix + text for text in texts]

        def embed() -> tuple[list[list[float]], int]:
            # One lease for both calls: another request loading a model cannot close this one in between.
            with registry.lease(spec.name) as backend:
                return backend.encode(prefixed, body.normalize), backend.token_count(prefixed)

        try:
            vectors, tokens = await run_in_threadpool(embed)
        except Exception:  # noqa: BLE001 - a model that fails is a refusal to serve, not a crash of the service
            return metrics.answered(error(503, "model_unavailable", "the model could not embed the texts", {"Retry-After": "5"}), started)
        finally:
            admission.release(permit)
        payload = {
            "object": "list",
            "data": [{"object": "embedding", "index": index, "embedding": vector} for index, vector in enumerate(vectors)],
            "model": spec.name,
            "dimensions": spec.dimensions,
            "model_version": spec.version,
            "usage": {"prompt_tokens": tokens, "total_tokens": tokens},
        }
        return metrics.answered(JSONResponse(payload), started)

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
        snapshot = admission.snapshot()
        return {
            "max_text_chars": settings.max_text_chars,
            "max_batch_size": settings.max_batch_size,
            "max_batch_chars": settings.max_batch_chars,
            "default_model": settings.default_model,
            "max_concurrent": settings.max_concurrent,
            "max_queue": settings.max_queue,
            "max_queue_per_tenant": settings.max_queue_per_tenant,
            "max_wait_seconds": settings.max_wait_seconds,
            "running": snapshot.running,
            "waiting": snapshot.waiting,
        }

    @app.get("/metrics")
    def get_metrics() -> Response:
        return Response(content=metrics.render(), media_type="text/plain; version=0.0.4; charset=utf-8")

    return app
