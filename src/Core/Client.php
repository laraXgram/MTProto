<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Core;

use LaraGram\MTProto\Auth\AuthKeyGenerator;
use LaraGram\MTProto\Contracts\ConnectionInterface;
use LaraGram\MTProto\Contracts\CryptoInterface;
use LaraGram\MTProto\Contracts\RateLimiterInterface;
use LaraGram\MTProto\Contracts\SessionInterface;
use LaraGram\MTProto\Contracts\TransportInterface;
use LaraGram\MTProto\Crypto\NativeCrypto;
use LaraGram\MTProto\Driver\Sync\SyncConnection;
use LaraGram\MTProto\Exceptions\MTProtoException;
use LaraGram\MTProto\Rpc\RPCHandler;
use LaraGram\MTProto\Rpc\MessagePump;
use LaraGram\MTProto\Runtime\Contracts\Runtime;
use LaraGram\MTProto\Runtime\SwooleRuntime;
use LaraGram\Filesystem\Filesystem;
use LaraGram\Filesystem\Mime\MimeTypes;
use LaraGram\MTProto\Foundation\FileId;
use LaraGram\MTProto\Foundation\FileUploader;
use LaraGram\MTProto\Foundation\InputMedia;
use LaraGram\Log\LoggerInterface;
use LaraGram\MTProto\Session\FileSession;
use LaraGram\MTProto\TL\TLParser;
use LaraGram\MTProto\Generated\ClientMethods;
use LaraGram\MTProto\Core\Concerns\ManagesChats;
use LaraGram\MTProto\Core\Concerns\IteratesChats;
use LaraGram\MTProto\Core\Concerns\HandlesEngagement;
use LaraGram\MTProto\Core\Concerns\HandlesStories;
use LaraGram\MTProto\Core\Concerns\HandlesStars;
use LaraGram\MTProto\Core\Concerns\HandlesDrafts;
use LaraGram\MTProto\Core\Concerns\DownloadsMedia;
use LaraGram\MTProto\Core\Concerns\MessagingExtras;
use LaraGram\MTProto\Entities\EntityParser;
use LaraGram\MTProto\Core\Concerns\HandlesAgent;
use LaraGram\MTProto\Core\Concerns\HandlesFeed;
use LaraGram\MTProto\Core\Concerns\HandlesWallet;
use LaraGram\MTProto\Core\Concerns\HandlesWidgets;
use LaraGram\MTProto\Core\Concerns\InteractsWithBots;
use LaraGram\MTProto\Core\Concerns\ManagesProfile;
use LaraGram\MTProto\Core\Concerns\BotControls;
use LaraGram\MTProto\Core\Concerns\PremiumFeatures;
use LaraGram\MTProto\Core\Concerns\ManagesForum;
use LaraGram\MTProto\Core\Concerns\HandlesTakeout;
use LaraGram\MTProto\Core\Concerns\HandlesSecretChats;
use LaraGram\MTProto\Core\Concerns\ManagesCommunities;
use LaraGram\MTProto\Core\Concerns\HandlesEphemeral;
use LaraGram\MTProto\Transport\AbridgedTransport;
use LaraGram\MTProto\Transport\FakeTlsConnection;
use LaraGram\MTProto\Transport\IntermediatePaddedTransport;
use LaraGram\MTProto\Transport\ObfuscatedConnection;
use LaraGram\MTProto\Transport\ProxySettings;

/**
 * @mixin \LaraGram\MTProto\Generated\ClientIdeHelper
 */
class Client
{
    use ClientMethods;
    use ManagesChats;
    use IteratesChats;
    use HandlesEngagement;
    use HandlesStories;
    use HandlesStars;
    use HandlesDrafts;
    use DownloadsMedia;
    use MessagingExtras;
    use ManagesProfile;
    use BotControls;
    use PremiumFeatures;
    use ManagesForum;
    use HandlesTakeout;
    use HandlesSecretChats;
    use ManagesCommunities;
    use HandlesEphemeral;
    use InteractsWithBots;
    use HandlesAgent;
    use HandlesFeed;
    use HandlesWallet;
    use HandlesWidgets;

    public const VERSION = '0.10.0';
    public const LAYER = \LaraGram\MTProto\TL\SchemaSource::DEFAULT_LAYER;

    private ConnectionInterface $connection;
    private TransportInterface $transport;
    private CryptoInterface $crypto;
    private bool $obfuscated = false;
    private string $protocolTag = '';
    private ?ProxySettings $proxy = null;
    private SessionInterface $session;
    private ?RPCHandler $rpc = null;
    private ?MessagePump $pump = null;

    /** @var callable(bool): void|null Handed to every pump; see {@see onConnectionState()}. */
    private $connectionStateHandler = null;
    private ?TLParser $tlParser = null;
    private ?PeerDatabase $peerDb = null;

    /** disconnect() was called: calls in flight are not retried. */
    private bool $disconnectedByCaller = false;
    private ?\LaraGram\MTProto\Contracts\Store $peerStore = null;
    private ?\LaraGram\MTProto\Contracts\Store $sessionStore = null;
    private ?\LaraGram\MTProto\Contracts\Store $stateStore = null;
    private ?PeerResolver $peerResolver = null;
    private ?ParamPreprocessor $paramPreprocessor = null;

    private int $apiId;
    private string $apiHash;
    private ?DeviceProfile $deviceProfile = null;
    private ?MimeTypes $mimeTypes = null;
    private ?RateLimiterInterface $rateLimiter = null;
    private bool $rateLimitEnabled = false;
    private ?HumanPacer $humanPacer = null;
    /** @var array<string, array{rate?: float, capacity?: float}> */
    private array $rateLimits = [];
    private int $dcId = 2;
    private bool $testMode = false;
    private bool $ipv6 = false;
    private float $timeout = 10.0;
    private string $sessionDir = './sessions';
    private int $layer = self::LAYER;
    private bool $splitUpdateState = false;
    private bool $floodSleep = true;
    private int $floodSleepLimit = 60;
    private int $maxRetries = 5;
    private bool $usePump = false;
    private bool $primePeerCache = true;
    private bool $autoMigrate = true;
    private ?LoggerInterface $logger;
    private Filesystem $files;
    private ?Runtime $runtime;

    private bool $connected = false;
    private string $sessionName = '';

    /** True when the current session's auth key was freshly generated this connect (vs loaded). */
    private bool $freshAuthKey = false;

    /** Raw constructor options, retained so {@see cloneForDc} can mint siblings. */
    private array $options = [];

    /** Lazily-built cross-DC connection pool (P3.3). */
    private ?ConnectionPool $pool = null;

    /** Lazily-built per-DC media socket pool for parallel transfer. */
    private ?MediaConnectionPool $mediaPool = null;

    /** Portable session string (see {@see authString()} / {@see AuthString}), if given. */
    private ?string $authString = null;

    /** Encrypts session state at rest and decrypts encrypted auth strings, when a session key is set. */
    private ?\LaraGram\Encryption\Encrypter $sessionEncrypter = null;

    /** Exclusive lock on the session (see {@see lockSession()}). */
    private ?\LaraGram\MTProto\Session\SessionLock $sessionLock = null;

