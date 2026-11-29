"""Settings of the service, read from the environment (initial values only: the owner changes them in the unit file)."""

from __future__ import annotations

import json
import os
from collections.abc import Mapping
from dataclasses import dataclass, field


class ConfigError(ValueError):
    """A setting is missing or invalid; the service refuses to start with it."""


@dataclass(frozen=True)
class ModelSpec:
    """One model the service can serve. Its dimensions are declared so /v1/models answers without loading it."""

    name: str
    hf_id: str
    dimensions: int
    version: str
    # `e5` adds "query: " or "passage: " in front of a text; `none` sends it as it is.
    prefix_style: str = "none"
    aliases: tuple[str, ...] = ()


DEFAULT_MODELS: tuple[ModelSpec, ...] = (
    ModelSpec(
        name="multilingual-e5-small",
        hf_id="intfloat/multilingual-e5-small",
        dimensions=384,
        version="intfloat/multilingual-e5-small",
        prefix_style="e5",
        aliases=("javmeta-passage", "javmeta-query"),
    ),
)


@dataclass(frozen=True)
class Settings:
    host: str = "0.0.0.0"
    port: int = 8000
    default_model: str = "multilingual-e5-small"
    models: tuple[ModelSpec, ...] = DEFAULT_MODELS
    max_loaded_models: int = 2
    hf_home: str = "/var/lib/embedder/hf"
    torch_threads: int = 6
    # The limits of one request; the embeddings endpoint enforces them and /v1/limits reports them.
    max_text_chars: int = 4000
    max_batch_size: int = 64
    max_batch_chars: int = 64000
    # Admission control: how many requests encode at once, how many may wait (in all and per tenant), and for how long.
    max_concurrent: int = 2
    max_queue: int = 64
    max_queue_per_tenant: int = 16
    max_wait_seconds: float = 30.0
    health_probe_text: str = "health probe"
    health_cache_seconds: float = 30.0
    extra: Mapping[str, str] = field(default_factory=dict)

    def model(self, name: str) -> ModelSpec | None:
        """The model a name refers to, directly or through one of its aliases."""
        for spec in self.models:
            if name == spec.name or name in spec.aliases:
                return spec
        return None


def _integer(env: Mapping[str, str], key: str, default: int, minimum: int, maximum: int) -> int:
    raw = env.get(key)
    if raw is None or raw == "":
        return default
    if not raw.isdigit() or not minimum <= int(raw) <= maximum:
        raise ConfigError(f"{key} must be a whole number from {minimum} to {maximum}")
    return int(raw)


def _models(raw: str) -> tuple[ModelSpec, ...]:
    try:
        decoded = json.loads(raw)
    except json.JSONDecodeError as error:
        raise ConfigError(f"EMBEDDER_MODELS is not valid JSON: {error.msg}") from error
    if not isinstance(decoded, list) or not decoded:
        raise ConfigError("EMBEDDER_MODELS must be a non-empty JSON list")
    specs: list[ModelSpec] = []
    for item in decoded:
        if not isinstance(item, dict):
            raise ConfigError("every entry of EMBEDDER_MODELS must be an object")
        aliases = item.get("aliases", [])
        if not isinstance(aliases, list) or not all(isinstance(alias, str) for alias in aliases):
            raise ConfigError("aliases must be a JSON list of strings")
        dimensions = item.get("dimensions")
        if isinstance(dimensions, bool) or not isinstance(dimensions, int):
            raise ConfigError("dimensions must be a whole number")
        try:
            specs.append(
                ModelSpec(
                    name=str(item["name"]),
                    hf_id=str(item["hf_id"]),
                    dimensions=dimensions,
                    version=str(item.get("version", item["hf_id"])),
                    prefix_style=str(item.get("prefix_style", "none")),
                    aliases=tuple(aliases),
                )
            )
        except KeyError as error:
            raise ConfigError(f"an entry of EMBEDDER_MODELS needs name, hf_id and dimensions: {error}") from error
    names = [name for spec in specs for name in (spec.name, *spec.aliases)]
    if len(names) != len(set(names)):
        raise ConfigError("model names and aliases must be unique")
    if any(spec.prefix_style not in ("e5", "none") for spec in specs):
        raise ConfigError("prefix_style must be e5 or none")
    if any(spec.dimensions < 1 for spec in specs):
        raise ConfigError("dimensions must be positive")
    return tuple(specs)


def load_settings(env: Mapping[str, str] | None = None) -> Settings:
    env = os.environ if env is None else env
    models = _models(env["EMBEDDER_MODELS"]) if env.get("EMBEDDER_MODELS") else DEFAULT_MODELS
    base = Settings()
    default_model = env.get("EMBEDDER_DEFAULT_MODEL", base.default_model)
    settings = Settings(
        host=env.get("EMBEDDER_HOST", base.host),
        port=_integer(env, "EMBEDDER_PORT", base.port, 1, 65535),
        default_model=default_model,
        models=models,
        max_loaded_models=_integer(env, "EMBEDDER_MAX_LOADED_MODELS", base.max_loaded_models, 1, 16),
        hf_home=env.get("HF_HOME", base.hf_home),
        torch_threads=_integer(env, "EMBEDDER_TORCH_THREADS", base.torch_threads, 1, 128),
        max_text_chars=_integer(env, "EMBEDDER_MAX_TEXT_CHARS", base.max_text_chars, 1, 1_000_000),
        max_batch_size=_integer(env, "EMBEDDER_MAX_BATCH_SIZE", base.max_batch_size, 1, 4096),
        max_batch_chars=_integer(env, "EMBEDDER_MAX_BATCH_CHARS", base.max_batch_chars, 1, 100_000_000),
        max_concurrent=_integer(env, "EMBEDDER_MAX_CONCURRENT", base.max_concurrent, 1, 64),
        max_queue=_integer(env, "EMBEDDER_MAX_QUEUE", base.max_queue, 0, 100_000),
        max_queue_per_tenant=_integer(env, "EMBEDDER_MAX_QUEUE_PER_TENANT", base.max_queue_per_tenant, 0, 100_000),
        max_wait_seconds=float(_integer(env, "EMBEDDER_MAX_WAIT_SECONDS", int(base.max_wait_seconds), 1, 3600)),
        health_cache_seconds=float(_integer(env, "EMBEDDER_HEALTH_CACHE_SECONDS", int(base.health_cache_seconds), 0, 3600)),
    )
    if settings.model(default_model) is None:
        raise ConfigError(f"EMBEDDER_DEFAULT_MODEL {default_model!r} is not one of the configured models")
    return settings
