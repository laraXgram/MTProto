<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Transfer;

use LaraGram\Log\LoggerInterface;
use LaraGram\MTProto\Core\Client;
use LaraGram\MTProto\Exceptions\MTProtoException;
use LaraGram\MTProto\Runtime\Contracts\Channel;
use LaraGram\MTProto\Runtime\Contracts\Runtime;

/**
 * Runs the parts of one file transfer over a set of pump-driven sockets.
 *
 * `$window` worker coroutines pull part indexes from a shared counter. Each part
 * goes to the socket expected to deliver it first, paced by {@see FlowControl}:
 * sockets to the same DC differ a lot in speed (a lossy route, a small receive
 * window), and a slow one must not hold the workers. Failures are handled per
 * kind ({@see TransferError}):
 *  - flood:     this part waits until the server accepts it, while its worker
 *               goes on with another one;
 *  - transient: retried at once on another socket;
 *  - fatal:     recorded, the transfer stops and the first error is thrown.
 *
 * Which route a connection takes is decided by its source port, and some routes
 * lose packets, which keeps a connection on them slow for good. A socket far
 * slower than the best one is therefore reconnected, to get another route.
 *
 * Once every part is on its way, idle workers repeat the ones still stuck on a
 * slow socket over a faster one; the first answer counts. Saving or fetching a
 * part twice is harmless, but spends the quota twice: so never while another
 * part still waits for it.
 */
final class ParallelTransfer
{
    /** Attempts per part before a transient failure becomes fatal. */
    public const MAX_ATTEMPTS = 8;

    /** Flood waits per part before the transfer gives up. */
    private const MAX_FLOODS = 60;

    /** Weight of the newest delivery in a socket's speed estimate. */
    private const SPEED_WEIGHT = 0.3;

    /** A part of the tail is repeated after this many typical part times. */
    private const STUCK_AFTER = 3.0;

    /** A socket is never taken for slower than this fraction of the best one: few parts in flight make it look slow too. */
    private const MIN_SPEED = 0.33;

    /** A socket below this fraction of the best speed, that can't even carry its share of the transfer, is reconnected. */
    private const SLOW = 0.25;

    /** Parts a socket delivers before its speed is judged. */
    private const JUDGE_AFTER = 4;

    /** Times one socket is reconnected at most during a transfer. */
    private const MAX_RENEWALS = 4;

    /** A socket whose oldest call takes this many typical part times, but at least... */
    private const HANGS_AFTER = 10.0;

    /** ...this many seconds, is reconnected with its calls, not to hold their workers. */
    private const MIN_HANG = 4.0;

    private FlowControl $flow;

    /** @var array<int, array<int, array{0: float, 1: int}>> socket => call id => [started at, bytes queued with it] */
    private array $busy;

    /** @var array<int, int> bytes in flight per socket */
    private array $queued;

    /** @var array<int, float> estimated bytes/s per socket, 0 = unknown */
    private array $speed;

    /** @var array<int, int> parts a socket delivered since it was connected (or since the transfer began) */
    private array $judged;

    /** @var array<int, int> times a socket was reconnected for being slow */
    private array $renewals;

    /** @var array<int, bool> sockets that finish their calls to be reconnected (false), or are reconnecting (true) */
    private array $retiring = [];

    /** @var array<int, float> when a socket was last reconnected for not answering */
    private array $hangChecked = [];

    /** @var array<int, float> flooded part => when to try it again */
    private array $flooded = [];

    /** @var array<int, int> floods per part */
    private array $floodCount = [];

    /** Typical seconds one part takes. */
    private float $partTime = 0.0;

    private int $next = 0;

    private int $calls = 0;

    /** @var array<int, array{0: float, 1: int}> undelivered part => [started at, socket, or -1 while it waits to be sent] */
    private array $open = [];

    /** @var array<int, true> parts of the tail being repeated already */
    private array $repeated = [];

    private int $remaining = 0;

    private ?Channel $finished = null;

    private ?\Throwable $failure = null;

    private int $failedPart = -1;

