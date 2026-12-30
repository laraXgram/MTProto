<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Auth;

use LaraGram\MTProto\Core\Client;
use LaraGram\MTProto\Exceptions\MTProtoException;

/**
 * Authorization handler for Telegram login.
 *
 * Handles phone login, bot login, 2FA, and session management.
 *
 * Supports full interactive login flow:
 *   sendCode() → signIn() → checkPassword() → signUp()
 *
 * Telegram decides how the code is delivered ({@see codeInfo()}), and may ask
 * for a login email first (state "waiting_email"):
 *   sendCode() → sendLoginEmail() → verifyLoginEmail() → signIn() → ...
 *
 * The `client:auth` command guides through all of it.
 */
class Authorization
{
    // Authorization states
    public const STATE_NONE = 'none';
    public const STATE_WAITING_CODE = 'waiting_code';
    /** Telegram requires a login email before it sends a code: {@see sendLoginEmail()}. */
    public const STATE_WAITING_EMAIL = 'waiting_email';
    /** The new login email has to be confirmed: {@see verifyLoginEmail()}. */
    public const STATE_WAITING_EMAIL_CODE = 'waiting_email_code';
    /** Telegram only sends the code after a purchase in an official app. */
    public const STATE_WAITING_PAYMENT = 'waiting_payment';
    public const STATE_WAITING_PASSWORD = 'waiting_password';
    public const STATE_WAITING_SIGNUP = 'waiting_signup';
    public const STATE_AUTHORIZED = 'authorized';

    /**
     * MTProto client.
     */
    private Client $client;

    /**
     * Current authorization state.
     */
    private string $state = self::STATE_NONE;

    /**
     * Phone number for login.
     */
    private ?string $phoneNumber = null;

    /**
     * Phone code hash from sendCode.
     */
    private ?string $phoneCodeHash = null;

    /**
     * The last auth.sentCode, auth.sentCodePaymentRequired or null.
     */
    private ?array $sentCode = null;

    /**
     * The auth.authorizationSignUpRequired of a number without an account.
     */
    private ?array $signUpRequired = null;

    /**
     * Create a new Authorization instance.
     */
    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * Get current authorization state.
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Force the "2FA password needed" state so {@see checkPassword()} can run
     * after a non-phone login (QR / token) surfaced SESSION_PASSWORD_NEEDED.
     */
    public function requirePassword(): void
    {
        $this->state = self::STATE_WAITING_PASSWORD;
    }

    /**
     * Send verification code to phone. Check {@see getState()} afterwards: a
     * login email or a purchase may be required before a code is sent.
     *
     * @param string $phoneNumber Phone number in international format
     * @param array $settings codeSettings fields, e.g. `logout_tokens` (future auth tokens)
     * @return array Sent code info (type, phone_code_hash, next_type, timeout)
     * @throws MTProtoException On failure (except PHONE_MIGRATE which is handled automatically)
     */
    public function sendCode(string $phoneNumber, array $settings = []): array
    {
        $this->phoneNumber = $phoneNumber;
        $restarted = false;

        while (true) {
            try {
                return $this->handleSentCode($this->client->invoke('auth.sendCode', [
                    'phone_number' => $phoneNumber,
                    'api_id' => $this->client->getApiId(),
                    'api_hash' => $this->client->getApiHash(),
                    'settings' => ['_' => 'codeSettings'] + $settings,
                ]));
            } catch (MTProtoException $e) {
                $message = $e->getMessage();

                // The number belongs to another DC.
                if (preg_match('/PHONE_MIGRATE_(\d+)/', $message, $matches) && (int) $matches[1] !== $this->client->getDcId()) {
                    $newDcId = (int) $matches[1];
                    try {
                        $this->client->switchDc($newDcId);
                    } catch (\Throwable $se) {
                        throw new MTProtoException("Failed to switch to DC{$newDcId}: {$se->getMessage()}");
                    }
                    continue;
                }

                if (!$restarted && str_contains($message, 'AUTH_RESTART')) {
                    $restarted = true;
                    continue;
                }

                // A logout token was accepted in place of the code.
                if (str_contains($message, 'SESSION_PASSWORD_NEEDED')) {
                    $this->state = self::STATE_WAITING_PASSWORD;
                }

                throw $e;
            }
        }
    }

    /**
     * Send the code again, by the way announced as `next_type`.
     *
     * @param string|null $reason why the last code couldn't be used, for official apps
     * @return array New sent code info
     */
    public function resendCode(?string $reason = null): array
    {
        $params = $this->pendingLogin();
        if ($reason !== null) {
            $params['reason'] = $reason;
        }

        return $this->handleSentCode($this->client->invoke('auth.resendCode', $params));
    }

