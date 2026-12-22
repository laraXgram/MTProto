<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Updates;

use LaraGram\MTProto\Contracts\SessionInterface;
use LaraGram\MTProto\Contracts\Store;
use LaraGram\MTProto\Store\FileStore;

class UpdateState
{
    /** Records the channel pts are spread over when they are stored apart. */
    private const CHANNEL_SHARDS = 64;

    /** Common message-box state */
    private int $pts = 0;
    private int $qts = 0;
    private int $date = 0;
    private int $seq = 0;

    /** @var array<int, array<int, int>> Per-channel pts: shard -> channel_id -> pts */
    private array $channelPts = [];

    /** Whether this state has been initialised from the server */
    private bool $initialised = false;

    /** The common state as it was last saved, null when it has to be written anyway. */
    private ?array $saved = null;

    /** @var array<int, true> shards with a channel pts that is not saved yet */
    private array $changedShards = [];

    /** Backing blob store and the key this state lives under. */
    private Store $store;
    private string $storeKey;

    /**
     * @param Store|null $store
     * @param bool $splitChannels store the channel pts apart from the common state, in several records, so an
     *        update doesn't write those of every channel again: for a store where writing a small record is cheap
     */
    public function __construct(
        string                           $sessionDir,
        string                           $sessionName,
        ?\LaraGram\Filesystem\Filesystem $files = null,
        ?Store                           $store = null,
        private readonly bool            $splitChannels = false,
    )
    {
        $this->store = $store ?? new FileStore($sessionDir, '_updates.json', $files);
        $this->storeKey = $sessionName;
        $this->load();
    }

    public function getPts(): int
    {
        return $this->pts;
    }

    public function getQts(): int
    {
        return $this->qts;
    }

    public function getDate(): int
    {
        return $this->date;
    }

    public function getSeq(): int
    {
        return $this->seq;
    }

    public function isInitialised(): bool
    {
        return $this->initialised;
    }

    public function setPts(int $pts): void
    {
        $this->pts = $pts;
    }

    public function setQts(int $qts): void
    {
        $this->qts = $qts;
    }

    public function setDate(int $date): void
    {
        $this->date = $date;
    }

    public function setSeq(int $seq): void
    {
        $this->seq = $seq;
    }

    public function setInitialised(bool $v = true): void
    {
        $this->initialised = $v;
    }

    /**
     * Bulk-set common state from an updates.State response.
     */
    public function applyState(array $state): void
    {
        $this->pts = $state['pts'] ?? $this->pts;
        $this->qts = $state['qts'] ?? $this->qts;
        $this->date = $state['date'] ?? $this->date;
        $this->seq = $state['seq'] ?? $this->seq;
        $this->initialised = true;
    }

    public function getChannelPts(int $channelId): int
    {
        return $this->channelPts[$channelId % self::CHANNEL_SHARDS][$channelId] ?? 0;
    }

    public function setChannelPts(int $channelId, int $pts): void
    {
        $shard = $channelId % self::CHANNEL_SHARDS;
        if (($this->channelPts[$shard][$channelId] ?? null) === $pts) {
            return;
        }
        $this->channelPts[$shard][$channelId] = $pts;
        $this->changedShards[$shard] = true;
    }

    public function getAllChannelPts(): array
    {
        $all = [];
        foreach ($this->channelPts as $pts) {
            $all += $pts;
        }

        return $all;
    }

    /**
     * Check pts gap for common message box.
     *
     * @return int
     */
    public function checkPtsGap(int $newPts, int $ptsCount): int
    {
        if ($this->pts === 0) {
            return 0;
        }
        return ($this->pts + $ptsCount) - $newPts;
    }

    /**
     * Check qts gap.
     */
    public function checkQtsGap(int $newQts): int
    {
        if ($this->qts === 0) {
            return 0;
        }
        return ($this->qts + 1) - $newQts;
    }

    /**
     * Check seq gap for container ordering.
     *
     * @return int
     */
    public function checkSeqGap(int $newSeq): int
    {
        if ($this->seq === 0 || $newSeq === 0) {
            return 0; // seq=0 means no ordering info
        }
        return ($this->seq + 1) - $newSeq;
    }

    /**
     * Check channel pts gap.
     *
     * @return int
     */
    public function checkChannelPtsGap(int $channelId, int $newPts, int $ptsCount): int
    {
        $current = $this->getChannelPts($channelId);
        if ($current === 0) {
            return 0;
        }
        return ($current + $ptsCount) - $newPts;
    }

    /**
     * Store what changed since the state was last saved.
     */
    public function save(): void
    {
        $data = $this->toArray() + ['initialised' => $this->initialised];
        $commonChanged = $data !== $this->saved;
        if (!$commonChanged && $this->changedShards === []) {
            return;
        }

        // writing may yield: what changes meanwhile is left to the next save
        $shards = $this->changedShards;
        $this->changedShards = [];
        $this->saved = $data;

        try {
            if ($this->splitChannels) {
                // the shards go first: until the common state is written without them, its own channel pts count
                foreach ($shards as $shard => $_) {
                    $this->store->put($this->storeKey . ':' . $shard, json_encode($this->channelPts[$shard] ?? []));
                }
            } else {
                $data['channel_pts'] = $this->getAllChannelPts();
            }
            if ($commonChanged || !$this->splitChannels) {
                $this->store->put($this->storeKey, json_encode($data + ['updated_at' => time()]));
            }
        } catch (\Throwable $e) {
            $this->changedShards += $shards;
            $this->saved = null;
            throw $e;
        }
    }

    /**
     * The channel pts stored apart, unless the common state holds them: then
     * it was written later, by a version or with an option that keeps all
     * together, and they are split with the next save.
     *
     * @param array<string, mixed> $data the stored common state
     */
    private function loadChannelPts(array $data): void
    {
        $this->channelPts = [];
        foreach ($data['channel_pts'] ?? [] as $channelId => $pts) {
            $this->channelPts[$channelId % self::CHANNEL_SHARDS][$channelId] = $pts;
        }
        if (!$this->splitChannels) {
            return;
        }
        if (isset($data['channel_pts'])) {
            // every shard: one left from before may hold older values
            $this->changedShards = array_fill_keys(range(0, self::CHANNEL_SHARDS - 1), true);

            return;
        }
        for ($shard = 0; $shard < self::CHANNEL_SHARDS; $shard++) {
            $json = $this->store->get($this->storeKey . ':' . $shard);
            $pts = $json === null ? null : json_decode($json, true);
            if (is_array($pts)) {
                $this->channelPts[$shard] = $pts;
            }
        }
    }

    public function load(): void
    {
        $json = $this->store->get($this->storeKey);
        if ($json === null) {
            return;
        }

        \LaraGram\MTProto\Store\EncryptedStore::refuseIfEncrypted($json, "update state of session '{$this->storeKey}'");
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return;
        }

        $this->pts = $data['pts'] ?? 0;
        $this->qts = $data['qts'] ?? 0;
        $this->date = $data['date'] ?? 0;
        $this->seq = $data['seq'] ?? 0;
        $this->initialised = $data['initialised'] ?? false;
        $this->loadChannelPts($data);
    }

    /**
     * Export current state as array (useful for logging / debugging).
     */
    public function toArray(): array
    {
        return [
            'pts' => $this->pts,
            'qts' => $this->qts,
            'date' => $this->date,
            'seq' => $this->seq,
        ];
    }
}
