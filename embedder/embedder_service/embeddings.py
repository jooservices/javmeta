"""The embeddings contract: the request, its limits and how a text gets its prefix."""

from __future__ import annotations

from dataclasses import dataclass

from pydantic import BaseModel

from .config import ModelSpec, Settings


class EmbeddingRequest(BaseModel):
    model: str
    input: str | list[str]
    # `query` or `passage` for a model that needs it (e5), `none` for no prefix; absent means the model's way.
    prefix_mode: str | None = None
    normalize: bool = True


@dataclass(frozen=True)
class LimitViolation:
    reason: str
    message: str
    index: int | None = None


def check_limits(texts: list[str], settings: Settings) -> LimitViolation | None:
    """The first limit a request breaks, or None. Limits are on the original texts, before any prefix."""
    if len(texts) > settings.max_batch_size:
        return LimitViolation("batch_too_large", f"at most {settings.max_batch_size} texts per request")
    for index, text in enumerate(texts):
        if len(text) > settings.max_text_chars:
            return LimitViolation("text_too_long", f"text {index} has {len(text)} characters; the limit is {settings.max_text_chars}", index)
    if sum(len(text) for text in texts) > settings.max_batch_chars:
        return LimitViolation("batch_too_long", f"at most {settings.max_batch_chars} characters per request")
    return None


def prefix_for(spec: ModelSpec, requested_model: str, prefix_mode: str | None) -> str | None:
    """The text put in front of every input, or None when the prefix_mode is not valid for this model.

    The legacy aliases javmeta-query and javmeta-passage keep meaning query and passage.
    """
    if prefix_mode is not None and prefix_mode not in ("query", "passage", "none"):
        return None
    if spec.prefix_style == "none":
        return ""
    mode = prefix_mode
    if mode is None:
        mode = "query" if requested_model.endswith("-query") else "passage"
    return "" if mode == "none" else f"{mode}: "
