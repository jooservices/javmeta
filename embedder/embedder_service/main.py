"""Entry point of the unit: `python -m embedder_service.main` or `uvicorn embedder_service.main:app`."""

from __future__ import annotations

import uvicorn

from .app import create_app
from .config import load_settings

app = create_app()


def run() -> None:
    settings = load_settings()
    uvicorn.run(app, host=settings.host, port=settings.port, log_level="info", access_log=False)


if __name__ == "__main__":
    run()
