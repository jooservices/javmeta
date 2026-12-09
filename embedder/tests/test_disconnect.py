import asyncio

import pytest

from embedder_service.admission import Admission
from embedder_service.disconnect import ClientGone, acquire_unless_gone


class FakeRequest:
    def __init__(self, gone_after_polls: int | None = None) -> None:
        self.polls = 0
        self.gone_after_polls = gone_after_polls

    async def is_disconnected(self) -> bool:
        self.polls += 1
        return self.gone_after_polls is not None and self.polls > self.gone_after_polls


def admission(slots=1):
    return Admission(slots=slots, max_queue=5, max_queue_per_tenant=5, max_wait_seconds=5)


def test_a_caller_that_stays_gets_its_place():
    async def scenario():
        controller = admission()
        permit = await acquire_unless_gone(controller, FakeRequest(), "a", "bulk", poll=0.01)
        assert controller.snapshot().running == 1
        controller.release(permit)

    asyncio.run(scenario())


def test_a_caller_that_waits_and_stays_gets_the_place_when_it_frees_up():
    async def scenario():
        controller = admission()
        busy = await controller.acquire("a", "bulk")
        waiting = asyncio.create_task(acquire_unless_gone(controller, FakeRequest(), "b", "bulk", poll=0.01))
        await asyncio.sleep(0.05)
        controller.release(busy)
        permit = await asyncio.wait_for(waiting, 1)
        assert controller.snapshot().running == 1
        controller.release(permit)

    asyncio.run(scenario())


def test_a_caller_that_disconnects_while_waiting_leaves_the_queue():
    async def scenario():
        controller = admission()
        busy = await controller.acquire("a", "bulk")

        with pytest.raises(ClientGone):
            await acquire_unless_gone(controller, FakeRequest(gone_after_polls=1), "b", "bulk", poll=0.01)

        assert controller.snapshot().waiting == {"interactive": 0, "bulk": 0}
        controller.release(busy)
        assert controller.snapshot().running == 0

    asyncio.run(scenario())


def test_a_caller_that_disconnects_as_its_place_is_granted_gives_it_back():
    async def scenario():
        controller = admission()

        with pytest.raises(ClientGone):
            await acquire_unless_gone(controller, FakeRequest(gone_after_polls=0), "a", "bulk", poll=0.01)

        assert controller.snapshot().running == 0

    asyncio.run(scenario())


def test_cancelling_the_request_cancels_the_wait_for_a_place():
    async def scenario():
        controller = admission()
        busy = await controller.acquire("a", "bulk")
        task = asyncio.create_task(acquire_unless_gone(controller, FakeRequest(), "b", "bulk", poll=0.01))
        await asyncio.sleep(0.03)

        task.cancel()
        with pytest.raises(asyncio.CancelledError):
            await task

        assert controller.snapshot().waiting["bulk"] == 0
        controller.release(busy)

    asyncio.run(scenario())