    /** @var array{parts: int, floods: int, retries: int, repeats: int, renewals: int} */
    private array $stats = ['parts' => 0, 'floods' => 0, 'retries' => 0, 'repeats' => 0, 'renewals' => 0];

    /**
     * @param list<Client> $sockets pump-driven connections to the file's DC
     * @param FlowControl|null $flow shared with the other transfers that spend the same quota
     */
    public function __construct(
        private readonly Runtime $runtime,
        private readonly array $sockets,
        private readonly int $window,
        private readonly ?LoggerInterface $logger = null,
        ?FlowControl $flow = null,
    ) {
        if ($sockets === []) {
            throw new MTProtoException('A parallel transfer needs at least one socket.');
        }

        $this->flow = $flow ?? new FlowControl($runtime);
        $this->busy = array_fill(0, count($sockets), []);
        $this->queued = array_fill(0, count($sockets), 0);
        $this->speed = array_fill(0, count($sockets), 0.0);
        $this->judged = $this->renewals = array_fill(0, count($sockets), 0);
    }

    /**
     * Transfer parts 0..$total-1. `$call` performs one part on a socket and
     * returns its result; `$done` receives each result once, as it completes (not
     * in order). Must run inside a coroutine container. Throws the first fatal error.
     *
     * @param callable(int $part, Client $socket): mixed $call
     * @param callable(int $part, mixed $result): void $done
     * @param callable(int $part): int $cost bytes a part moves (for pacing)
     */
    public function run(int $total, callable $call, callable $done, callable $cost): void
    {
        if ($total < 1) {
            return;
        }

        $this->remaining = $total;
        $this->finished = $this->runtime->channel(1);

        for ($w = 0, $workers = max(1, min($this->window, $total)); $w < $workers; $w++) {
            $this->runtime->spawn(function () use ($total, $call, $done, $cost): void {
                try {
                    $this->work($total, $call, $done, $cost);
                } catch (\Throwable $e) {
                    $this->fail(-1, $e);
                }
            });
        }

        $this->runtime->spawn(function (): void {
            $this->watch();
        });

        // Not for the workers: one may still wait for the answer of a slow
        // socket to a part that was delivered over another one meanwhile.
        $this->finished->pop();

        if ($this->failure !== null) {
            throw new MTProtoException(
                "Transfer failed on part {$this->failedPart}: {$this->failure->getMessage()}",
                0,
                $this->failure,
            );
        }
    }

    /**
     * @return array{parts: int, floods: int, retries: int, repeats: int, renewals: int}
     */
    public function stats(): array
    {
        return $this->stats;
    }

    private function work(int $total, callable $call, callable $done, callable $cost): void
    {
        while (!$this->over()) {
            if (($part = $this->dueFlooded()) !== null) {
                $this->transfer($part, $cost($part), null, $call, $done);
            } elseif ($this->next < $total) {
                $part = $this->next++;
                $this->open[$part] = [microtime(true), -1];
                $this->transfer($part, $cost($part), null, $call, $done);
            } elseif (($part = $this->stuckPart()) !== null) {
                $this->repeated[$part] = true;
                $this->stats['repeats']++;
                $this->transfer($part, $cost($part), $this->open[$part][1], $call, $done);
            } else {
                $this->runtime->sleep(0.05);
            }
        }
    }

