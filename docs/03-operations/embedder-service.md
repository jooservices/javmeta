# Shared embedding service

One hardened embedding service for all projects on vm-tools (192.168.10.19), instead of an embedder on every node. The code is the `embedder_service` package in `embedder/`; the older `embedder/app.py` stays until the nodes move to the shared service.

## Endpoints

| Endpoint | Meaning |
|---|---|
| `GET /health` | 200 `ready` only when the default model is loaded and has just embedded a probe text; 503 `not_ready` with the reason before that, when the model fails, or when it returns a vector of the wrong size. The result is cached for `EMBEDDER_HEALTH_CACHE_SECONDS` (30). |
| `GET /v1/models` | The configured models: `id`, `dimensions`, `model_version`, `loaded`, `default`, `aliases`. A model that is not loaded still reports its dimensions. |
| `GET /v1/limits` | `max_text_chars`, `max_batch_size`, `max_batch_chars`, `default_model`. |
| `GET /metrics` | Prometheus: `embedder_ready`, `embedder_model_loaded{model}`, `embedder_model_load_seconds{model}`, `embedder_info{version}`. |

`POST /v1/embeddings` (size limits, queues, 413/429/503) and the per-project API keys come with their own changes.

## Models and settings

The default model is `multilingual-e5-small` (`intfloat/multilingual-e5-small`, 384 dimensions); `javmeta-passage` and `javmeta-query` are aliases of it, so current clients keep working. Models load lazily on the first request; the default model loads in the background at start, so the port answers at once. At most `EMBEDDER_MAX_LOADED_MODELS` (2) stay in memory; the least recently used one leaves first.

Settings are environment variables of the unit (initial values; the owner changes them in the unit file): `EMBEDDER_HOST`, `EMBEDDER_PORT` (8000), `EMBEDDER_DEFAULT_MODEL`, `EMBEDDER_MODELS` (a JSON list of `{name, hf_id, dimensions, version, prefix_style, aliases}`), `EMBEDDER_MAX_LOADED_MODELS`, `EMBEDDER_TORCH_THREADS`, `EMBEDDER_MAX_TEXT_CHARS` (4000), `EMBEDDER_MAX_BATCH_SIZE` (64), `EMBEDDER_MAX_BATCH_CHARS` (64000), `EMBEDDER_HEALTH_CACHE_SECONDS`, `HF_HOME` (`/var/lib/embedder/hf`). An invalid value stops the service from starting.

## The unit

`deploy/vmtools/embedder.service` (installed by `deploy/vmtools.sh --with-embedder`, see `deploy/production/README.md`): user `embedder`, code in `/opt/embedder/app` (owned by root, read-only for the service), virtual environment in `/opt/embedder/venv` (CPU PyTorch), model cache in `/var/lib/embedder/hf`, port 8000. Limits: `CPUQuota=600%`, `MemoryHigh=9G`, `MemoryMax=10G`, `TasksMax=256`, `Nice=10`. Restart on failure after 2 s, growing to 60 s, and no more than ten starts in ten minutes. Hardening: no new privileges, `ProtectSystem=strict` with only the state directory writable, private `/tmp` and devices, no capabilities, only IP and Unix sockets, the `@system-service` system calls.

The unit was checked with `systemd-analyze verify` and in a disposable namespace; it has not been started on vm-tools.

## Tests

`embedder/tests` run without model weights (a fake backend); CI runs them with 100 percent line and branch coverage (`.github/workflows/embedder-tests.yml`). Locally: `python3 -m venv .venv && .venv/bin/pip install -r embedder/requirements-test.txt && cd embedder && ../.venv/bin/python -m pytest --cov=embedder_service --cov-branch`.