    /**
     * @param int $apiId Telegram API ID
     * @param string $apiHash Telegram API Hash
     * @param array $options {
     * @type int $dc_id Initial DC (default 2)
     * @type bool $test_mode Use test servers
     * @type bool $ipv6 Use IPv6
     * @type float $timeout Connection timeout
     * @type string $session_dir Directory for session files
     * @type int $layer MTProto API layer (default: the compiled layer, {@see compiledLayer()})
     * @type bool $split_update_state Keep the update state of channels in records of their own in `state_store`, for a
     *       store where writing a small record is cheap (default false)
     * @type bool $flood_sleep Auto-sleep & retry on FLOOD_WAIT (default true)
     * @type int $flood_sleep_limit Max FLOOD_WAIT seconds to wait before rethrowing (default 60)
     * @type bool $prime_peer_cache Load the dialog list into the peer cache when the pump starts (default true)
     * @type PeerDatabase $peer_database The peer cache to use instead of one kept in the session directory
     * @type int $max_retries Max retries for transient/migrate errors (default 5)
     * @type array $dc_addresses Per-DC endpoint overrides: [dcId => 'host:port'|[host, port]]
     * @type bool $media Connect to the DC's media-only endpoint when known (media sockets)
     * @type bool $lock Hold an exclusive per-session lock while connected (default true)
     * @type float $lock_wait Seconds to wait for another process to release the session (default 5)
     * @type string $auth_string Portable session string to log in with (see {@see authString()})
     * @type string $session_key Encrypt session state at rest (and decrypt encrypted auth strings)
     * @type ConnectionInterface $connection Custom connection driver
     * @type TransportInterface $transport Custom transport
     * @type CryptoInterface $crypto Custom crypto
     * }
     */
    public function __construct(int $apiId, string $apiHash, array $options = [])
    {
        $this->options = $options;
        $this->apiId = $apiId;
        $this->apiHash = $apiHash;
        $this->deviceProfile = ($options['device'] ?? null) instanceof DeviceProfile
            ? $options['device']
            : DeviceProfile::resolve(is_array($options['device'] ?? null) ? $options['device'] : []);
        $this->rateLimiter = $options['rate_limiter'] ?? null;
        $this->rateLimits = (array)($options['rate_limits'] ?? []);
        $this->rateLimitEnabled = (bool)($this->rateLimits['enabled'] ?? ($this->rateLimiter !== null));
        $this->humanPacer = ($options['human_pacer'] ?? null) instanceof HumanPacer
            ? $options['human_pacer']
            : new HumanPacer((array)($options['pacing'] ?? []));
        $this->dcId = $options['dc_id'] ?? 2;
        $this->testMode = $options['test_mode'] ?? false;
        $this->ipv6 = $options['ipv6'] ?? false;
        $this->timeout = $options['timeout'] ?? 10.0;
        $this->sessionDir = $options['session_dir'] ?? './sessions';
        $this->layer = (int)($options['layer'] ?? self::compiledLayer());
        $this->splitUpdateState = (bool)($options['split_update_state'] ?? false);
        $this->floodSleep = (bool)($options['flood_sleep'] ?? true);
        $this->floodSleepLimit = (int)($options['flood_sleep_limit'] ?? 60);
        $this->maxRetries = (int)($options['max_retries'] ?? 5);
        $this->usePump = (bool)($options['use_pump'] ?? false);
        $this->primePeerCache = (bool)($options['prime_peer_cache'] ?? true);
        $this->autoMigrate = (bool)($options['auto_migrate'] ?? true);
        $this->logger = $options['logger'] ?? $this->resolveDefaultLogger();
        $this->files = $options['files'] ?? new Filesystem();
        $this->runtime = $options['runtime'] ?? null;

        $this->transport = $options['transport'] ?? new AbridgedTransport();
        $this->crypto = $options['crypto'] ?? (\LaraGram\MTProto\Crypto\FfiIgeCrypto::isSupported()
            ? new \LaraGram\MTProto\Crypto\FfiIgeCrypto()
            : new NativeCrypto());
        $this->obfuscated = (bool)($options['obfuscated'] ?? false);
        $this->protocolTag = (string)($options['protocol_tag'] ?? ObfuscatedConnection::TAG_ABRIDGED);
        $this->proxy = ($options['proxy'] ?? null) instanceof ProxySettings ? $options['proxy'] : null;
        $this->peerStore = ($options['peer_store'] ?? null) instanceof \LaraGram\MTProto\Contracts\Store
            ? $options['peer_store']
            : null;
        $this->sessionStore = ($options['session_store'] ?? null) instanceof \LaraGram\MTProto\Contracts\Store
            ? $options['session_store']
            : null;
        $this->stateStore = ($options['state_store'] ?? null) instanceof \LaraGram\MTProto\Contracts\Store
            ? $options['state_store']
            : null;
        $this->authString = is_string($options['auth_string'] ?? null) && $options['auth_string'] !== ''
            ? $options['auth_string']
            : null;

        if (is_string($options['session_key'] ?? null) && $options['session_key'] !== '') {
            $this->sessionEncrypter = \LaraGram\MTProto\Store\EncryptedStore::encrypter($options['session_key']);
            $this->peerStore = $this->encryptStore($this->peerStore, '.peers');
            $this->sessionStore = $this->encryptStore($this->sessionStore, '.session');
            $this->stateStore = $this->encryptStore($this->stateStore, '_updates.json');
        }

        if ($this->proxy !== null) {
            $this->obfuscated = true;

            if ($this->proxy->isPadded() || $this->proxy->isFakeTls()) {
                $this->transport = new IntermediatePaddedTransport();
                $this->protocolTag = ObfuscatedConnection::TAG_PADDED;
            }
        }

        $this->connection = $options['connection'] ?? $this->makeConnection();
    }

    /**
     * Build a fresh transport connection, wrapping it in the obfuscated2 CTR
     * layer when enabled. Centralises connection creation so every
     * reconnect/DC-switch path gets the same obfuscation treatment.
     */
    private function makeConnection(): ConnectionInterface
    {
        $connection = new SyncConnection();

        if ($this->proxy !== null && $this->proxy->isFakeTls()) {
            $connection = new FakeTlsConnection(
                $connection,
                $this->crypto,
                $this->proxy->secret(),
                $this->proxy->domain(),
            );
        }

        if ($this->obfuscated) {
            return new ObfuscatedConnection(
                $connection,
                $this->crypto,
                $this->protocolTag,
                $this->proxy?->secret(),
                $this->proxy !== null ? $this->dcId : null,
            );
        }

        return $connection;
    }

    /**
     * Connect to Telegram using an existing (or fresh) session.
     *
     * @param string $sessionName
     * @return bool
     */
    public function connect(string $sessionName = 'default'): bool
    {
        if ($this->connected) {
            $this->disconnect();
        }
        $this->disconnectedByCaller = false;

        $this->sessionName = $sessionName;
        $this->freshAuthKey = false;

        $this->files->ensureDirectoryExists($this->sessionDir, 0700);

        if (($this->options['lock'] ?? true) !== false) {
            $this->sessionLock?->release();
            $this->sessionLock = \LaraGram\MTProto\Session\SessionLock::acquire(
                $this->sessionDir,
                $sessionName,
                (float) ($this->options['lock_wait'] ?? 5.0),
            );
        }

        $this->session = $this->makeSession($sessionName);

        $storedDc = $this->session->getDcId();
        if ($this->session->getAuthKey() !== null && $storedDc >= 1 && $storedDc <= 5) {
            $this->dcId = $storedDc;
        }

        $this->peerDb = ($this->options['peer_database'] ?? null) instanceof PeerDatabase
            ? $this->options['peer_database']
            : new PeerDatabase($this->sessionDir, $sessionName, $this->files, $this->peerStore);

        $this->connectTcp();

        if ($this->session->getAuthKey() === null) {
            $this->generateAuthKey();
        } else {
            $this->session->regenerateSessionId();
        }

        $this->connected = true;

        return $this->session->getAuthKey() !== null;
    }

