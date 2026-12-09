import asyncio

import pytest

from embedder_service.admission import Admission, Rejected


def run(coroutine):
    return asyncio.run(coroutine)


def test_requests_up_to_the_slots_run_at_once_and_the_next_waits_for_a_release():
    async def scenario():
        admission = Admission(slots=2, max_queue=4, max_queue_per_tenant=4, max_wait_seconds=5)
        first = await admission.acquire("a", "bulk")
        second = await admission.acquire("a", "bulk")
        waiting = asyncio.create_task(admission.acquire("a", "bulk"))
        await asyncio.sleep(0)
        assert admission.snapshot().running == 2 and admission.snapshot().waiting == {"interactive": 0, "bulk": 1}

        admission.release(first)
        third = await asyncio.wait_for(waiting, 1)

        assert admission.snapshot().running == 2 and admission.snapshot().waiting["bulk"] == 0
        admission.release(second); admission.release(third)
        assert admission.snapshot().running == 0

    run(scenario())


def test_interactive_waiters_are_served_before_bulk_ones():
    async def scenario():
        admission = Admission(slots=1, max_queue=8, max_queue_per_tenant=8, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        order = []

        async def wait(tenant, priority, label):
            permit = await admission.acquire(tenant, priority)
            order.append(label)
            admission.release(permit)

        tasks = [asyncio.create_task(wait("a", "bulk", "bulk-1")), asyncio.create_task(wait("a", "bulk", "bulk-2"))]
        await asyncio.sleep(0)
        tasks.append(asyncio.create_task(wait("a", "interactive", "interactive")))
        await asyncio.sleep(0)

        admission.release(busy)
        await asyncio.gather(*tasks)

        assert order == ["interactive", "bulk-1", "bulk-2"]

    run(scenario())


def test_the_tenant_with_fewest_requests_running_goes_first():
    async def scenario():
        admission = Admission(slots=2, max_queue=8, max_queue_per_tenant=8, max_wait_seconds=5)
        a1 = await admission.acquire("a", "bulk")
        a2 = await admission.acquire("a", "bulk")
        order = []

        async def wait(tenant):
            permit = await admission.acquire(tenant, "bulk")
            order.append(tenant)
            return permit

        first_a = asyncio.create_task(wait("a"))
        await asyncio.sleep(0)
        for_b = asyncio.create_task(wait("b"))
        await asyncio.sleep(0)

        admission.release(a1)
        permit_b = await asyncio.wait_for(for_b, 1)

        assert order == ["b"], "b runs nothing yet, so it goes before the older request of a"
        admission.release(a2); admission.release(permit_b)
        admission.release(await asyncio.wait_for(first_a, 1))

    run(scenario())


def test_a_tenant_with_a_full_queue_gets_429_and_others_still_queue():
    async def scenario():
        admission = Admission(slots=1, max_queue=10, max_queue_per_tenant=1, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        queued = asyncio.create_task(admission.acquire("a", "bulk"))
        await asyncio.sleep(0)

        with pytest.raises(Rejected) as refused:
            await admission.acquire("a", "bulk")
        assert (refused.value.status, refused.value.reason) == (429, "tenant_queue_full")
        assert refused.value.retry_after >= 1

        other = asyncio.create_task(admission.acquire("b", "bulk"))
        await asyncio.sleep(0)
        assert admission.snapshot().waiting["bulk"] == 2
        for task in (queued, other):
            task.cancel()
        await asyncio.gather(queued, other, return_exceptions=True)
        admission.release(busy)

    run(scenario())


def test_a_full_global_queue_gets_503():
    async def scenario():
        admission = Admission(slots=1, max_queue=1, max_queue_per_tenant=5, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        queued = asyncio.create_task(admission.acquire("b", "bulk"))
        await asyncio.sleep(0)

        with pytest.raises(Rejected) as refused:
            await admission.acquire("c", "bulk")

        assert (refused.value.status, refused.value.reason) == (503, "queue_full")
        queued.cancel()
        await asyncio.gather(queued, return_exceptions=True)
        admission.release(busy)

    run(scenario())


def test_a_request_that_waits_too_long_gets_503_and_leaves_the_queue():
    async def scenario():
        admission = Admission(slots=1, max_queue=5, max_queue_per_tenant=5, max_wait_seconds=0.05)
        busy = await admission.acquire("a", "bulk")

        with pytest.raises(Rejected) as refused:
            await admission.acquire("b", "bulk")

        assert (refused.value.status, refused.value.reason) == (503, "wait_timeout")
        assert admission.snapshot().waiting == {"interactive": 0, "bulk": 0}
        admission.release(busy)

    run(scenario())


def test_a_caller_that_goes_away_while_waiting_leaves_the_queue():
    async def scenario():
        admission = Admission(slots=1, max_queue=5, max_queue_per_tenant=5, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        waiting = asyncio.create_task(admission.acquire("b", "bulk"))
        await asyncio.sleep(0)

        waiting.cancel()
        await asyncio.gather(waiting, return_exceptions=True)

        assert admission.snapshot().waiting["bulk"] == 0
        admission.release(busy)
        assert admission.snapshot().running == 0

    run(scenario())


def test_a_place_granted_to_a_caller_that_is_gone_goes_to_the_next_one():
    async def scenario():
        admission = Admission(slots=1, max_queue=5, max_queue_per_tenant=5, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        gone = asyncio.create_task(admission.acquire("b", "bulk"))
        await asyncio.sleep(0)
        next_in_line = asyncio.create_task(admission.acquire("c", "bulk"))
        await asyncio.sleep(0)

        admission.release(busy)   # the place goes to b ...
        gone.cancel()             # ... but b is cancelled before it wakes up
        await asyncio.gather(gone, return_exceptions=True)
        permit = await asyncio.wait_for(next_in_line, 1)

        assert admission.snapshot().running == 1
        admission.release(permit)
        assert admission.snapshot().running == 0

    run(scenario())


def test_retry_after_follows_the_time_requests_take_and_the_work_in_front():
    async def scenario():
        admission = Admission(slots=1, max_queue=1, max_queue_per_tenant=1, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        busy.started -= 3.0  # this request has been running for 3 seconds
        queued = asyncio.create_task(admission.acquire("b", "bulk"))
        await asyncio.sleep(0)
        admission.release(busy)  # one finished request of 3 seconds is on record
        permit = await asyncio.wait_for(queued, 1)
        later = asyncio.create_task(admission.acquire("c", "bulk"))
        await asyncio.sleep(0)

        with pytest.raises(Rejected) as refused:
            await admission.acquire("d", "bulk")

        # 3 s per request, two requests in front (one queued, this one), one slot: 6 seconds and the few milliseconds of the test
        assert refused.value.retry_after in (6, 7)
        later.cancel()
        await asyncio.gather(later, return_exceptions=True)
        admission.release(permit)

    run(scenario())


def test_retry_after_is_one_second_before_any_request_has_finished_and_never_above_a_minute():
    async def scenario():
        admission = Admission(slots=1, max_queue=0, max_queue_per_tenant=0, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        with pytest.raises(Rejected) as refused:
            await admission.acquire("b", "bulk")
        assert refused.value.retry_after == 1
        busy.started -= 500
        admission.release(busy)
        busy = await admission.acquire("a", "bulk")
        with pytest.raises(Rejected) as slow:
            await admission.acquire("b", "bulk")
        assert slow.value.retry_after == 60
        admission.release(busy)

    run(scenario())


def test_a_waiter_cancelled_just_before_a_release_is_skipped_and_the_place_goes_on():
    async def scenario():
        admission = Admission(slots=1, max_queue=5, max_queue_per_tenant=5, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")
        gone = asyncio.create_task(admission.acquire("b", "bulk"))
        await asyncio.sleep(0)
        alive = asyncio.create_task(admission.acquire("c", "bulk"))
        await asyncio.sleep(0)

        gone.cancel()             # b's future is cancelled at once, its task has not run yet ...
        admission.release(busy)   # ... and the release finds it first in the queue
        permit = await asyncio.wait_for(alive, 1)
        await asyncio.gather(gone, return_exceptions=True)

        assert admission.snapshot().running == 1 and admission.snapshot().waiting["bulk"] == 0
        admission.release(permit)
        assert admission.snapshot().running == 0

    run(scenario())


def test_a_place_granted_in_the_moment_the_wait_runs_out_goes_back(monkeypatch):
    async def scenario():
        admission = Admission(slots=1, max_queue=5, max_queue_per_tenant=5, max_wait_seconds=5)
        busy = await admission.acquire("a", "bulk")

        async def deadline_after_the_grant(future, timeout):
            admission.release(busy)   # the place is granted to this waiter ...
            raise asyncio.TimeoutError  # ... and the deadline fires in the same moment

        monkeypatch.setattr("embedder_service.admission.asyncio.wait_for", deadline_after_the_grant)
        with pytest.raises(Rejected) as refused:
            await admission.acquire("b", "bulk")

        assert refused.value.reason == "wait_timeout"
        assert admission.snapshot().running == 0, "the permit nobody owns must go back"

    run(scenario())