    /**
     * How the last code was sent, or null when no login is pending.
     *
     * - `type`: app, sms, call, flash_call, missed_call, email, email_setup,
     *   fragment, firebase, sms_word, sms_phrase or payment
     * - `length`: digits of the code, null for words
     * - `hint`: the email pattern, number prefix or pattern, first letter or
     *   word, or the fragment.com URL
     * - `next`: the type {@see resendCode()} would use, null for none
     * - `timeout`: seconds to wait before that
     *
     * @return array{type: string, length: ?int, hint: ?string, next: ?string, timeout: ?int}|null
     */
    public function codeInfo(): ?array
    {
        if ($this->sentCode === null) {
            return null;
        }

        $type = $this->sentCode['type'] ?? [];
        $next = $this->sentCode['next_type']['_'] ?? null;

        return [
            'type' => match ($type['_'] ?? '') {
                '' => 'payment',
                'auth.sentCodeTypeEmailCode' => 'email',
                'auth.sentCodeTypeSetUpEmailRequired' => 'email_setup',
                'auth.sentCodeTypeFragmentSms' => 'fragment',
                'auth.sentCodeTypeFirebaseSms' => 'firebase',
                default => self::snake(substr($type['_'], strlen('auth.sentCodeType'))),
            },
            'length' => isset($type['length']) ? (int) $type['length'] : null,
            'hint' => $type['email_pattern'] ?? $type['prefix'] ?? $type['pattern'] ?? $type['beginning'] ?? $type['url'] ?? null,
            'next' => match ($next) {
                null => null,
                'auth.codeTypeFragmentSms' => 'fragment',
                default => self::snake(substr($next, strlen('auth.codeType'))),
            },
            'timeout' => isset($this->sentCode['timeout']) ? (int) $this->sentCode['timeout'] : null,
        ];
    }

    /**
     * Tell Telegram that the SMS code didn't arrive.
     *
     * @param string $mnc mobile network code of the carrier
     */
    public function reportMissingCode(string $mnc): bool
    {
        return (bool) $this->client->invoke('auth.reportMissingCode', $this->pendingLogin() + ['mnc' => $mnc]);
    }

    /**
     * Send a code to an email address that will receive the login codes: during
     * a login in the state "waiting_email", or to change it once logged in.
     *
     * @return array account.sentEmailCode (email_pattern, length)
     */
    public function sendLoginEmail(string $email): array
    {
        $result = $this->client->invoke('account.sendVerifyEmailCode', [
            'purpose' => $this->emailPurpose(),
            'email' => $email,
        ]);

        if ($this->state === self::STATE_WAITING_EMAIL) {
            $this->state = self::STATE_WAITING_EMAIL_CODE;
        }

        return $result;
    }

    /**
     * Confirm the address given to {@see sendLoginEmail()}. During a login,
     * Telegram sends the login code next: the result is its sent code info.
     *
     * @return array auth.sentCode during a login, account.emailVerified otherwise
     */
    public function verifyLoginEmail(string $code): array
    {
        $result = $this->client->invoke('account.verifyEmail', [
            'purpose' => $this->emailPurpose(),
            'verification' => ['_' => 'emailVerificationCode', 'code' => trim($code)],
        ]);

        return ($result['_'] ?? '') === 'account.emailVerifiedLogin'
            ? $this->handleSentCode($result['sent_code'])
            : $result;
    }

    /**
     * Stop sending the login codes to an email address that is out of reach.
     * Accounts with 2FA have to wait some days for it (`reset_pending_date`).
     *
     * @return array New sent code info
     */
    public function resetLoginEmail(): array
    {
        return $this->handleSentCode($this->client->invoke('auth.resetLoginEmail', $this->pendingLogin()));
    }

    /**
     * Sign in with code.
     *
     * @param string $code Verification code, word or phrase
     * @return array auth.authorization or auth.authorizationSignUpRequired
     * @throws MTProtoException With code SESSION_PASSWORD_NEEDED if 2FA is enabled
     */
    public function signIn(string $code): array
    {
        $params = $this->pendingLogin();
        $code = trim($code);

        if (($this->sentCode['type']['_'] ?? '') === 'auth.sentCodeTypeEmailCode') {
            $params['email_verification'] = ['_' => 'emailVerificationCode', 'code' => $code];
        } else {
            $params['phone_code'] = $code;
        }

        try {
            $result = $this->client->invoke('auth.signIn', $params);
        } catch (MTProtoException $e) {
            if (str_contains($e->getMessage(), 'SESSION_PASSWORD_NEEDED')) {
                $this->state = self::STATE_WAITING_PASSWORD; // the caller asks for the password
            }

            throw $e;
        }

        $this->handleAuthorization($result);

        return $result;
    }