    /**
     * Disconnect and persist session.
     */
    public function disconnect(): void
    {
        $this->disconnectedByCaller = true;
        if (!$this->connected) {
            return;
        }

        try {
            $this->session->save();
        } catch (\Throwable) {
        }
        try {
            $this->peerDb?->save();
        } catch (\Throwable) {
        }
        try {
            $this->pump?->stop();
        } catch (\Throwable) {
        }
        try {
            $this->pool?->closeAll();
        } catch (\Throwable) {
        }
        try {
            $this->mediaPool?->closeAll();
        } catch (\Throwable) {
        }
        try {
            $this->connection->disconnect();
        } catch (\Throwable) {
        }

        $this->rpc = null;
        $this->pump = null;
        $this->peerResolver = null;
        $this->paramPreprocessor = null;
        $this->resetNamespaces();
        $this->connected = false;

        $this->sessionLock?->release();
        $this->sessionLock = null;
    }

    /**
     * Create a new TCP connection reusing the existing auth key.
     */
    public function reconnect(): void
    {
        $this->connection = $this->makeConnection();
        $this->connectTcp();

        $this->session->regenerateSessionId();

        $this->rpc = null;
        $this->pump = null;
        $this->peerResolver = null;
        $this->paramPreprocessor = null;
        $this->resetNamespaces();
    }

    /**
     * Switch to another DC (called automatically on PHONE_MIGRATE etc.).
     */
    public function switchDc(int $newDcId): void
    {
        if (!DataCenter::isValidDcId($newDcId)) {
            throw new MTProtoException("Invalid DC: {$newDcId}");
        }

        try {
            $this->pump?->stop();
        } catch (\Throwable) {
        }
        try {
            $this->connection->disconnect();
        } catch (\Throwable) {
        }

        $this->rpc = null;
        $this->pump = null;
        $this->peerResolver = null;
        $this->paramPreprocessor = null;
        $this->resetNamespaces();
        $this->dcId = $newDcId;
        $this->freshAuthKey = false;

        $this->session = $this->makeSession($this->sessionName);

        $this->connection = $this->makeConnection();
        $this->connectTcp();

        if ($this->session->getAuthKey() === null || $this->session->getDcId() !== $newDcId) {
            $this->generateAuthKey();
        } else {
            $this->session->regenerateSessionId();
        }

        $this->session->setDcId($newDcId);
        $this->session->save();
    }

    /**
     * The cross-DC connection pool, lazily created on first use.
     */
    public function pool(): ConnectionPool
    {
        return $this->pool ??= new ConnectionPool($this, (array)($this->options['pool'] ?? []));
    }

    /**
     * Per-DC media socket pool for parallel file transfer, lazily created.
     */
    public function mediaPool(): MediaConnectionPool
    {
        return $this->mediaPool ??= new MediaConnectionPool($this, (array)($this->options['transfer'] ?? []));
    }

    /**
     * Return up to $want pump-enabled sockets to $dcId for parallel transfer.
     * Must be called from inside a coroutine container.
     *
     * @return list<self>
     */
    public function mediaSockets(int $dcId, ?int $want = null): array
    {
        return $this->mediaPool()->sockets($dcId, $want);
    }

    /**
     * True when the current session's auth key was freshly generated during the
     * last connect (rather than loaded from storage). The pool uses this to
     * decide whether a secondary DC still needs an `auth.importAuthorization`.
     */
    public function isFreshAuthKey(): bool
    {
        return $this->freshAuthKey;
    }

    /**
     * Whether RPCs can safely run concurrently on this connection. True only when
     * the multiplexing {@see MessagePump} is live on a coroutine-capable runtime,
     * the sync RPC path owns the socket per-call and must stay serial. Used by
     * {@see FileUploader} to decide between parallel and serial part uploads.
     */
    public function supportsConcurrentInvoke(): bool
    {
        return $this->pump !== null
            && $this->pump->isRunning()
            && $this->getRuntime()->isSupported();
    }

    /**
     * Mint a sibling client bound to a different DC, for the connection pool.
     *
     * @param array $overrides Option overrides applied last (e.g. use_pump).
     */
    public function cloneForDc(int $dcId, array $overrides = []): self
    {
        $opts = $this->options;

        $opts['dc_id'] = $dcId;
        unset($opts['connection']);
        $opts['transport'] = clone $this->transport;
        $opts['crypto'] = clone $this->crypto;
        $opts['obfuscated'] = $this->obfuscated;
        $opts['protocol_tag'] = $this->protocolTag;
        $opts['proxy'] = $this->proxy;
        $opts['device'] = $this->deviceProfile;
        $opts['rate_limiter'] = $this->rateLimiter;
        $opts['human_pacer'] = $this->humanPacer;
        $opts['runtime'] = $this->runtime;
        $opts['logger'] = $this->logger;
        $opts['files'] = $this->files;
        $opts['session_dir'] = $this->sessionDir;

        $opts['session_store'] = new \LaraGram\MTProto\Store\ArrayStore();

        $opts['auto_migrate'] = false;
        $opts['lock'] = false;

        return new self($this->apiId, $this->apiHash, array_merge($opts, $overrides));
    }

    /**
     * Mint a pump-enabled sibling that reuses a DC's existing auth key on its own
     * TCP socket - a "media socket" for parallel file transfer. The store
     * is pre-seeded with the shared auth key/salt so {@see connect()} skips the
     * handshake; the session_id is deliberately omitted so each socket gets its
     * own (distinct seqno space over the shared key).
     */
    public function cloneForMedia(int $dcId, string $authKey, ?string $serverSalt, int $timeDelta): self
    {
        $opts = $this->options;

        $opts['dc_id'] = $dcId;
        unset($opts['connection']);
        $opts['transport'] = clone $this->transport;
        $opts['crypto'] = clone $this->crypto;
        $opts['obfuscated'] = $this->obfuscated;
        $opts['protocol_tag'] = $this->protocolTag;
        $opts['proxy'] = $this->proxy;
        $opts['device'] = $this->deviceProfile;
        $opts['rate_limiter'] = $this->rateLimiter;
        $opts['human_pacer'] = $this->humanPacer;
        $opts['runtime'] = $this->runtime;
        $opts['logger'] = $this->logger;
        $opts['files'] = $this->files;
        $opts['session_dir'] = $this->sessionDir;
        $opts['use_pump'] = true;
        $opts['auto_migrate'] = false;
        $opts['media'] = true;
        $opts['lock'] = false;

        $store = new \LaraGram\MTProto\Store\ArrayStore();
        $store->put('media', json_encode([
            'auth_key' => base64_encode($authKey),
            'server_salt' => $serverSalt !== null ? base64_encode($serverSalt) : null,
            'dc_id' => $dcId,
            'time_delta' => $timeDelta,
        ]));
        $opts['session_store'] = $store;

        return new self($this->apiId, $this->apiHash, $opts);
    }

    /**
     * Call any Telegram API method.
     *
     * @param string $method
     * @param array $params
     * @return mixed
     * @throws MTProtoException
     */
    public function invoke(string $method, array $params = []): mixed
    {
        $this->ensureConnected();

        $params = $this->getPreprocessor()->process($method, $params);

        $result = $this->invokeRaw($method, $params);

        if ($this->peerDb !== null && is_array($result)) {
            $this->peerDb->cachePeersFromResponse($result);
            $this->peerDb->save();
        }

        return $result;
    }

    /**
     * Fetch the currently authenticated user.
     *
     * @return array
     */
    public function getMe(): array
    {
        $users = $this->invoke('users.getUsers', ['id' => [['_' => 'inputUserSelf']]]);

        return $users[0] ?? [];
    }

