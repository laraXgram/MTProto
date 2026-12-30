<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Core;

use LaraGram\MTProto\Exceptions\MTProtoException;
use LaraGram\MTProto\Transfer\FlowControl;

final class MediaConnectionPool
{
    /** Hard ceiling on media sockets per DC, regardless of config. */
    public const MAX_SOCKETS = 16;

    private Client $home;

    /** Configured default socket count. */
    private int $defaultCount;

    /**
     * Live media sockets, keyed by base DC id.
     * @var array<int, list<Client>>
     */
    private array $sockets = [];

    /** @var array<string, FlowControl> quota per direction */
    private array $flows = [];

    public function __construct(Client $home, array $options = [])
    {
        $this->home = $home;

        $count = (int) ($options['media_sockets'] ?? 4);
        $this->defaultCount = max(1, min(self::MAX_SOCKETS, $count));
    }

    /**
     * The quota all transfers of this client share. Telegram counts downloads
     * and uploads separately.
     *
     * @param 'download'|'upload' $direction
     */
    public function flow(string $direction): FlowControl
    {
        return $this->flows[$direction] ??= new FlowControl(
            $this->home->getRuntime(),
            $direction === 'upload' ? FlowControl::UPLOAD_BURST : FlowControl::DOWNLOAD_BURST,
        );
    }

    /**
     * Return up to $want concurrent-capable clients for $dcId, minting and
     * caching them on first use. Must be called from inside a coroutine
     * container (it opens sockets and starts pumps).
     *
     * @return list<Client> Always at least one client.
     */
    public function sockets(int $dcId, ?int $want = null): array
    {
        $dcId = DataCenter::getBaseDcId($dcId);
        $want = max(1, min(self::MAX_SOCKETS, $want ?? $this->defaultCount));

        if (isset($this->sockets[$dcId]) && count($this->sockets[$dcId]) >= $want) {
            return array_slice($this->sockets[$dcId], 0, $want);
        }

        $sameDc = $dcId === $this->home->getDcId();
        $logger = $this->home->getLogger();

        // The home connection stays out of transfers: its endpoint has a small
        // receive window (about 1 MB/s far from the DC), and parts queued on it
        // would delay every other call and update.
        $existing = $this->sockets[$dcId] ?? [];

        $exported = null;
        $exportAuth = function () use (&$exported, $dcId): array {
            if ($exported === null) {
                $this->home->pool()->connection($dcId);
                $exported = $this->home->invokeRaw('auth.exportAuthorization', ['dc_id' => $dcId]);
                if (!is_array($exported) || !isset($exported['id'], $exported['bytes'])) {
                    throw new MTProtoException("auth.exportAuthorization for DC{$dcId} returned no credentials");
                }
            }
            return $exported;
        };

        $errors = [];
        $reExports = 0;

        $session = $this->home->getSession();
        while (count($existing) < $want) {
            try {
                if ($sameDc) {
                    $socket = $this->home->cloneForMedia(
                        $dcId,
                        $session->getAuthKey(),
                        $session->getServerSalt(),
                        $session->getTimeDelta(),
                    );
                    $socket->connect('media');
                    $socket->startPump();
                } else {
                    $auth = $exportAuth();
                    $socket = $this->home->cloneForDc($dcId, ['use_pump' => true, 'media' => true]);
                    $socket->connect("media.dc{$dcId}." . count($existing));
                    $socket->startPump();
                    $socket->invokeRaw('auth.importAuthorization', [
                        'id' => $auth['id'],
                        'bytes' => $auth['bytes'],
                    ]);
                }

                $existing[] = $socket;
            } catch (\Throwable $e) {
                $msg = $e->getMessage();

                if (!$sameDc && str_contains($msg, 'AUTH_BYTES_INVALID') && ++$reExports <= 2) {
                    $exported = null;
                    continue;
                }

                $errors[] = $e;
                $logger?->warning('MediaConnectionPool: extra socket to DC' . $dcId . " failed: {$msg}");
                if (count($errors) >= $want || str_contains($msg, 'FLOOD') || str_contains($msg, '-429')) {
                    break;
                }
            }
        }

        if ($existing === [] && $sameDc && $this->home->supportsConcurrentInvoke()) {
            $logger?->warning("MediaConnectionPool: no media socket to DC{$dcId}, using the home connection");
            return [$this->home]; // not remembered: the next transfer tries again
        }

        if ($existing === []) {
            $first = $errors === [] ? null : reset($errors);
            throw new MTProtoException(
                "Failed to open any media socket to DC{$dcId}" . ($first !== null ? ": {$first->getMessage()}" : ''),
                0,
                $first,
            );
        }

        if ($errors !== []) {
            $logger?->warning(
                'MediaConnectionPool: ' . count($errors) . " socket(s) failed for DC{$dcId}; continuing with " . count($existing)
            );
        }

        $logger?->info(sprintf(
            'MediaConnectionPool: %d socket(s) live for DC%d (wanted %d%s)',
            count($existing),
            $dcId,
            $want,
            $sameDc ? '' : ', cross-DC',
        ));

        $this->sockets[$dcId] = $existing;

        return array_slice($existing, 0, $want);
    }

    /**
     * Number of live media sockets currently open to a DC.
     */
    public function countFor(int $dcId): int
    {
        return count($this->sockets[DataCenter::getBaseDcId($dcId)] ?? []);
    }

    /**
     * Close and drop every media socket.
     */
    public function closeAll(): void
    {
        foreach ($this->sockets as $list) {
            foreach ($list as $socket) {
                if ($socket === $this->home) {
                    continue; // home is owned by the caller, never close it here
                }
                try {
                    $socket->disconnect();
                } catch (\Throwable) {
                }
            }
        }

        $this->sockets = [];
    }
}