    /**
     * Check 2FA password.
     *
     * @param string $password 2FA password
     * @return array auth.authorization
     * @throws MTProtoException On wrong password (PASSWORD_HASH_INVALID) or other errors
     */
    public function checkPassword(string $password): array
    {
        if ($this->state !== self::STATE_WAITING_PASSWORD) {
            throw new MTProtoException('2FA not required. Current state: ' . $this->state);
        }

        $result = $this->client->invoke('auth.checkPassword', [
            'password' => $this->passwordCheck($password),
        ]);

        $this->state = self::STATE_AUTHORIZED;
        return $result;
    }

    /**
     * Build the `inputCheckPasswordSRP` proof of the account's 2FA password,
     * for the methods that require it (auth.checkPassword,
     * channels.editCreator, account.getTmpPassword, ...).
     *
     * @param array|null $passwordInfo account.password; fetched when null
     * @return array inputCheckPasswordSRP
     * @throws MTProtoException When the account has no 2FA password
     */
    public function passwordCheck(string $password, ?array $passwordInfo = null): array
    {
        $passwordInfo ??= $this->client->invoke('account.getPassword', []);

        if (empty($passwordInfo['has_password'])) {
            throw new MTProtoException('The account has no 2FA password.');
        }

        $srp = $this->computeSrpParams($password, $passwordInfo);

        return [
            '_' => 'inputCheckPasswordSRP',
            'srp_id' => $passwordInfo['srp_id'],
            'A' => $srp['A'],
            'M1' => $srp['M1'],
        ];
    }

    /**
     * Get password info (hint, has_recovery, etc.)
     *
     * @return array account.password
     */
    public function getPasswordInfo(): array
    {
        return $this->client->invoke('account.getPassword', []);
    }

    /**
     * Request password recovery via email.
     *
     * @return array auth.passwordRecovery (contains email_pattern)
     */
    public function requestPasswordRecovery(): array
    {
        return $this->client->invoke('auth.requestPasswordRecovery', []);
    }

    /**
     * Recover password using email recovery code.
     *
     * @param string $code Recovery code from email
     * @return array auth.authorization
     */
    public function recoverPassword(string $code): array
    {
        $result = $this->client->invoke('auth.recoverPassword', [
            'code' => $code,
        ]);

        $this->state = self::STATE_AUTHORIZED;
        return $result;
    }

    /**
     * What Telegram asks for before {@see signUp()}: `terms_of_service` to
     * accept, and `sim_check_required` when the new account needs a check of the
     * phone's SIM card, which only the official mobile apps can do.
     */
    public function signUpInfo(): ?array
    {
        return $this->signUpRequired;
    }

    /**
     * Sign up new account.
     *
     * @param string $firstName First name
     * @param string $lastName Last name
     * @return array User info
     */
    public function signUp(string $firstName, string $lastName = ''): array
    {
        $result = $this->client->invoke('auth.signUp', $this->pendingLogin() + [
            'first_name' => $firstName,
            'last_name' => $lastName,
        ]);

        $this->state = self::STATE_AUTHORIZED;
        return $result;
    }

    /**
     * Login as bot.
     *
     * @param string $token Bot token from @BotFather
     * @return array Bot user info
     */
    public function botLogin(string $token, bool $allowMigrate = true): array
    {
        $token = trim($token);

        if ($token === '') {
            throw new MTProtoException('Bot token is empty.');
        }

        // A restored session is usually already authorized; re-importing the
        // bot token on every start burns a heavily flood-limited call.
        try {
            $self = $this->client->invoke('users.getUsers', ['id' => [['_' => 'inputUserSelf']]]);
            $me = $self[0] ?? null;
            if (is_array($me) && ($me['_'] ?? '') === 'user') {
                return $me;
            }
        } catch (\Throwable) {
            // Not authorized yet (AUTH_KEY_UNREGISTERED etc.) - fall through.
        }

        try {
            $result = $this->client->invoke('auth.importBotAuthorization', [
                'flags' => 0,
                'api_id' => $this->client->getApiId(),
                'api_hash' => $this->client->getApiHash(),
                'bot_auth_token' => $token,
            ]);
        } catch (MTProtoException $e) {
            // Bots migrate via USER_MIGRATE_X (not PHONE_MIGRATE).
            if ($allowMigrate && preg_match('/USER_MIGRATE_(\d+)/', $e->getMessage(), $m)) {
                $newDcId = (int) $m[1];

                try {
                    $this->client->switchDc($newDcId); // void; throws on failure
                } catch (\Throwable $se) {
                    throw new MTProtoException("Failed to switch to DC{$newDcId} for bot login: {$se->getMessage()}");
                }

                return $this->botLogin($token, allowMigrate: false);
            }

            throw $e;
        }

        $this->state = self::STATE_AUTHORIZED;
        return $result;
    }

