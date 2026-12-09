"""The model backends: what turns text into vectors. The registry only knows this small interface."""

from __future__ import annotations

from collections.abc import Callable, Sequence
from typing import Protocol

from .config import ModelSpec, Settings


class EmbeddingBackend(Protocol):
    """One loaded model."""

    def load(self) -> None: ...

    def encode(self, texts: Sequence[str], normalize: bool) -> list[list[float]]: ...

    def token_count(self, texts: Sequence[str]) -> int: ...

    def close(self) -> None: ...


BackendFactory = Callable[[ModelSpec, Settings], EmbeddingBackend]


class SentenceTransformerBackend:
    """The production backend. The heavy libraries are imported when a model loads, never at import time."""

    def __init__(self, spec: ModelSpec, settings: Settings) -> None:
        self._spec = spec
        self._settings = settings
        self._model = None

    def load(self) -> None:
        import torch
        from sentence_transformers import SentenceTransformer

        torch.set_num_threads(self._settings.torch_threads)
        self._model = SentenceTransformer(self._spec.hf_id, cache_folder=self._settings.hf_home)

    def encode(self, texts: Sequence[str], normalize: bool) -> list[list[float]]:
        if self._model is None:
            raise RuntimeError("the model is not loaded")
        vectors = self._model.encode(list(texts), normalize_embeddings=normalize, convert_to_numpy=True)
        return [vector.tolist() for vector in vectors]

    def token_count(self, texts: Sequence[str]) -> int:
        """The tokens the model reads for these texts (special tokens included), by its own tokenizer."""
        if self._model is None:
            raise RuntimeError("the model is not loaded")
        encoded = self._model.tokenizer(list(texts), add_special_tokens=True, truncation=False)
        return sum(len(ids) for ids in encoded["input_ids"])

    def close(self) -> None:
        self._model = None


def sentence_transformer_factory(spec: ModelSpec, settings: Settings) -> EmbeddingBackend:
    return SentenceTransformerBackend(spec, settings)
