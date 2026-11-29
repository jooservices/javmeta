import json

import pytest

from embedder_service.config import DEFAULT_MODELS, ConfigError, load_settings


def test_the_defaults_describe_the_e5_model_with_its_legacy_aliases():
    settings = load_settings({})

    assert settings.port == 8000
    assert settings.default_model == "multilingual-e5-small"
    assert settings.model("javmeta-passage") is DEFAULT_MODELS[0]
    assert settings.model("javmeta-query") is DEFAULT_MODELS[0]
    assert settings.model("nothing") is None
    assert DEFAULT_MODELS[0].dimensions == 384


def test_the_environment_overrides_the_limits():
    settings = load_settings({"EMBEDDER_PORT": "9000", "EMBEDDER_MAX_TEXT_CHARS": "123", "EMBEDDER_MAX_LOADED_MODELS": "3", "HF_HOME": "/tmp/hf"})

    assert (settings.port, settings.max_text_chars, settings.max_loaded_models, settings.hf_home) == (9000, 123, 3, "/tmp/hf")


@pytest.mark.parametrize(
    "env",
    [
        {"EMBEDDER_PORT": "0"},
        {"EMBEDDER_PORT": "70000"},
        {"EMBEDDER_MAX_TEXT_CHARS": "-1"},
        {"EMBEDDER_MAX_BATCH_SIZE": "many"},
        {"EMBEDDER_DEFAULT_MODEL": "unknown"},
        {"EMBEDDER_MODELS": "not json"},
        {"EMBEDDER_MODELS": "[]"},
        {"EMBEDDER_MODELS": '[1]'},
        {"EMBEDDER_MODELS": '[{"name": "a"}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":0}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":4,"prefix_style":"other"}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","dimensions":4}]'},
        {"EMBEDDER_MODELS": '[{"hf_id":"x/a","dimensions":4}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":4.9}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":true}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":"4"}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":4,"aliases":"old"}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":4,"aliases":[1]}]'},
        {"EMBEDDER_MODELS": '[{"name":"a","hf_id":"x/a","dimensions":4},{"name":"a","hf_id":"x/b","dimensions":4}]'},
    ],
)
def test_an_invalid_setting_refuses_to_start(env):
    with pytest.raises(ConfigError):
        load_settings({"EMBEDDER_DEFAULT_MODEL": "a", **env} if "EMBEDDER_MODELS" in env else env)


def test_models_come_from_a_json_list():
    models = [{"name": "a", "hf_id": "x/a", "dimensions": 4, "aliases": ["a-old"], "version": "v2", "prefix_style": "e5"}]

    settings = load_settings({"EMBEDDER_MODELS": json.dumps(models), "EMBEDDER_DEFAULT_MODEL": "a"})

    assert settings.model("a-old").version == "v2"
    assert settings.model("a").prefix_style == "e5"