    /**
     * Prime the peer database from the account's dialog list.
     *
     * @param int $limit
     */
    public function primePeerCache(int $limit = 100): void
    {
        if ($this->peerDb === null || !$this->primePeerCache) {
            return;
        }

        try {
            $this->invoke('messages.getDialogs', [
                'offset_date' => 0,
                'offset_id' => 0,
                'offset_peer' => ['_' => 'inputPeerEmpty'],
                'limit' => $limit,
                'hash' => 0,
            ]);
        } catch (\Throwable $e) {
            $this->logger?->warning("Peer cache prime (messages.getDialogs) failed: {$e->getMessage()}");
        }
    }

    /**
     * Upload a local file and return its input file for media requests.
     *
     * @param callable|null $progress
     */
    public function uploadFile(string $path, ?string $fileName = null, ?callable $progress = null): array
    {
        return (new FileUploader($this, $this->files))->fromPath($path, $fileName, $progress);
    }

    /**
     * Upload raw bytes (same return shape as {@see uploadFile}).
     *
     * @param callable|null $progress
     */
    public function uploadBytes(string $contents, string $fileName, ?callable $progress = null): array
    {
        return (new FileUploader($this, $this->files))->fromString($contents, $fileName, $progress);
    }

    /**
     * Send an uploaded photo. Extra `messages.sendMedia` params (parse_mode,
     * reply_to, reply_markup, silent, …) pass through $params.
     */
    public function sendPhoto(string|int|array $peer, string $path, ?string $message = null, array $params = []): mixed
    {
        return $this->sendUploadedMedia(
            $peer,
            InputMedia::uploadedPhoto($this->uploadFile($path)),
            $message,
            $params,
        );
    }

    /**
     * Send an uploaded file as a document. Pass `file_name` in $params to
     * override the on-wire name.
     */
    public function sendDocument(string|int|array $peer, string $path, ?string $message = null, array $params = []): mixed
    {
        $name = $params['file_name'] ?? $this->files->basename($path);
        unset($params['file_name']);

        $media = InputMedia::uploadedDocument(
            $this->uploadFile($path, $name),
            $this->guessMimeType($path),
            [InputMedia::attrFilename($name)],
            forceFile: true,
        );

        return $this->sendUploadedMedia($peer, $media, $message, $params);
    }

    /**
     * Send an uploaded video. Recognised $params: duration, w, h.
     */
    public function sendVideo(string|int|array $peer, string $path, ?string $message = null, array $params = []): mixed
    {
        $name = $params['file_name'] ?? $this->files->basename($path);
        $duration = (int)($params['duration'] ?? 0);
        $w = (int)($params['w'] ?? 0);
        $h = (int)($params['h'] ?? 0);
        unset($params['file_name'], $params['duration'], $params['w'], $params['h']);

        $media = InputMedia::uploadedDocument(
            $this->uploadFile($path, $name),
            $this->guessMimeType($path) ?: 'video/mp4',
            [
                InputMedia::attrVideo($duration, $w, $h, supportsStreaming: true),
                InputMedia::attrFilename($name),
            ],
        );

        return $this->sendUploadedMedia($peer, $media, $message, $params);
    }

    /**
     * Send an uploaded audio track. Recognised $params: duration, title, performer.
     */
    public function sendAudio(string|int|array $peer, string $path, ?string $message = null, array $params = []): mixed
    {
        $name = $params['file_name'] ?? $this->files->basename($path);
        $attr = InputMedia::attrAudio(
            (int)($params['duration'] ?? 0),
            $params['title'] ?? null,
            $params['performer'] ?? null,
        );
        unset($params['file_name'], $params['duration'], $params['title'], $params['performer']);

        $media = InputMedia::uploadedDocument(
            $this->uploadFile($path, $name),
            $this->guessMimeType($path) ?: 'audio/mpeg',
            [$attr, InputMedia::attrFilename($name)],
        );

        return $this->sendUploadedMedia($peer, $media, $message, $params);
    }

    /**
     * Send an uploaded voice note (single audio attribute, voice flag set).
     */
    public function sendVoice(string|int|array $peer, string $path, ?string $message = null, array $params = []): mixed
    {
        $duration = (int)($params['duration'] ?? 0);
        unset($params['duration'], $params['file_name']);

        $media = InputMedia::uploadedDocument(
            $this->uploadFile($path),
            $this->guessMimeType($path) ?: 'audio/ogg',
            [InputMedia::attrAudio($duration, voice: true)],
        );

        return $this->sendUploadedMedia($peer, $media, $message, $params);
    }

    /**
     * Send an uploaded sticker (.webp, animated .tgs or video .webm). Recognised
     * $params: emoji (the sticker's alt emoji).
     */
    public function sendSticker(string|int|array $peer, string $path, array $params = []): mixed
    {
        $name = $this->files->basename($path);
        $emoji = (string)($params['emoji'] ?? '');
        unset($params['emoji'], $params['file_name']);

        $mime = match (strtolower($this->files->extension($path))) {
            'tgs' => 'application/x-tgsticker',
            'webm' => 'video/webm',
            default => 'image/webp',
        };

        $media = InputMedia::uploadedDocument(
            $this->uploadFile($path, $name),
            $mime,
            [
                ['_' => 'documentAttributeSticker', 'alt' => $emoji, 'stickerset' => ['_' => 'inputStickerSetEmpty']],
                InputMedia::attrFilename($name),
            ],
        );

        return $this->sendUploadedMedia($peer, $media, null, $params);
    }

    /**
     * Send an uploaded animation (GIF or silent MP4). Recognised $params:
     * duration, w, h.
     */
    public function sendAnimation(string|int|array $peer, string $path, ?string $message = null, array $params = []): mixed
    {
        $name = $params['file_name'] ?? $this->files->basename($path);
        $duration = (int)($params['duration'] ?? 0);
        $w = (int)($params['w'] ?? 0);
        $h = (int)($params['h'] ?? 0);
        unset($params['file_name'], $params['duration'], $params['w'], $params['h']);

        $mime = $this->guessMimeType($path) ?: 'video/mp4';
        $attributes = [InputMedia::attrAnimated(), InputMedia::attrFilename($name)];
        if ($mime !== 'image/gif') {
            array_unshift($attributes, InputMedia::attrVideo($duration, $w, $h));
        }

        $media = InputMedia::uploadedDocument($this->uploadFile($path, $name), $mime, $attributes);

        return $this->sendUploadedMedia($peer, $media, $message, $params);
    }

    /**
     * Send an uploaded round video message (square MP4). Recognised $params:
     * duration, length (the side in pixels).
     */
    public function sendVideoNote(string|int|array $peer, string $path, array $params = []): mixed
    {
        $duration = (int)($params['duration'] ?? 0);
        $length = (int)($params['length'] ?? 0);
        unset($params['duration'], $params['length'], $params['file_name']);

        $media = InputMedia::uploadedDocument(
            $this->uploadFile($path),
            'video/mp4',
            [InputMedia::attrVideo($duration, $length, $length, roundMessage: true)],
        );

        return $this->sendUploadedMedia($peer, $media, null, $params);
    }

    public function sendLocation(string|int|array $peer, float $lat, float $long, array $params = []): mixed
    {
        if (isset($params['period'])) {
            $media = InputMedia::geoLive(
                $lat,
                $long,
                (int)$params['period'],
                isset($params['heading']) ? (int)$params['heading'] : null,
                isset($params['proximity_notification_radius']) ? (int)$params['proximity_notification_radius'] : null,
                (bool)($params['stopped'] ?? false),
            );
            unset($params['period'], $params['heading'], $params['proximity_notification_radius'], $params['stopped']);
        } else {
            $media = InputMedia::geoPoint(
                $lat,
                $long,
                isset($params['accuracy_radius']) ? (int)$params['accuracy_radius'] : null,
            );
            unset($params['accuracy_radius']);
        }

        return $this->sendUploadedMedia($peer, $media, null, $params);
    }

