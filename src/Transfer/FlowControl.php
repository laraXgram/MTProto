<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Transfer;

use LaraGram\MTProto\Runtime\Contracts\Runtime;

/**
 * Spends the transfer quota of an account the way Telegram counts it.
 *
 * Telegram accepts 100 MiB per bot in a window of 5 seconds, separately for
 * downloads and uploads. The window begins with the first part after the last
 * one ended, and what exceeds the quota is refused with FLOOD_WAIT_X until it
 * ends. Within a window parts may go faster than the average, up to about
 * 30 MiB/s for uploads. So each window is spent a bit faster than needed, and
 * the next one begins the moment the server allows it; a transfer that ends
 * within a window doesn't have to wait for the rest of it.
 *
 * Downloads have to be gentler: from about 24 MiB/s on Telegram closes the
 * connections, and what was on its way has to be fetched again.
 *
 * It begins with the known quota, and follows what the server really accepts
 * from there on, as accounts differ.
 *
 * One instance is shared by all transfers of a client in the same direction.
 */
final class FlowControl
{
    /** Bytes per second Telegram is known to accept from a bot. */
    public const KNOWN_LIMIT = 20 * 1048576;

    /** Seconds of one quota window. */
    private const WINDOW = 5.0;

    /** How much faster than the average a window is spent by uploads... */
    public const UPLOAD_BURST = 1.35;

    /** ...by downloads... */
    public const DOWNLOAD_BURST = 1.1;

    /** ...and at least, when the server refuses that. */
    private const MIN_BURST = 1.05;

    /** Share of refused bytes in a window from which on the quota was overestimated. */
    private const HEAVY = 0.1;

    /** Growth of the quota after a window without a refusal, doubled with each further one... */
    private const GROWTH = 0.02;

    /** ...up to this. */
    private const MAX_GROWTH = 0.1;

    /** Parts that may go at once to catch up with the pace. */
    private const CATCH_UP = 4;

    /** Seconds after which a part refused with quota left is tried again. */
    private const RETRY = 0.3;

    /** The seconds of FLOOD_WAIT_X exceed the real wait by up to this. */
    private const WAIT_SLACK = 2.0;

    /**
     * Bytes to ask for per window. A little more than the known quota: that costs
     * nothing, while what isn't asked for is lost.
     */
    private float $quota = self::KNOWN_LIMIT * self::WINDOW * (1 + self::GROWTH);

    private float $burst;

    private float $growth = self::GROWTH;

    /** When the server's current window began, as far as known. */
    private float $windowStart = 0.0;

    /** When the first part of this window was sent, even if the server's one hadn't begun by then. */
    private float $openedAt = 0.0;

    /** Bytes sent in this window that weren't refused. */
    private int $used = 0;

    /** Bytes sent and accepted in this window. */
    private int $accepted = 0;

    /** Bytes refused in this window for exceeding the quota. */
    private int $refused = 0;

    /** Bytes accepted in the window before this one. */
    private int $lastAccepted = 0;

    /** When the first accepted part of this window was sent. */
    private float $firstAccepted = INF;

    /** Next moment a part may start. */
    private float $nextSlot = 0.0;

    /** Next moment a refusal may slow down the pace. */
    private float $nextSlowdown = 0.0;

    private int $floods = 0;

    /**
     * @param float $maxBurst how much faster than the average a window may be spent
     */
    public function __construct(private readonly Runtime $runtime, private readonly float $maxBurst = self::DOWNLOAD_BURST)
    {
        $this->burst = $maxBurst;
    }

    /**
     * Wait until a part of $bytes may be sent. It has to be reported with
     * {@see delivered()}, {@see flooded()} or {@see released()} afterwards.
     *
     * @return float the time the part is sent at
     */
    public function acquire(int $bytes): float
    {
        while (true) {
            $now = microtime(true);
            if ($now >= $this->windowStart + self::WINDOW) {
                $this->openWindow($now);
            }

            $until = $this->nextSlot;
            if ($this->used > 0 && $this->used + $bytes > $this->quota) {
                $until = max($until, $this->windowStart + self::WINDOW);
            }

            if ($now + 0.001 >= $until) {
                $this->used += $bytes;
                $time = $bytes / ($this->rate() * $this->burst);
                $this->nextSlot = max($now - self::CATCH_UP * $time, $this->nextSlot) + $time;

                return $now;
            }

            // In short steps: the window may turn out to end earlier or later.
            $this->runtime->sleep(max(0.001, min(0.05, $until - $now)));
        }
    }