    /**
     * Export login link for QR code login.
     *
     * @return array QR code data
     */
    public function exportLoginToken(): array
    {
        return $this->client->invoke('auth.exportLoginToken', [
            'api_id' => $this->client->getApiId(),
            'api_hash' => $this->client->getApiHash(),
            'except_ids' => [],
        ]);
    }

    /**
     * Complete a QR login after the server signalled a DC migration.
     *
     * @return array auth.loginTokenSuccess | auth.loginToken
     */
    public function importLoginToken(string $token, ?int $dcId = null): array
    {
        if ($dcId !== null && $dcId !== $this->client->getDcId()) {
            try {
                $this->client->switchDc($dcId); // void; throws on failure
            } catch (\Throwable $se) {
                throw new MTProtoException("Failed to switch to DC{$dcId} for QR login: {$se->getMessage()}");
            }
        }

        $result = $this->client->invoke('auth.importLoginToken', ['token' => $token]);

        if (($result['_'] ?? '') === 'auth.loginTokenSuccess') {
            $this->state = self::STATE_AUTHORIZED;
        }

        return $result;
    }

    /**
     * Build the `tg://login?token=…` URL a Telegram app scans to link this
     * session (Settings → Devices → Link Desktop Device).
     */
    public function loginTokenUrl(string $rawToken): string
    {
        return 'tg://login?token=' . rtrim(strtr(base64_encode($rawToken), '+/', '-_'), '=');
    }

    /**
     * Log out from current session.
     */
    public function logOut(): bool
    {
        try {
            $this->client->invoke('auth.logOut', []);
            $this->state = self::STATE_NONE;
            $this->phoneNumber = null;
            $this->phoneCodeHash = null;
            $this->sentCode = null;
            return true;
        } catch (MTProtoException $e) {
            return false;
        }
    }

    /**
     * Cancel current phone login.
     */
    public function cancelCode(): bool
    {
        if ($this->phoneNumber === null || $this->phoneCodeHash === null) {
            return false;
        }

        try {
            $this->client->invoke('auth.cancelCode', [
                'phone_number' => $this->phoneNumber,
                'phone_code_hash' => $this->phoneCodeHash,
            ]);
        } catch (MTProtoException $e) {
            // Ignore errors
        }

        $this->state = self::STATE_NONE;
        $this->phoneNumber = null;
        $this->phoneCodeHash = null;
        $this->sentCode = null;

        return true;
    }

    /**
     * Take over an auth.SentCode, however it was received.
     */
    private function handleSentCode(array $result): array
    {
        // A logout token was accepted: no code needed.
        if (($result['_'] ?? '') === 'auth.sentCodeSuccess') {
            $this->sentCode = null;
            $this->handleAuthorization($result['authorization']);

            return $result;
        }

        $this->phoneCodeHash = $result['phone_code_hash'];
        $this->sentCode = $result;
        $this->state = match (true) {
            $result['_'] === 'auth.sentCodePaymentRequired' => self::STATE_WAITING_PAYMENT,
            ($result['type']['_'] ?? '') === 'auth.sentCodeTypeSetUpEmailRequired' => self::STATE_WAITING_EMAIL,
            default => self::STATE_WAITING_CODE,
        };

        return $result;
    }

    private function handleAuthorization(array $authorization): void
    {
        $signUp = ($authorization['_'] ?? '') === 'auth.authorizationSignUpRequired';
        $this->signUpRequired = $signUp ? $authorization : null;
        $this->state = $signUp ? self::STATE_WAITING_SIGNUP : self::STATE_AUTHORIZED;
    }

