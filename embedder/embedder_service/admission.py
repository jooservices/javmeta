"""Admission control: a bounded number of requests encode at once, the rest wait in bounded queues or are refused at once.

Interactive requests are served before bulk ones; among the waiting requests of one priority the tenant with the fewest
requests running goes first (fair share). A refusal carries the HTTP status and a Retry-After estimate, so an overloaded
service answers instead of hanging.
"""

from __future__ import annotations

import asyncio
import math
import time
from collections import Counter, deque
from dataclasses import dataclass, field

PRIORITIES = ("interactive", "bulk")


class Rejected(Exception):
    def __init__(self, status: int, reason: str, retry_after: int) -> None:
        super().__init__(reason)
        self.status = status
        self.reason = reason
        self.retry_after = retry_after


@dataclass
class Permit:
    tenant: str
    priority: str
    started: float = 0.0


@dataclass
class _Waiter:
    tenant: str
    priority: str
    enqueued: float
    future: asyncio.Future[Permit] = field(repr=False)


@dataclass(frozen=True)
class Snapshot:
    running: int
    waiting: dict[str, int]


class Admission:
    def __init__(self, slots: int, max_queue: int, max_queue_per_tenant: int, max_wait_seconds: float) -> None:
        self._slots = slots
        self._max_queue = max_queue
        self._max_queue_per_tenant = max_queue_per_tenant
        self._max_wait = max_wait_seconds
        self._running = 0
        self._running_by_tenant: Counter[str] = Counter()
        self._queues: dict[str, list[_Waiter]] = {priority: [] for priority in PRIORITIES}
        self._durations: deque[float] = deque(maxlen=50)

    def snapshot(self) -> Snapshot:
        return Snapshot(self._running, {priority: len(queue) for priority, queue in self._queues.items()})

    def _waiting(self) -> int:
        return sum(len(queue) for queue in self._queues.values())

    def _retry_after(self) -> int:
        """Seconds until a place is likely free: the typical service time times the work in front, shared by the slots."""
        average = sum(self._durations) / len(self._durations) if self._durations else 1.0
        return max(1, min(60, math.ceil(average * (self._waiting() + 1) / self._slots)))

    async def acquire(self, tenant: str, priority: str) -> Permit:
        if self._running < self._slots and self._waiting() == 0:
            return self._grant(tenant, priority)
        tenant_waiting = sum(1 for queue in self._queues.values() for waiter in queue if waiter.tenant == tenant)
        if tenant_waiting >= self._max_queue_per_tenant:
            raise Rejected(429, "tenant_queue_full", self._retry_after())
        if self._waiting() >= self._max_queue:
            raise Rejected(503, "queue_full", self._retry_after())
        waiter = _Waiter(tenant, priority, time.monotonic(), asyncio.get_running_loop().create_future())
        self._queues[priority].append(waiter)
        try:
            return await asyncio.wait_for(waiter.future, self._max_wait)
        except asyncio.TimeoutError:
            self._abandon(waiter)
            raise Rejected(503, "wait_timeout", self._retry_after()) from None
        except asyncio.CancelledError:
            self._abandon(waiter)
            raise

    def _abandon(self, waiter: _Waiter) -> None:
        """A waiter gives up. A place it was granted in the same moment goes back; a place in the queue is dropped."""
        if waiter.future.done() and not waiter.future.cancelled():
            self.release(waiter.future.result())
        elif waiter in self._queues[waiter.priority]:
            self._queues[waiter.priority].remove(waiter)

    def _grant(self, tenant: str, priority: str) -> Permit:
        self._running += 1
        self._running_by_tenant[tenant] += 1
        return Permit(tenant, priority, time.monotonic())

    def release(self, permit: Permit) -> None:
        self._running -= 1
        self._running_by_tenant[permit.tenant] -= 1
        if self._running_by_tenant[permit.tenant] <= 0:
            del self._running_by_tenant[permit.tenant]
        self._durations.append(time.monotonic() - permit.started)
        self._dispatch()

    def _dispatch(self) -> None:
        while self._running < self._slots:
            waiter = self._next()
            if waiter is None:
                return
            self._queues[waiter.priority].remove(waiter)
            # A waiter whose caller was cancelled a moment ago is still in the queue until its task wakes up: skip it.
            if not waiter.future.done():
                waiter.future.set_result(self._grant(waiter.tenant, waiter.priority))

    def _next(self) -> _Waiter | None:
        for priority in PRIORITIES:
            queue = self._queues[priority]
            if queue:
                return min(queue, key=lambda waiter: (self._running_by_tenant[waiter.tenant], waiter.enqueued))
        return None
