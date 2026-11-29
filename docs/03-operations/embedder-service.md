# Shared embedding service

One hardened embedding service for all projects on vm-tools (192.168.10.19), instead of an embedder on every node. The code is the `embedder_service` package in `embedder/`; the older `embedder/app.py` stays until the nodes move to the shared service.

## Endpoints

| Endpoint | Meaning |
|---|---|
| `GET /health` | 200 `ready` only when the default model is loaded and has just embedded a probe text; 503 `not_ready` with the reason before that, when the model fails, or when it returns a vector of the wrong size. The result is cached for `EMBEDDER_HEALTH_CACHE_SECONDS` (30). |
| `GET /v1/models` | The configured models: `id`, `dimensions`, `model_version`, `loaded`, `default`, `aliases`. A model that is not loaded still reports its dimensions. |
| `GET /v1/limits` | The limits (`max_text_chars`, `max_batch_size`, `max_batch_chars`, the admission limits), `default_model`, and `running` and `waiting` now. |
| `GET /metrics` | Prometheus: `embedder_ready`, `embedder_model_loaded{model}`, `embedder_model_load_seconds{model}`, `embedder_info{version}` and the request metrics below. |

`POST /v1/embeddings` is described below. The per-project API keys come with their own change.

## `POST /v1/embeddings`

OpenAI-compatible. Request: `model` (a model name or alias), `input` (a text or a list of texts), optional `prefix_mode` (`query`, `passage` or `none`; the e5 model adds `query: ` or `passage: ` in front of each text, `passage` by default, and the alias `javmeta-query` means `query`; other models ignore it) and `normalize` (default true). Optional header `X-Embedder-Priority: interactive|bulk` (default `bulk`).

Response: `object`, `data` (`index` and `embedding`, in the order of the input), `model`, `dimensions`, `model_version` and `usage` (`prompt_tokens` and `total_tokens`, counted by the model's own tokenizer with its special tokens).

| Status | When |
|---|---|
| 200 | the texts were embedded |
| 400 | an empty input or an empty text, an unknown `prefix_mode` or priority |
| 404 | the model does not exist |
| 413 | a text longer than `max_text_chars`, more than `max_batch_size` texts, or more than `max_batch_chars` characters in all; the body names the `reason` and the `index` of the text. An oversized request never reaches the model: this is what stops the memory growth the old embedder had with unbounded `description` and `bio_text` fields |
| 422 | a body that breaks the contract (a missing `model`, an `input` that is not a text or a list of texts), in the same `{"error": ...}` envelope |
| 499 | the caller closed the connection while it waited or just as its place was granted; nothing is embedded |
| 429 | the caller already has `max_queue_per_tenant` requests waiting |
| 503 | the queue (`max_queue`) is full, the request waited longer than `max_wait_seconds`, or the model failed |

Every 429 and 503 carries `Retry-After` (seconds): about the typical service time times the work in front, shared by the slots, between 1 and 60 (5 when the model failed). Errors are `{"error": {"type", "message", ...}}`.

## Admission control

At most `max_concurrent` requests encode at once (`EMBEDDER_MAX_CONCURRENT`, default 2); the others wait in bounded queues instead of hanging. When a place frees up, the oldest waiting **interactive** request goes first, then bulk ones; among the waiting requests of one priority the tenant with the fewest requests running goes first (fair share). A request that waits longer than `EMBEDDER_MAX_WAIT_SECONDS` (30) leaves the queue, and so does one whose caller disconnects (checked every 0.25 s while it waits and once more when its place is granted). A model that is in use by a request is not closed when another model evicts it: it closes when its last request ends. Until API keys exist every caller is one tenant (`anonymous`), so the per-tenant queue acts as a second global limit. `GET /v1/limits` reports the limits and what runs and waits now; `/metrics` adds `embedder_embeddings_requests_total{status}`, `embedder_embeddings_rejected_total{reason}`, `embedder_embeddings_seconds`, `embedder_requests_running` and `embedder_requests_waiting{priority}`.

## Models and settings

The default model is `multilingual-e5-small` (`intfloat/multilingual-e5-small`, 384 dimensions); `javmeta-passage` and `javmeta-query` are aliases of it, so current clients keep working. Models load lazily on the first request; the default model loads in the background at start, so the port answers at once. At most `EMBEDDER_MAX_LOADED_MODELS` (2) stay in memory; the least recently used one leaves first.

Settings are environment variables of the unit (initial values; the owner changes them in the unit file): `EMBEDDER_HOST`, `EMBEDDER_PORT` (8000), `EMBEDDER_DEFAULT_MODEL`, `EMBEDDER_MODELS` (a JSON list of `{name, hf_id, dimensions, version, prefix_style, aliases}`), `EMBEDDER_MAX_LOADED_MODELS`, `EMBEDDER_TORCH_THREADS`, `EMBEDDER_MAX_TEXT_CHARS` (4000), `EMBEDDER_MAX_BATCH_SIZE` (64), `EMBEDDER_MAX_BATCH_CHARS` (64000), `EMBEDDER_MAX_CONCURRENT` (2), `EMBEDDER_MAX_QUEUE` (64), `EMBEDDER_MAX_QUEUE_PER_TENANT` (16), `EMBEDDER_MAX_WAIT_SECONDS` (30), `EMBEDDER_HEALTH_CACHE_SECONDS`, `HF_HOME` (`/var/lib/embedder/hf`). An invalid value stops the service from starting.

## The unit

`deploy/vmtools/embedder.service` (installed by `deploy/vmtools.sh --with-embedder`, see `deploy/production/README.md`): user `embedder`, code in `/opt/embedder/app` (owned by root, read-only for the service), virtual environment in `/opt/embedder/venv` (CPU PyTorch), model cache in `/var/lib/embedder/hf`, port 8000. Limits: `CPUQuota=600%`, `MemoryHigh=9G`, `MemoryMax=10G`, `TasksMax=256`, `Nice=10`. Restart on failure after 2 s, growing to 60 s, and no more than ten starts in ten minutes. Hardening: no new privileges, `ProtectSystem=strict` with only the state directory writable, private `/tmp` and devices, no capabilities, only IP and Unix sockets, the `@system-service` system calls.

The unit was checked with `systemd-analyze verify` and in a disposable namespace; it has not been started on vm-tools.

## Tests

`embedder/tests` run without model weights (a fake backend); CI runs them with 100 percent line and branch coverage (`.github/workflows/embedder-tests.yml`). Locally: `python3 -m venv .venv && .venv/bin/pip install -r embedder/requirements-test.txt && cd embedder && ../.venv/bin/python -m pytest --cov=embedder_service --cov-branch`.