    public function sendVenue(string|int|array $peer, float $lat, float $long, string $title, string $address, array $params = []): mixed
    {
        $media = InputMedia::venue(
            $lat,
            $long,
            $title,
            $address,
            (string)($params['provider'] ?? ''),
            (string)($params['venue_id'] ?? ''),
            (string)($params['venue_type'] ?? ''),
        );
        unset($params['provider'], $params['venue_id'], $params['venue_type']);

        return $this->sendUploadedMedia($peer, $media, null, $params);
    }

    public function sendContact(string|int|array $peer, string $phoneNumber, string $firstName, array $params = []): mixed
    {
        $media = InputMedia::contact(
            $phoneNumber,
            $firstName,
            (string)($params['last_name'] ?? ''),
            (string)($params['vcard'] ?? ''),
        );
        unset($params['last_name'], $params['vcard']);

        return $this->sendUploadedMedia($peer, $media, null, $params);
    }

    public function sendDice(string|int|array $peer, string $emoticon = '🎲', array $params = []): mixed
    {
        return $this->sendUploadedMedia($peer, InputMedia::dice($emoticon), null, $params);
    }

    /**
     * @param list<string> $answers
     */
    public function sendPoll(string|int|array $peer, string $question, array $answers, array $params = []): mixed
    {
        $media = InputMedia::poll(
            $question,
            $answers,
            (bool)($params['multiple_choice'] ?? false),
            (bool)($params['public_voters'] ?? false),
            isset($params['correct_answers']) ? (array)$params['correct_answers'] : null,
            isset($params['solution']) ? (string)$params['solution'] : null,
            isset($params['close_period']) ? (int)$params['close_period'] : null,
        );
        foreach (['open_answers', 'revoting_disabled', 'shuffle_answers', 'hide_results_until_close', 'subscribers_only'] as $flag) {
            if (!empty($params[$flag])) {
                $media['poll'][$flag] = true;
            }
            unset($params[$flag]);
        }
        if (isset($params['close_date'])) {
            $media['poll']['close_date'] = (int)$params['close_date'];
        }
        foreach (['multiple_choice', 'public_voters', 'correct_answers', 'solution', 'close_period', 'close_date'] as $k) {
            unset($params[$k]);
        }

        return $this->sendUploadedMedia($peer, $media, null, $params);
    }

    /**
     * Build and dispatch a messages.sendMedia for an already-built InputMedia.
     */
    private function sendUploadedMedia(string|int|array $peer, array $media, ?string $message, array $params): mixed
    {
        return $this->invoke('messages.sendMedia', array_merge([
            'peer' => $peer,
            'media' => $media,
            'message' => $message ?? '',
        ], $params));
    }

    /**
     * Send a pre-built `InputMedia*` constructor (e.g. from {@see InputMedia}).
     */
    public function sendMedia(string|int|array $peer, array $media, ?string $message = null, array $params = []): mixed
    {
        return $this->sendUploadedMedia($peer, $media, $message, $params);
    }

    /**
     * Resend already-stored media by a portable file_id (no re-upload).
     */
    public function sendMediaById(string|int|array $peer, string $fileId, ?string $message = null, array $params = []): mixed
    {
        return $this->sendUploadedMedia($peer, FileId::toInputMedia($fileId), $message, $params);
    }

    /**
     * Mint a portable file_id from a message/media/photo/document array so it can
     * be re-sent later with {@see sendMediaById()}.
     */
    public function fileId(array $media): string
    {
        // Accept a whole message - dig out its .media for convenience.
        if (($media['_'] ?? '') === 'message' && isset($media['media']) && is_array($media['media'])) {
            $media = $media['media'];
        }

        return FileId::fromMedia($media);
    }

    /**
     * Send a grouped album (`messages.sendMultiMedia`) of 2–10 items.
     */
    public function sendAlbum(string|int|array $peer, array $items, array $params = []): mixed
    {
        if (count($items) < 2 || count($items) > 10) {
            throw new MTProtoException('An album needs between 2 and 10 items');
        }

        $inputPeer = is_array($peer) ? $peer : ($this->getResolver()?->resolveInputPeer($peer) ?? $peer);
        $albumParseMode = $params['parse_mode'] ?? null;
        unset($params['parse_mode']);
        $multiMedia = [];

        foreach ($items as $item) {
            [$media, $caption] = $this->resolveAlbumItem($item);

            if (in_array($media['_'] ?? '', ['inputMediaUploadedPhoto', 'inputMediaUploadedDocument'], true)) {
                $uploaded = $this->invoke('messages.uploadMedia', ['peer' => $inputPeer, 'media' => $media]);
                $media = $this->toResendableMedia($uploaded);
            }

            $multiMedia[] = $this->albumEntry($media, $caption, is_array($item) ? $item : [], $albumParseMode);
        }

        return $this->invoke('messages.sendMultiMedia', array_merge([
            'peer' => $inputPeer,
            'multi_media' => $multiMedia,
        ], $params));
    }

    /**
     * Build one `inputSingleMedia`, formatting its caption. An item's own
     * `entities` or `parse_mode` win over the album's `parse_mode`.
     */
    private function albumEntry(array $media, ?string $caption, array $item, ?string $albumParseMode): array
    {
        $entry = [
            '_' => 'inputSingleMedia',
            'media' => $media,
            'random_id' => random_int(PHP_INT_MIN, PHP_INT_MAX),
            'message' => $caption ?? '',
        ];

        if (!empty($item['entities'])) {
            $entry['entities'] = $item['entities'];

            return $entry;
        }

        $parseMode = $item['parse_mode'] ?? $albumParseMode;
        if ($caption !== null && $parseMode !== null) {
            $parsed = (new EntityParser())->parse($caption, $parseMode);
            $entry['message'] = $parsed['text'];
            if ($parsed['entities'] !== []) {
                $entry['entities'] = $parsed['entities'];
            }
        }

        return $entry;
    }

    /**
     * Normalise one album item spec into `[InputMedia, caption]`.
     *
     * @return array{0: array, 1: string|null}
     */
    private function resolveAlbumItem(array|string $item): array
    {
        if (is_string($item)) {
            return [$this->autoInputMedia($item), null];
        }

        $caption = $item['caption'] ?? $item['message'] ?? null;

        if (isset($item['media']) && is_array($item['media'])) {
            return [$item['media'], $caption];
        }
        if (isset($item['file_id'])) {
            return [FileId::toInputMedia((string)$item['file_id']), $caption];
        }
        if (isset($item['path'])) {
            return [$this->autoInputMedia((string)$item['path'], (string)($item['type'] ?? ''), $item), $caption];
        }

        throw new MTProtoException('Album item needs one of: path, file_id, media');
    }

