import runpy
import sys
import types

import pytest

from embedder_service.backend import SentenceTransformerBackend, sentence_transformer_factory
from embedder_service.config import ModelSpec, Settings


class FakeVector:
    def __init__(self, values):
        self._values = values

    def tolist(self):
        return list(self._values)


class FakeSentenceTransformer:
    created: list[tuple[str, str]] = []

    def __init__(self, hf_id, cache_folder):
        FakeSentenceTransformer.created.append((hf_id, cache_folder))

    @staticmethod
    def tokenizer(texts, add_special_tokens, truncation):
        assert add_special_tokens is True and truncation is False
        return {"input_ids": [list(range(len(text.split()) + 2)) for text in texts]}

    def encode(self, texts, normalize_embeddings, convert_to_numpy):
        assert normalize_embeddings is True and convert_to_numpy is True
        return [FakeVector([float(len(text)), 0.5]) for text in texts]


@pytest.fixture
def fake_libraries(monkeypatch):
    threads = []
    torch = types.ModuleType("torch")
    torch.set_num_threads = threads.append
    transformers = types.ModuleType("sentence_transformers")
    transformers.SentenceTransformer = FakeSentenceTransformer
    monkeypatch.setitem(sys.modules, "torch", torch)
    monkeypatch.setitem(sys.modules, "sentence_transformers", transformers)
    FakeSentenceTransformer.created.clear()
    return threads


def test_the_backend_loads_the_model_into_the_cache_directory_with_the_configured_threads(fake_libraries):
    spec = ModelSpec("alpha", "org/alpha", 2, "v1")
    backend = sentence_transformer_factory(spec, Settings(hf_home="/var/lib/embedder/hf", torch_threads=3))

    backend.load()

    assert FakeSentenceTransformer.created == [("org/alpha", "/var/lib/embedder/hf")]
    assert fake_libraries == [3]
    assert backend.encode(["ab", "abc"], True) == [[2.0, 0.5], [3.0, 0.5]]


def test_tokens_are_counted_by_the_tokenizer_of_the_model_with_its_special_tokens(fake_libraries):
    backend = SentenceTransformerBackend(ModelSpec("alpha", "org/alpha", 2, "v1"), Settings())
    backend.load()

    assert backend.token_count(["one two", "three"]) == (2 + 2) + (1 + 2)


def test_a_backend_that_is_not_loaded_cannot_encode_or_count(fake_libraries):
    backend = SentenceTransformerBackend(ModelSpec("alpha", "org/alpha", 2, "v1"), Settings())

    with pytest.raises(RuntimeError, match="not loaded"):
        backend.encode(["x"], True)
    with pytest.raises(RuntimeError, match="not loaded"):
        backend.token_count(["x"])


def test_closing_a_backend_drops_the_model(fake_libraries):
    backend = SentenceTransformerBackend(ModelSpec("alpha", "org/alpha", 2, "v1"), Settings())
    backend.load()

    backend.close()

    with pytest.raises(RuntimeError):
        backend.encode(["x"], True)


def test_the_entry_point_serves_the_app_with_the_configured_host_and_port(monkeypatch):
    calls = []
    fake_uvicorn = types.ModuleType("uvicorn")
    fake_uvicorn.run = lambda app, **options: calls.append((app, options))
    monkeypatch.setitem(sys.modules, "uvicorn", fake_uvicorn)
    monkeypatch.setenv("EMBEDDER_PORT", "9123")
    monkeypatch.setenv("EMBEDDER_HOST", "127.0.0.1")
    sys.modules.pop("embedder_service.main", None)

    runpy.run_module("embedder_service.main", run_name="__main__")

    assert len(calls) == 1
    assert calls[0][1] == {"host": "127.0.0.1", "port": 9123, "log_level": "info", "access_log": False}


def test_importing_the_entry_point_builds_the_app_and_serves_nothing(monkeypatch):
    import importlib

    calls = []
    fake_uvicorn = types.ModuleType("uvicorn")
    fake_uvicorn.run = lambda app, **options: calls.append(app)
    monkeypatch.setitem(sys.modules, "uvicorn", fake_uvicorn)
    sys.modules.pop("embedder_service.main", None)

    module = importlib.import_module("embedder_service.main")

    assert calls == [] and module.app.title == "XCrawler embedding service"
