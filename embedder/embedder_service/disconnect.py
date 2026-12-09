"""A request whose caller has gone away must not hold a place in the queue nor use a slot to encode."""

from __future__ import annotations

import asyncio

from .admission import Admission, Permit

POLL_SECONDS = 0.25


class ClientGone(Exception):
    """The caller closed the connection before its texts were embedded."""


async def acquire_unless_gone(admission: Admission, request, tenant: str, priority: str, poll: float = POLL_SECONDS) -> Permit:
    """Wait for a place like `admission.acquire`, but leave the queue as soon as the caller disconnects."""
    waiting = asyncio.ensure_future(admission.acquire(tenant, priority))
    try:
        while True:
            done, _ = await asyncio.wait({waiting}, timeout=poll)
            if done:
                break
            if await request.is_disconnected():
                waiting.cancel()
                await asyncio.gather(waiting, return_exceptions=True)
                raise ClientGone
    except asyncio.CancelledError:
        waiting.cancel()
        await asyncio.gather(waiting, return_exceptions=True)
        raise
    permit = waiting.result()
    if await request.is_disconnected():
        admission.release(permit)
        raise ClientGone
    return permit