    /**
     * Upload a path and wrap it as photo, video, audio or document InputMedia
     * by type/mime. `$options` supplies duration, w, h, title and performer.
     */
    private function autoInputMedia(string $path, string $type = '', array $options = []): array
    {
        $mime = $this->guessMimeType($path);
        $isPhoto = $type === 'photo' || ($type === '' && str_starts_with($mime, 'image/') && $mime !== 'image/webp');

        if ($isPhoto) {
            return InputMedia::uploadedPhoto($this->uploadFile($path));
        }

        $name = $this->files->basename($path);
        $attributes = [InputMedia::attrFilename($name)];

        if ($type === 'video' || ($type === '' && str_starts_with($mime, 'video/'))) {
            array_unshift($attributes, InputMedia::attrVideo(
                (int)($options['duration'] ?? 0),
                (int)($options['w'] ?? 0),
                (int)($options['h'] ?? 0),
                supportsStreaming: true,
            ));
        } elseif ($type === 'audio' || ($type === '' && str_starts_with($mime, 'audio/'))) {
            array_unshift($attributes, InputMedia::attrAudio(
                (int)($options['duration'] ?? 0),
                $options['title'] ?? null,
                $options['performer'] ?? null,
            ));
        }

        return InputMedia::uploadedDocument(
            $this->uploadFile($path, $name),
            $mime ?: 'application/octet-stream',
            $attributes,
        );
    }

    /**
     * Convert a `messages.uploadMedia` result into a resendable
     * `inputMediaPhoto`/`inputMediaDocument` for `sendMultiMedia`.
     */
    private function toResendableMedia(array $uploaded): array
    {
        if (isset($uploaded['photo']) && is_array($uploaded['photo'])) {
            $p = $uploaded['photo'];
            return InputMedia::photo((int)$p['id'], (int)$p['access_hash'], (string)($p['file_reference'] ?? ''));
        }
        if (isset($uploaded['document']) && is_array($uploaded['document'])) {
            $d = $uploaded['document'];
            return InputMedia::document((int)$d['id'], (int)$d['access_hash'], (string)($d['file_reference'] ?? ''));
        }

        throw new MTProtoException('messages.uploadMedia returned no photo/document');
    }

    /**
     * Resolve a file's MIME type via LaraGram's MimeTypes service.
     */
    private function guessMimeType(string $path): string
    {
        $mimeTypes = $this->mimeTypes ??= new MimeTypes();

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext !== '' && ($byExt = $mimeTypes->getMimeTypes($ext)[0] ?? null) !== null) {
            return $byExt;
        }

        if ($this->files->exists($path) && $mimeTypes->isGuesserSupported()) {
            $guessed = $mimeTypes->guessMimeType($path);
            if (is_string($guessed) && $guessed !== '' && $guessed !== 'application/octet-stream') {
                return $guessed;
            }
        }