    /**
     * Deliver one part, retrying until it is delivered (here or by a repeat),
     * has to wait for the server, or the transfer fails.
     */
    private function transfer(int $part, int $bytes, ?int $avoid, callable $call, callable $done): void
    {
        for ($attempt = 1; ; $attempt++) {
            $sentAt = $this->flow->acquire($bytes);
            if ($this->over() || !isset($this->open[$part])) {
                $this->flow->released($bytes, $sentAt);
                return;
            }

            $socket = $this->pick($bytes, $avoid);
            $id = $this->begin($socket, $bytes);
            if (!isset($this->repeated[$part])) {
                $this->open[$part] = [microtime(true), $socket];
            }

            try {
                $result = $call($part, $this->sockets[$socket]);
            } catch (\Throwable $e) {
                $this->end($socket, $id, $bytes, false);
                [$kind, $seconds] = TransferError::classify($e);

                $due = 0.0;
                if ($kind === TransferError::Flood) {
                    $due = $this->flow->flooded($bytes, $sentAt, $seconds);
                    $this->stats['floods']++;
                } else {
                    $this->flow->released($bytes, $sentAt);
                }

                if ($this->over() || !isset($this->open[$part])) {
                    return;
                }

                $floods = ($this->floodCount[$part] ?? 0) + 1;
                if ($kind === TransferError::Flood && $floods <= self::MAX_FLOODS) {
                    $this->floodCount[$part] = $floods;
                    $this->stats['retries']++;
                    if (!isset($this->repeated[$part])) {
                        $this->open[$part][1] = -1;
                    }
                    $this->logger?->debug("Transfer part {$part}: flood wait {$seconds}s (pacing " . round($this->flow->rate() / 1048576, 2) . ' MB/s)');
                    $this->flooded[$part] = $due;
                    return;
                }

                if ($kind !== TransferError::Transient || $attempt >= self::MAX_ATTEMPTS) {
                    $this->fail($part, $e);
                    return;
                }

                $this->stats['retries']++;
                $avoid = $socket;
                if (!isset($this->repeated[$part])) {
                    $this->open[$part][1] = -1;
                }
                $this->logger?->debug("Transfer part {$part}: retry {$attempt} after {$e->getMessage()}");
                // Back off only when every attempt so far failed fast.
                if ($attempt > 2) {
                    $this->runtime->sleep(0.05 * $attempt);
                }

                continue;
            }

            $this->end($socket, $id, $bytes, true);
            $this->flow->delivered($bytes, $sentAt);
            if (!isset($this->open[$part])) {
                return; // the other copy was faster
            }

            unset($this->open[$part], $this->flooded[$part], $this->floodCount[$part]);
            $this->stats['parts']++;
            if ($this->failure === null) {
                $done($part, $result);
            }
            if (--$this->remaining === 0) {
                $this->finished?->push(true);
            }

            return;
        }
    }

    /**
     * A flooded part whose wait is over, if any.
     */
    private function dueFlooded(): ?int
    {
        $now = microtime(true);
        foreach ($this->flooded as $part => $due) {
            if ($due <= $now) {
                unset($this->flooded[$part]);
                return $part;
            }
        }

        return null;
    }

    private function over(): bool
    {
        return $this->failure !== null || $this->remaining === 0;
    }

    private function begin(int $socket, int $bytes): int
    {
        $this->queued[$socket] += $bytes;
        $this->busy[$socket][++$this->calls] = [microtime(true), $this->queued[$socket]];

        return $this->calls;
    }

    /**
     * A call returned: learn the socket's speed from a delivered part.
     */
    private function end(int $socket, int $id, int $bytes, bool $delivered): void
    {
        [$startedAt, $queued] = $this->busy[$socket][$id];
        unset($this->busy[$socket][$id]);
        $this->queued[$socket] -= $bytes;

        if ($delivered) {
            $this->learnSpeed($socket, $startedAt, $queued);
        }
        if (($this->retiring[$socket] ?? null) === false && $this->busy[$socket] === [] && !$this->over()) {
            $this->renew($socket);
        }
    }

    private function learnSpeed(int $socket, float $startedAt, int $queued): void
    {
        $seconds = max(0.001, microtime(true) - $startedAt);
        $this->partTime = $this->partTime > 0.0 ? 0.9 * $this->partTime + 0.1 * $seconds : $seconds;

        $speed = $queued / $seconds;
        $this->speed[$socket] = $this->speed[$socket] > 0.0
            ? (1 - self::SPEED_WEIGHT) * $this->speed[$socket] + self::SPEED_WEIGHT * $speed
            : $speed;

        // Few at a time: the others have to carry the transfer meanwhile.
        if (++$this->judged[$socket] >= self::JUDGE_AFTER
            && $this->speed[$socket] < max($this->speed) * self::SLOW
            && $this->speed[$socket] < $this->flow->measuredRate() / count($this->sockets)
            && $this->renewals[$socket] < self::MAX_RENEWALS
            && !isset($this->retiring[$socket])
            && count($this->retiring) < intdiv(count($this->sockets), 4)) {
            $this->retiring[$socket] = false;
        }
    }