    /**
     * A part was delivered.
     */
    public function delivered(int $bytes, float $sentAt): void
    {
        if ($sentAt >= $this->openedAt) {
            $this->accepted += $bytes;
            $this->firstAccepted = min($this->firstAccepted, $sentAt);
        }
    }

    /**
     * A part was given up or failed for another reason than the quota.
     */
    public function released(int $bytes, float $sentAt): void
    {
        if ($sentAt >= $this->openedAt) {
            $this->used = max(0, $this->used - $bytes);
        }
    }

    /**
     * The server refused a part, asking to wait $seconds.
     *
     * @return float when to send it again
     */
    public function flooded(int $bytes, float $sentAt, float $seconds): float
    {
        $now = microtime(true);
        $this->floods++;
        $this->released($bytes, $sentAt);

        if ($seconds > self::WINDOW) {
            return $now + $seconds; // not the quota of a window
        }

        if ($sentAt < $this->openedAt) {
            return $now; // from the window before: the new one takes it
        }

        if ($sentAt < $this->firstAccepted) {
            // Nothing sent before it was accepted: the server's last window
            // hadn't ended yet, so the new one began later than assumed.
            $this->windowStart = max($this->windowStart, $sentAt);
            if ($seconds > self::WAIT_SLACK) {
                $this->nextSlot = max($this->nextSlot, $now + $seconds - self::WAIT_SLACK);
            }

            return $now + 0.05;
        }

        $this->refused += $bytes;
        $end = max($now, $this->windowStart + self::WINDOW);
        if ($this->used + $bytes > $this->quota) {
            return $end; // used up: only the next window takes it
        }

        // Refused with quota left: too fast, or the quota is lower. A window that
        // isn't used up is lost, so don't wait for the full seconds.
        // Many parts may be refused at once: that is one event.
        if ($now >= $this->nextSlowdown && $this->used < 0.9 * $this->quota) {
            $this->nextSlowdown = $now + 1.0;
            $this->burst = max(self::MIN_BURST, $this->burst * 0.98);
        }

        return min($end, $now + self::RETRY);
    }

    /**
     * Bytes/s accepted lately.
     */
    public function measuredRate(): float
    {
        return $this->lastAccepted > 0
            ? $this->lastAccepted / self::WINDOW
            : $this->accepted / max(0.25, microtime(true) - $this->windowStart);
    }

    public function floods(): int
    {
        return $this->floods;
    }

    /**
     * Average bytes/s the quota allows.
     */
    public function rate(): float
    {
        return $this->quota / self::WINDOW;
    }

    /**
     * Begin a new window, and learn from the one that ended.
     */
    private function openWindow(float $now): void
    {
        if ($this->refused > self::HEAVY * ($this->refused + $this->accepted)) {
            $this->quota = max(0.5 * $this->quota, min($this->quota, 1.05 * $this->accepted));
        } elseif ($this->refused === 0 && $this->accepted > 0.95 * $this->quota) {
            // All of it was accepted. Asking for a little more costs nothing:
            // what is refused at the end of a window would have to wait anyway.
            $this->quota *= 1 + $this->growth;
            $this->growth = min(self::MAX_GROWTH, 2 * $this->growth);
        }
        if ($this->refused > 0) {
            $this->growth = $this->rate() < self::KNOWN_LIMIT ? self::MAX_GROWTH : self::GROWTH;
        } else {
            $this->burst = min($this->maxBurst, $this->burst * 1.01);
        }

        $this->lastAccepted = $now - $this->windowStart < 2 * self::WINDOW ? $this->accepted : 0;
        $this->windowStart = $this->openedAt = $now;
        $this->used = $this->accepted = $this->refused = 0;
        $this->firstAccepted = INF;
    }
}