    /**
     * @return array{phone_number: string, phone_code_hash: string}
     */
    private function pendingLogin(): array
    {
        if ($this->phoneNumber === null || $this->phoneCodeHash === null) {
            throw new MTProtoException('No pending phone login. Call sendCode() first.');
        }

        return ['phone_number' => $this->phoneNumber, 'phone_code_hash' => $this->phoneCodeHash];
    }

    private function emailPurpose(): array
    {
        return in_array($this->state, [self::STATE_WAITING_EMAIL, self::STATE_WAITING_EMAIL_CODE], true)
            ? ['_' => 'emailVerifyPurposeLoginSetup'] + $this->pendingLogin()
            : ['_' => 'emailVerifyPurposeLoginChange'];
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }

    /**
     * Compute SRP parameters for 2FA.
     *
     * @param string $password User password
     * @param array $passwordInfo Password info from account.getPassword
     * @return array SRP parameters (A, M1)
     */
    private function computeSrpParams(string $password, array $passwordInfo): array
    {
        $algo = $passwordInfo['current_algo'];

        if ($algo['_'] !== 'passwordKdfAlgoSHA256SHA256PBKDF2HMACSHA512iter100000SHA256ModPow') {
            throw new MTProtoException('Unknown password algorithm: ' . $algo['_']);
        }

        $salt1 = $algo['salt1'];
        $salt2 = $algo['salt2'];
        $g = gmp_init($algo['g']);
        $p = gmp_import($algo['p'], 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);

        $srpB = gmp_import($passwordInfo['srp_B'], 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);

        // x = H(salt1 || password || salt1)
        $hash1 = hash('sha256', $salt1 . $password . $salt1, true);

        // x = H(salt2 || x || salt2)
        $hash2 = hash('sha256', $salt2 . $hash1 . $salt2, true);

        // x = PBKDF2(hash2, salt1, 100000, 64, SHA512)
        $pbkdf2 = hash_pbkdf2('sha512', $hash2, $salt1, 100000, 64, true);

        // x = H(salt2 || pbkdf2 || salt2)
        $x = hash('sha256', $salt2 . $pbkdf2 . $salt2, true);
        $xNum = gmp_import($x, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);

        // Generate random a (256 bits)
        $a = gmp_import(random_bytes(256), 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);
        $a = gmp_mod($a, gmp_sub($p, gmp_init(1)));

        if (gmp_cmp($a, 0) === 0) {
            $a = gmp_init(1);
        }

        // A = g^a mod p
        $A = gmp_powm($g, $a, $p);

        // k = H(p || g)
        $pBytes = str_pad(gmp_export($p, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN), 256, "\x00", STR_PAD_LEFT);
        $gBytes = str_pad(gmp_export($g, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN), 256, "\x00", STR_PAD_LEFT);
        $k = gmp_import(hash('sha256', $pBytes . $gBytes, true), 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);

        // u = H(A || B)
        $ABytes = str_pad(gmp_export($A, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN), 256, "\x00", STR_PAD_LEFT);
        $BBytes = str_pad(gmp_export($srpB, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN), 256, "\x00", STR_PAD_LEFT);
        $u = gmp_import(hash('sha256', $ABytes . $BBytes, true), 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN);

        // S = (B - k * g^x)^(a + u * x) mod p
        $gx = gmp_powm($g, $xNum, $p);
        $kgx = gmp_mod(gmp_mul($k, $gx), $p);
        $diff = gmp_mod(gmp_sub($srpB, $kgx), $p);

        if (gmp_cmp($diff, 0) < 0) {
            $diff = gmp_add($diff, $p);
        }

        $exp = gmp_mod(gmp_add($a, gmp_mul($u, $xNum)), gmp_sub($p, gmp_init(1)));
        $S = gmp_powm($diff, $exp, $p);

        // K = H(S)
        $SBytes = str_pad(gmp_export($S, 1, GMP_MSW_FIRST | GMP_BIG_ENDIAN), 256, "\x00", STR_PAD_LEFT);
        $K = hash('sha256', $SBytes, true);

        // M1 = H(H(p) XOR H(g) || H(salt1) || H(salt2) || A || B || K)
        $hp = hash('sha256', $pBytes, true);
        $hg = hash('sha256', $gBytes, true);
        $hpXorHg = $hp ^ $hg;

        $hsalt1 = hash('sha256', $salt1, true);
        $hsalt2 = hash('sha256', $salt2, true);

        $M1 = hash('sha256', $hpXorHg . $hsalt1 . $hsalt2 . $ABytes . $BBytes . $K, true);

        return [
            'A' => $ABytes,
            'M1' => $M1,
        ];
    }
}