    /**
     * Reconnect sockets that stopped answering, until the transfer is over.
     */
    private function watch(): void
    {
        while (!$this->over()) {
            $this->runtime->sleep(0.5);

            $since = microtime(true) - max(self::MIN_HANG, self::HANGS_AFTER * $this->partTime);
            foreach ($this->busy as $socket => $calls) {
                $oldest = reset($calls);
                if ($oldest === false || $oldest[0] > $since || $this->over() || count($this->sockets) < 2
                    || ($this->hangChecked[$socket] ?? 0.0) > $since || $this->renewals[$socket] >= self::MAX_RENEWALS) {
                    continue;
                }

                $this->hangChecked[$socket] = microtime(true);
                $this->logger?->debug("Transfer socket {$socket}: no answer for a long time, reconnecting");
                $this->renew($socket, true);
            }
        }
    }

    /**
     * Reconnect a slow socket to get another route, normally once it has no
     * calls left.
     */
    private function renew(int $socket, bool $force = false): void
    {
        $this->retiring[$socket] = true;
        $this->renewals[$socket]++;
        $this->stats['renewals']++;
        $this->runtime->spawn(function () use ($socket, $force): void {
            try {
                $this->sockets[$socket]->renewLink($force);
            } catch (\Throwable $e) {
                $this->logger?->debug("Transfer socket {$socket}: renewing failed: {$e->getMessage()}");
            } finally {
                $this->speed[$socket] = 0.0;
                $this->judged[$socket] = 0;
                unset($this->retiring[$socket]);
            }
        });
    }

    /**
     * The socket expected to deliver $bytes more first, avoiding $avoid when
     * there is any other choice.
     */
    private function pick(int $bytes, ?int $avoid = null): int
    {
        $now = microtime(true);
        $fastest = max(1.0, ...array_values($this->speed));
        $best = 0;
        $bestTime = INF;

        foreach ($this->queued as $index => $queued) {
            if (isset($this->retiring[$index]) || ($index === $avoid && count($this->queued) > 1)) {
                continue;
            }

            // An untried socket is taken for a fast one until it shows otherwise,
            // and one whose oldest call is overdue for as slow as that call is.
            $speed = $this->speed[$index] > 0.0 ? max($this->speed[$index], $fastest * self::MIN_SPEED) : $fastest;
            $oldest = reset($this->busy[$index]);
            if ($oldest !== false) {
                $speed = min($speed, $oldest[1] / max(0.001, $now - $oldest[0]));
            }

            $time = ($queued + $bytes) / $speed;
            if ($time < $bestTime) {
                $bestTime = $time;
                $best = $index;
            }
        }

        return $best;
    }

    /**
     * The longest-running part, if it takes far longer than usual and isn't
     * repeated yet. None while a part still waits to be sent.
     */
    private function stuckPart(): ?int
    {
        if ($this->partTime <= 0.0 || count($this->sockets) < 2) {
            return null;
        }

        $stuck = null;
        $since = microtime(true) - max(0.3, self::STUCK_AFTER * $this->partTime);
        foreach ($this->open as $part => [$startedAt, $socket]) {
            if ($socket < 0) {
                return null; // not sent yet: it needs the quota first
            }
            if ($startedAt < $since && !isset($this->repeated[$part])) {
                $since = $startedAt;
                $stuck = $part;
            }
        }

        return $stuck;
    }

    private function fail(int $part, \Throwable $e): void
    {
        if ($this->over()) {
            return;
        }

        $this->failure = $e;
        $this->failedPart = $part;
        $this->finished?->push(true);
    }
}
