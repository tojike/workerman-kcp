<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use SplPriorityQueue;
use Workerman\Events\EventInterface;
use function hrtime;
use function max;
use function min;

/**
 * 单 Worker 全局 KCP 截止时间调度器与空闲会话回收器。
 *
 * 通过单个最小堆（SplPriorityQueue）和至多一个一次性 delay 定时器驱动所有活跃会话，
 * 避免每连接独立定时器或 Fiber 带来的 O(N) 调度开销，空闲会话自动休眠零 CPU 消耗。
 */
final class KcpScheduler
{
    private ?EventInterface $eventLoop;
    private int $maxTickSessions;
    private float $idleTimeout;

    /** @var array<int, KcpSession> Active sessions by session id */
    private array $sessions = [];

    /** @var array<int, float> Next scheduled update time (monotonic seconds) by session id */
    private array $scheduledDeadlines = [];

    /** @var SplPriorityQueue<float, array{0:int,1:float}> Min-heap via negated deadline priority */
    private SplPriorityQueue $heap;

    private ?int $flushTimerId = null;
    private float $flushTimerTarget = 0.0;
    private ?int $idleTimerId = null;
    private bool $stopped = false;

    /** @var callable():float Monotonic seconds clock */
    private $clock;

    // Timer jitter instrumentation
    public int $tickCount = 0;
    public float $lastJitterMs = 0.0;
    public float $maxJitterMs = 0.0;

    /**
     * @param ?callable():float $clock Optional monotonic seconds clock
     */
    public function __construct(
        ?EventInterface $eventLoop = null,
        float $idleTimeout = 30.0,
        int $maxTickSessions = 256,
        ?callable $clock = null
    ) {
        $this->eventLoop = $eventLoop;
        $this->idleTimeout = max(0.0, $idleTimeout);
        $this->maxTickSessions = max(1, $maxTickSessions);
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000.0;
        $this->heap = new SplPriorityQueue();
        $this->heap->setExtractFlags(SplPriorityQueue::EXTR_DATA);
    }

    public function setEventLoop(?EventInterface $eventLoop): void
    {
        $this->eventLoop = $eventLoop;
        if ($eventLoop !== null && !$this->stopped) {
            $this->armIdleTimer();
            $this->armFlushTimer();
        }
    }

    public function setIdleTimeout(float $seconds): void
    {
        $this->idleTimeout = max(0.0, $seconds);
    }

    public function now(): float
    {
        return ($this->clock)();
    }

    public function register(KcpSession $session): void
    {
        if ($this->stopped) {
            return;
        }
        $id = $session->getId();
        $this->sessions[$id] = $session;
        $this->armIdleTimer();
    }

    public function unregister(KcpSession $session): void
    {
        $id = $session->getId();
        unset($this->sessions[$id], $this->scheduledDeadlines[$id]);

        if ($this->sessions === []) {
            $this->cancelTimers();
            $this->heap = new SplPriorityQueue();
            $this->heap->setExtractFlags(SplPriorityQueue::EXTR_DATA);
            return;
        }

        $this->maybeCompactHeap();
    }

    public function getSessionCount(): int
    {
        return count($this->sessions);
    }

    /**
     * 预约指定会话在 $delayMs 毫秒后刷新（0 表示尽快刷新；若已有更早截止时间则忽略）。
     */
    public function schedule(KcpSession $session, int $delayMs = 0): void
    {
        if ($this->stopped || $session->isClosed()) {
            return;
        }
        $id = $session->getId();
        if (!isset($this->sessions[$id])) {
            $this->sessions[$id] = $session;
            $this->armIdleTimer();
        }

        $target = ($this->clock)() + (max(0, $delayMs) / 1000.0);
        if (isset($this->scheduledDeadlines[$id]) && $this->scheduledDeadlines[$id] <= $target) {
            return;
        }

        $this->scheduledDeadlines[$id] = $target;
        $this->heap->insert([$id, $target], -$target);
        $this->maybeCompactHeap();
        $this->armFlushTimer($target);
    }

    /**
     * 当堆中滞留的过期节点超过阈值时重建紧凑堆，防止频繁建连/断连导致堆内存膨胀。
     */
    private function maybeCompactHeap(): void
    {
        $limit = max(1024, count($this->sessions) * 4);
        if ($this->heap->count() <= $limit) {
            return;
        }
        $fresh = new SplPriorityQueue();
        $fresh->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        foreach ($this->scheduledDeadlines as $sid => $deadline) {
            if (isset($this->sessions[$sid])) {
                $fresh->insert([$sid, $deadline], -$deadline);
            }
        }
        $this->heap = $fresh;
    }