        return 'application/octet-stream';
    }

    /**
     * Single-shot call for file transfer parts: no rate limiting, parameter
     * preprocessing, peer caching or retries - every failure is thrown so the
     * transfer engine ({@see \LaraGram\MTProto\Transfer\ParallelTransfer}) can
     * decide how to retry (another socket, the server's flood wait, ...).
     *
     * @internal
     */
    public function invokeTransfer(string $method, array $params): mixed
    {
        $this->ensureConnected();

        $result = ($this->pump !== null && $this->pump->isRunning())
            ? $this->pump->invoke($method, $params)
            : $this->getRpc()->invoke($method, $params);

        if (is_array($result) && isset($result['_'])) {
            if ($result['_'] === 'boolTrue') return true;
            if ($result['_'] === 'boolFalse') return false;
        }

        return $result;
    }

    /**
     * Open a new TCP connection for the running pump: from another source port
     * it usually takes another route.
     *
     * @param bool $force also with calls in flight, which are then sent again
     * @internal
     */
    public function renewLink(bool $force = false, float $timeout = 5.0): void
    {
        if ($this->pump === null || !$this->pump->renewLink($force)) {
            return;
        }

        for ($waited = 0.0; $waited < $timeout && !$this->connection->isConnected(); $waited += 0.02) {
            $this->getRuntime()->sleep(0.02);
        }
    }

    public function invokeRaw(string $method, array $params = []): mixed
    {
        $this->ensureConnected();

        $this->throttle($method, $params);

        $migrations = 0;
        $retries = 0;

        while (true) {
            try {
                $result = ($this->pump !== null && $this->pump->isRunning())
                    ? $this->pump->invoke($method, $params)
                    : $this->getRpc()->invoke($method, $params);
                break;
            } catch (MTProtoException $e) {
                $message = $e->getMessage();

                if (preg_match('/(PHONE|USER|FILE|NETWORK)_MIGRATE_(\d+)/', $message, $m)) {
                    if (!$this->autoMigrate) {
                        throw $e;
                    }
                    if (++$migrations > 5) {
                        throw $e;
                    }
                    $this->switchDc((int)$m[2]);
                    continue;
                }

                $wait = $this->parseWaitSeconds($message);
                if ($wait !== null) {
                    if ($this->floodSleep && $wait <= $this->floodSleepLimit) {
                        $jitter = mt_rand(0, 1000) / 1000.0;
                        $this->logger?->info("{$method}: flood wait {$wait}s - sleeping then retrying");
                        $this->backoffSleep($wait + $jitter);
                        continue;
                    }
                    throw $e;
                }

                if (str_contains($message, 'AUTH_KEY_DUPLICATED')) {
                    if (++$retries > $this->maxRetries) {
                        throw $e;
                    }
                    $this->logger?->warning("{$method}: AUTH_KEY_DUPLICATED - regenerating session");
                    $this->session->regenerateSessionId();
                    $this->reconnect();
                    continue;
                }

                if ($this->isTransientError($e)) {
                    // a connection closed on purpose is not coming back
                    if ($this->disconnectedByCaller || ++$retries > $this->maxRetries) {
                        throw $e;
                    }

                    $base = min(2 ** ($retries - 1), 8);
                    $delay = $base / 2 + (mt_rand(0, 1000) / 1000.0) * ($base / 2);
                    $this->logger?->warning("{$method}: transient error '{$message}' - retry {$retries}/{$this->maxRetries} in " . round($delay, 2) . 's');
                    $this->backoffSleep($delay);
                    continue;
                }

                throw $e;
            }
        }

        if (is_array($result) && isset($result['_'])) {
            if ($result['_'] === 'boolTrue') return true;
            if ($result['_'] === 'boolFalse') return false;
        }

        if ($this->peerDb !== null && is_array($result)) {
            $this->peerDb->cachePeersFromResponse($result);
        }

        return $result;
    }

    public function getApiId(): int
    {
        return $this->apiId;
    }

    public function getApiHash(): string
    {
        return $this->apiHash;
    }

    public function getDcId(): int
    {
        return $this->dcId;
    }

    public function getSession(): SessionInterface
    {
        return $this->session;
    }

    public function getCrypto(): CryptoInterface
    {
        return $this->crypto;
    }

    public function isReady(): bool
    {
        return $this->connected && $this->connection->isConnected();
    }

    public function getConnection(): ConnectionInterface
    {
        return $this->connection;
    }

    public function getTransport(): TransportInterface
    {
        return $this->transport;
    }

    public function getTlParser(): ?TLParser
    {
        return $this->tlParser;
    }

    public function getPeerDatabase(): ?PeerDatabase
    {
        return $this->peerDb;
    }

    public function getResolver(): ?PeerResolver
    {
        if ($this->peerResolver === null && $this->peerDb !== null) {
            $this->ensureTlParser();
            $this->peerResolver = new PeerResolver($this->peerDb, $this);
        }

        return $this->peerResolver;
    }

    public function getSessionDir(): string
    {
        return $this->sessionDir;
    }

    public function getSessionName(): string
    {
        return $this->sessionName;
    }

    public function getRpcHandler(): ?RPCHandler
    {
        return $this->rpc;
    }

    public function getLogger(): ?LoggerInterface
    {
        return $this->logger;
    }

    public function getFiles(): Filesystem
    {
        return $this->files;
    }

    public function getRuntime(): Runtime
    {
        return $this->runtime ??= new SwooleRuntime();
    }

    public function getStateStore(): ?\LaraGram\MTProto\Contracts\Store
    {
        return $this->stateStore;
    }

    /**
     * Whether the update state of channels is stored apart from the common one.
     */
    public function splitsUpdateState(): bool
    {
        return $this->splitUpdateState;
    }

    /**
     * Wrap a state store (or the default file store for it) so its values are
     * encrypted at rest.
     */
    private function encryptStore(?\LaraGram\MTProto\Contracts\Store $store, string $extension): \LaraGram\MTProto\Contracts\Store
    {
        if ($store instanceof \LaraGram\MTProto\Store\EncryptedStore) {
            return $store;
        }

        return new \LaraGram\MTProto\Store\EncryptedStore(
            $store ?? new \LaraGram\MTProto\Store\FileStore($this->sessionDir, $extension, $this->files),
            $this->sessionEncrypter,
        );
    }

    private function makeSession(string $name): SessionInterface
    {
        $session = $this->sessionStore !== null
            ? new \LaraGram\MTProto\Session\StoreSession($name, $this->sessionStore)
            : new FileSession($name, $this->sessionDir, $this->files);

        if ($this->authString !== null) {
            $this->seedSessionFromAuthString($session);
        }

        return $session;
    }

    /**
     * Seed the session from the auth string, skipping the DH handshake and any
     * login call on connect(). The string is the source of truth for its own
     * DC: a stored key for that DC that differs from it (the string was
     * replaced) is overwritten; a key on another DC (a later DC migration) is kept.
     */
    private function seedSessionFromAuthString(SessionInterface $session): void
    {
        $decoded = \LaraGram\MTProto\Session\AuthString::decode($this->authString, $this->sessionEncrypter);
        $stored = $session->getAuthKey();

        if ($stored === $decoded->authKey || ($stored !== null && $session->getDcId() !== $decoded->dcId)) {
            return;
        }

        $session->setAuthKey($decoded->authKey);
        if ($decoded->serverSalt !== null) {
            $session->setServerSalt($decoded->serverSalt);
        }
        $session->setDcId($decoded->dcId);
        $session->setTimeDelta($decoded->timeDelta);
    }

    /**
     * Open a session's stored state through the configured (possibly encrypted)
     * stores - no network, no lock. For tools that read or write a session
     * while it is offline or owned by another process.
     */
    public function openSession(string $name): SessionInterface
    {
        $this->files->ensureDirectoryExists($this->sessionDir, 0700);

        return $this->sessionStore !== null
            ? new \LaraGram\MTProto\Session\StoreSession($name, $this->sessionStore)
            : new FileSession($name, $this->sessionDir, $this->files);
    }

    /**
     * The key session state is encrypted with, if any.
     */
    public function getSessionEncrypter(): ?\LaraGram\Encryption\Encrypter
    {
        return $this->sessionEncrypter;
    }

    /**
     * Export the current session as a portable single-line string - hand it to
     * the `auth_string` option (or CLIENT_AUTH_STRING) of a later client to skip
     * the DH handshake and any login entirely.
     *
     * @param string $format `laragram` (default), `telethon` or `pyrogram`
     * @param \LaraGram\Encryption\Encrypter|null $encrypter encrypt the LaraGram
     *        format (defaults to the client's session key when `$encrypt` is true)
     */
    public function authString(string $format = 'laragram', bool $encrypt = false, ?\LaraGram\Encryption\Encrypter $encrypter = null): string
    {
        $authKey = $this->session->getAuthKey();
        if ($authKey === null) {
            throw new MTProtoException('No auth key on this session yet - connect() and authenticate first.');
        }

        $encrypter ??= $encrypt ? $this->sessionEncrypter : null;
        if ($encrypt && $encrypter === null) {
            throw new MTProtoException('Encrypting an auth string needs a session key (the session_key option / CLIENT_SESSION_KEY).');
        }

        $me = [];
        if ($this->connected) {
            try {
                $me = $this->getMe();
            } catch (\Throwable) {
                // Not authorized yet (or offline) - export without the user id.
            }
        }

        return (new \LaraGram\MTProto\Session\AuthString(
            dcId: $this->session->getDcId(),
            authKey: $authKey,
            userId: isset($me['id']) ? (int) $me['id'] : null,
            isBot: !empty($me['bot']),
            testMode: $this->testMode,
            apiId: $this->apiId,
        ))->encode($format, $encrypter);
    }

    private function ensureConnected(): void
    {
        if (!$this->connected) {
            throw new MTProtoException('Not connected - call connect() first');
        }
    }

    private function resolveDefaultLogger(): ?LoggerInterface
    {
        if (function_exists('app')) {
            try {
                return app('mtproto.logger');
            } catch (\Throwable) {
            }
        }

        return \LaraGram\MTProto\Support\StderrLogger::fromEnvironment();
    }

    /**
     * Extract the wait seconds from a FLOOD_WAIT-style RPC error message.
     *
     * @return int|null  Seconds to wait, or null if the message is not a wait error.
     */
    private function parseWaitSeconds(string $message): ?int
    {
        if (preg_match('/(?:FLOOD_WAIT|SLOWMODE_WAIT|FLOOD_PREMIUM_WAIT)_(\d+)/', $message, $m)) {
            return (int)$m[1];
        }

        return null;
    }

    private function throttle(string $method, array $params): void
    {
        $wait = 0.0;

        if ($this->rateLimiter !== null && $this->rateLimitEnabled) {
            $g = $this->rateLimits['global'] ?? [];
            $wait = $this->rateLimiter->reserve('global', $g['rate'] ?? null, $g['capacity'] ?? null);

            if (($peer = $this->peerKey($params)) !== null) {
                $p = $this->rateLimits['per_peer'] ?? [];
                $wait = max($wait, $this->rateLimiter->reserve(
                    'peer:' . $peer,
                    $p['rate'] ?? 1.0,
                    $p['capacity'] ?? 5.0,
                ));
            }

            if ($wait > 0.0) {
                $this->logger?->debug("{$method}: rate-limit pacing " . round($wait, 2) . 's');
            }
        }

        if ($this->humanPacer !== null && $this->humanPacer->isEnabled()) {
            $human = $this->humanPacer->delayFor($method, $params);
            if ($human > 0.0) {
                $this->logger?->debug("{$method}: human pacing " . round($human, 2) . 's');
                $wait += $human;
            }
        }

        if ($wait > 0.0) {
            $this->backoffSleep($wait);
        }
    }

    /**
     * Derive a stable per-peer bucket key from a method's `peer` param, or null
     * when the call is not peer-addressed.
     */
    private function peerKey(array $params): ?string
    {
        $peer = $params['peer'] ?? null;
        if ($peer === null) {
            return null;
        }

        if (is_array($peer)) {
            $id = $peer['user_id'] ?? $peer['channel_id'] ?? $peer['chat_id'] ?? null;

            return $id !== null ? (string)$id : md5((string)json_encode($peer));
        }

        return (string)$peer;
    }

    /**
     * Coroutine-friendly back-off sleep.
     */
    private function backoffSleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if ($this->runtime !== null) {
            $this->runtime->sleep($seconds);
            return;
        }

        usleep((int)round($seconds * 1_000_000));
    }

    private function isTransientError(MTProtoException $e): bool
    {
        $code = $e->getCode();
        if ($code === -500 || $code === -503) {
            return true;
        }

        $message = $e->getMessage();
        foreach ([
                     'AUTH_RESTART',
                     'RPC_CALL_FAIL',
                     'RPC_MCGET_FAIL',
                     'WORKER_BUSY_TOO_LONG_RETRY',
                     'INTERNAL_SERVER_ERROR',
                     'Timeout waiting for response',
                     'TRANSPORT_FLOOD',
                     'Failed to send data',
                     'Pump stopped',
                     'Not connected to server',
                 ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lazily build the ParamPreprocessor (and its PeerResolver dependency).
     */
    private function getPreprocessor(): ParamPreprocessor
    {
        if ($this->paramPreprocessor !== null) {
            return $this->paramPreprocessor;
        }

        $this->ensureTlParser();

        $this->peerResolver ??= new PeerResolver($this->peerDb, $this);
        $this->paramPreprocessor = new ParamPreprocessor($this->peerResolver, $this->tlParser);

        return $this->paramPreprocessor;
    }

    /**
     * Lazily build + initialise the RPCHandler.
     */
    private function getRpc(): RPCHandler
    {
        if ($this->rpc !== null) {
            return $this->rpc;
        }

        $this->ensureTlParser();

        $this->rpc = new RPCHandler(
            $this->connection,
            $this->transport,
            $this->crypto,
            $this->session,
            $this->tlParser,
            $this->apiId,
            $this->apiHash,
            $this->logger,
        );

        $this->rpc->setLayer($this->layer);
        if ($this->deviceProfile !== null) {
            $this->rpc->setDeviceProfile($this->deviceProfile);
        }

        $this->rpc->initializeConnection();

        return $this->rpc;
    }

    /**
     * Attach the process-wide TL schema (parsed once, shared by every client).
     */
    private function ensureTlParser(): void
    {
        $this->tlParser ??= TLParser::shared();
    }

    /**
     * The API layer the Generated classes were compiled for - the layer sent
     * in invokeWithLayer unless a client is given an explicit `layer` option.
     */
    public static function compiledLayer(): int
    {
        return class_exists(\LaraGram\MTProto\Generated\Layer::class)
            ? \LaraGram\MTProto\Generated\Layer::VERSION
            : self::LAYER;
    }

    /**
     * Build (once) the single-reader {@see MessagePump} for this client.
     */
    public function getPump(): MessagePump
    {
        if ($this->pump !== null) {
            return $this->pump;
        }

        $this->ensureTlParser();

        $this->runtime ??= new SwooleRuntime();

        $this->pump = new MessagePump(
            $this->connection,
            $this->transport,
            $this->crypto,
            $this->session,
            $this->tlParser,
            $this->runtime,
            $this->apiId,
            $this->apiHash,
            $this->logger,
        );
        $this->pump->setLayer($this->layer);
        if ($this->deviceProfile !== null) {
            $this->pump->setDeviceProfile($this->deviceProfile);
        }
        $this->pump->setReconnector(fn(): ConnectionInterface => $this->reconnectForPump());
        $this->pump->setConnectionStateHandler($this->connectionStateHandler);

        return $this->pump;
    }

    /**
     * Be told when the pump's link drops (false) and when a reconnect restores
     * it (true), instead of polling the connection. The handler survives the
     * pump being rebuilt and must return immediately.
     *
     * @param callable(bool): void|null $handler
     */
    public function onConnectionState(?callable $handler): void
    {
        $this->connectionStateHandler = $handler;
        $this->pump?->setConnectionStateHandler($handler);
    }

    /**
     * Start the pump's reader/keep-alive coroutines and initialise the
     * connection through it. MUST run inside Swoole\Coroutine\run.
     */
    public function startPump(): MessagePump
    {
        $this->ensureConnected();

        $pump = $this->getPump();
        $pump->start();
        DcOptions::remember($pump->initializeConnection(), $this->testMode);

        return $pump;
    }

    /**
     * Reconnect strategy handed to the pump: open a fresh TCP socket to the
     * current DC (reusing the existing auth key) and return it for the reader
     * to adopt. The MTProto session (id, seqno, salt) survives TCP reconnects,
     * so the server can redeliver answers to calls sent on the old socket.
     */
    private function reconnectForPump(): ConnectionInterface
    {
        try {
            $this->connection->disconnect();
        } catch (\Throwable) {
        }

        $this->connection = $this->makeConnection();
        $this->connectTcp();

        return $this->connection;
    }

    /**
     * Open a raw TCP connection to the current DC.
     */
    private function connectTcp(): void
    {
        if ($this->proxy !== null) {
            $this->connection->connect($this->proxy->host(), $this->proxy->port(), $this->timeout);
        } else {
            [$host, $port] = $this->endpoint($this->dcId);
            try {
                $this->connection->connect($host, $port, $this->timeout);
            } catch (\Throwable $e) {
                $fallback = [DataCenter::getAddress($this->dcId, $this->testMode, $this->ipv6), DataCenter::DEFAULT_PORT];
                if ([$host, $port] === $fallback || isset($this->options['dc_addresses'][$this->dcId])) {
                    throw $e;
                }
                // A media-only endpoint may be unreachable from here - use the main one.
                $this->logger?->warning("DC{$this->dcId} media endpoint {$host}:{$port} failed ({$e->getMessage()}); using the default address");
                $this->connection = $this->makeConnection();
                $this->connection->connect($fallback[0], $fallback[1], $this->timeout);
            }
        }

        if (!$this->obfuscated) {
            $init = $this->transport->getInitialBytes();
            if ($init !== '') {
                $this->connection->send($init);
            }
        }
    }

    /**
     * Host and port for a DC: an explicit `dc_addresses` override
     * (`[dcId => 'host:port']` or `[dcId => [host, port]]`), else the built-in address.
     *
     * @return array{0: string, 1: int}
     */
    private function endpoint(int $dcId): array
    {
        $override = $this->options['dc_addresses'][$dcId] ?? null;

        if (is_array($override) && isset($override[0])) {
            return [(string)$override[0], (int)($override[1] ?? DataCenter::DEFAULT_PORT)];
        }

        if (is_string($override) && $override !== '') {
            $port = DataCenter::DEFAULT_PORT;
            if (preg_match('/^\[?(.+?)\]?:(\d+)$/', $override, $m)) {
                [$override, $port] = [$m[1], (int)$m[2]];
            }

            return [$override, $port];
        }

        // Media sockets use the DC's media-only endpoint, like official clients.
        if (!empty($this->options['media'])
            && ($media = DcOptions::media($dcId, $this->testMode, $this->ipv6, $this->obfuscated)) !== null) {
            return $media;
        }

        return [DataCenter::getAddress($dcId, $this->testMode, $this->ipv6), DataCenter::DEFAULT_PORT];
    }

    /**
     * Generate an authorization key for the current DC.
     */
    private function generateAuthKey(): void
    {
        $gen = new AuthKeyGenerator(
            $this->connection,
            $this->transport,
            $this->crypto,
            $this->dcId,
            $this->testMode,
        );
        $result = $gen->generate();
        $this->freshAuthKey = true;
        $this->session->setAuthKey($result['auth_key']);
        $this->session->setServerSalt($result['server_salt']);
        $this->session->setDcId($this->dcId);
        $this->session->setTimeDelta($result['time_delta']);
    }

    /**
     * Keep secrets (API hash, auth string, session key, auth key) out of
     * var_dump()/print_r()/dump() output.
     */
    public function __debugInfo(): array
    {
        return [
            'api_id' => $this->apiId,
            'dc_id' => $this->dcId,
            'session' => $this->sessionName,
            'connected' => $this->connected,
            'layer' => $this->layer,
            'pump' => $this->pump?->isRunning() ?? false,
            'encrypted_state' => $this->sessionEncrypter !== null,
        ];
    }

    public function __destruct()
    {
        $this->disconnect();
    }
}