    /**
     * 推进所有已到期会话的 KCP flushTick（单次受 maxTickSessions 限制，返回实际刷新数）。
     */
    public function tick(?float $now = null): int
    {
        if ($this->stopped) {
            return 0;
        }

        $now ??= ($this->clock)();
        $this->tickCount++;
        if ($this->flushTimerTarget > 0.0) {
            $jitterMs = max(0.0, ($now - $this->flushTimerTarget) * 1000.0);
            $this->lastJitterMs = $jitterMs;
            if ($jitterMs > $this->maxJitterMs) {
                $this->maxJitterMs = $jitterMs;
            }
        }
        $this->flushTimerId = null;
        $this->flushTimerTarget = 0.0;

        $processed = 0;
        while (!$this->heap->isEmpty() && $processed < $this->maxTickSessions) {
            /** @var array{0:int,1:float} $top */
            $top = $this->heap->top();
            [$id, $deadline] = $top;

            // Drop stale or unregistered entries lazily
            if (!isset($this->sessions[$id]) || !isset($this->scheduledDeadlines[$id]) || $this->scheduledDeadlines[$id] !== $deadline) {
                $this->heap->extract();
                continue;
            }

            if ($deadline > $now + 0.0005) {
                break;
            }

            $this->heap->extract();
            unset($this->scheduledDeadlines[$id]);

            $session = $this->sessions[$id];
            if ($session->isClosed()) {
                unset($this->sessions[$id]);
                continue;
            }

            $nextMs = $session->flushTick();
            $processed++;

            if ($nextMs !== null && !$session->isClosed()) {
                $nextTarget = ($this->clock)() + (max(1, $nextMs) / 1000.0);
                $this->scheduledDeadlines[$id] = $nextTarget;
                $this->heap->insert([$id, $nextTarget], -$nextTarget);
            }
        }

        $this->armFlushTimer();
        return $processed;
    }

    /**
     * 扫描并关闭空闲时长超过 $idleTimeout 的会话。
     */
    public function sweepIdle(?float $now = null): int
    {
        if ($this->stopped || $this->idleTimeout <= 0.0) {
            return 0;
        }
        $now ??= ($this->clock)();
        $expired = [];
        foreach ($this->sessions as $session) {
            if ($session->isClosed()) {
                $expired[] = $session;
                continue;
            }
            if (($now - $session->getLastActiveAt()) >= $this->idleTimeout) {
                $expired[] = $session;
            }
        }

        $closed = 0;
        foreach ($expired as $session) {
            if (!$session->isClosed()) {
                $session->close();
                $closed++;
            } else {
                $this->unregister($session);
            }
        }
        return $closed;
    }

    public function stop(): void
    {
        $this->stopped = true;
        $this->cancelTimers();
        $this->sessions = [];
        $this->scheduledDeadlines = [];
        $this->heap = new SplPriorityQueue();
        $this->heap->setExtractFlags(SplPriorityQueue::EXTR_DATA);
    }

    private function armFlushTimer(?float $hintTarget = null): void
    {
        if ($this->eventLoop === null || $this->stopped) {
            return;
        }

        // 新任务晚于已设置的唤醒时间时，无需检查堆顶或重建定时器。
        if ($hintTarget !== null && $this->flushTimerId !== null && $this->flushTimerTarget <= $hintTarget) {
            return;
        }
        $nextTarget = $this->peekNextValidDeadline();
        if ($nextTarget === null) {
            if ($this->flushTimerId !== null) {
                $this->eventLoop->offDelay($this->flushTimerId);
                $this->flushTimerId = null;
                $this->flushTimerTarget = 0.0;
            }
            return;
        }

        if ($hintTarget !== null && $this->flushTimerId !== null && $this->flushTimerTarget <= $nextTarget + 0.0005) {
            return;
        }

        if ($this->flushTimerId !== null) {
            $this->eventLoop->offDelay($this->flushTimerId);
            $this->flushTimerId = null;
        }

        $delay = max(0.001, $nextTarget - ($this->clock)());
        $this->flushTimerTarget = $nextTarget;
        $this->flushTimerId = $this->eventLoop->delay($delay, function (): void {
            $this->tick();
        });
    }

    private function peekNextValidDeadline(): ?float
    {
        while (!$this->heap->isEmpty()) {
            /** @var array{0:int,1:float} $top */
            $top = $this->heap->top();
            [$id, $deadline] = $top;
            if (!isset($this->sessions[$id]) || !isset($this->scheduledDeadlines[$id]) || $this->scheduledDeadlines[$id] !== $deadline) {
                $this->heap->extract();
                continue;
            }
            return $deadline;
        }
        return null;
    }

    private function armIdleTimer(): void
    {
        if ($this->eventLoop === null || $this->stopped || $this->idleTimeout <= 0.0 || $this->idleTimerId !== null) {
            return;
        }
        $interval = max(0.1, min(1.0, $this->idleTimeout / 2.0));
        $this->idleTimerId = $this->eventLoop->repeat($interval, function (): void {
            $this->sweepIdle();
        });
    }

    private function cancelTimers(): void
    {
        if ($this->eventLoop !== null) {
            if ($this->flushTimerId !== null) {
                $this->eventLoop->offDelay($this->flushTimerId);
            }
            if ($this->idleTimerId !== null) {
                $this->eventLoop->offRepeat($this->idleTimerId);
            }
        }
        $this->flushTimerId = null;
        $this->flushTimerTarget = 0.0;
        $this->idleTimerId = null;
    }
}
