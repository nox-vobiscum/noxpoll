<?php
declare(strict_types=1);
require_once __DIR__.'/database.php';

const NOXPOLL_MAX_STORED_POLLS = 2000;
const NOXPOLL_MAX_PARTICIPANTS_PER_POLL = 100;
const NOXPOLL_MAX_STORAGE_BYTES = 16 * 1024 * 1024;
const NOXPOLL_MAX_LOCATION_LENGTH = 160;
const NOXPOLL_MAX_COMMENT_LENGTH = 200;
/** Provisional per-client fixed windows: attempts per window length in seconds. */
const NOXPOLL_RATE_LIMITS = [
    'create' => ['limit' => 6, 'window' => 3600],
    'vote' => ['limit' => 150, 'window' => 600],
    'code' => ['limit' => 20, 'window' => 600],
];
const NOXPOLL_RATE_LIMIT_MAX_ENTRIES = 5000;
/** Seconds between two checks of an open, visible poll page (NP-109); the page varies them by up to a fifth. */
const NOXPOLL_LIVE_SECONDS = 7;
/** Participant codes: 32 characters without 0/O and 1/I, so eight of them are 40 random bits. */
const NOXPOLL_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const NOXPOLL_CODE_LENGTH = 8;

final class CapacityLimitException extends DomainException {
    public string $limit;

    public function __construct(string $limit) {
        $this->limit = $limit;
        parent::__construct('Capacity limit reached.');
    }
}

final class RateLimitExceededException extends RuntimeException {
    public int $retryAfter;

    public function __construct(int $retryAfter) {
        $this->retryAfter = $retryAfter;
        parent::__construct('Rate limit exceeded.');
    }
}

final class RateLimitUnavailableException extends RuntimeException {
    public function __construct() { parent::__construct('Rate limiting unavailable.'); }
}

/** Messages are fixed and never contain filesystem paths. */
final class PollStorageUnavailableException extends RuntimeException {}
/** Language-neutral domain error; the HTTP layer maps it to localized copy. */
final class PollClosedException extends DomainException {}
final class PastDateException extends DomainException {}
/** Rejected request; the language-neutral reason is a key of the localized copy in the HTTP layer. */
final class PollRequestException extends DomainException {
    public string $reason;

    public function __construct(string $reason) {
        $this->reason = $reason;
        parent::__construct('Request rejected: '.$reason.'.');
    }
}

function data_path(): string {
    if (defined('NOXPOLL_STAGING_DATA_PATH')) return NOXPOLL_STAGING_DATA_PATH;
    return getenv('NOXPOLL_DATA_PATH') ?: dirname(__DIR__).'/var/polls.json';
}
function new_token(int $bytes = 18): string { return bin2hex(random_bytes($bytes)); }
function new_poll_id(): string { return rtrim(strtr(base64_encode(random_bytes(6)), '+/', '-_'), '='); }
function token_hash(string $token): string { return hash('sha256', $token); }
function new_participant_code(): string {
    $code = '';
    for ($i = 0; $i < NOXPOLL_CODE_LENGTH; ++$i) $code .= NOXPOLL_CODE_ALPHABET[random_int(0, strlen(NOXPOLL_CODE_ALPHABET) - 1)];
    return $code;
}
/** Case, hyphens and spaces do not matter when a code is typed in. */
function normalize_participant_code(mixed $input): ?string {
    if (!is_string($input) || strlen($input) > 64) return null;
    $code = strtoupper((string)preg_replace('/[\s\-\x{2010}-\x{2015}]+/u', '', $input));
    return preg_match('/^['.NOXPOLL_CODE_ALPHABET.']{'.NOXPOLL_CODE_LENGTH.'}$/D', $code) ? $code : null;
}
/**
 * The browser cookie of a coded answer: the code plus a part derived from the random salt stored with the answer.
 * The code alone therefore never works as a cookie, and guesses have to pass the rate-limited code form.
 */
function code_proof(string $code, string $salt): string { return $code.'.'.hash_hmac('sha256', $code, $salt); }
/** The code as shown to people (K7QM-4XPD), or null for answers given before codes existed. */
function proof_code(string $proof): ?string {
    if (!preg_match('/^(['.NOXPOLL_CODE_ALPHABET.']{4})(['.NOXPOLL_CODE_ALPHABET.']{4})\.[a-f0-9]{64}$/D', $proof, $match)) return null;
    return $match[1].'-'.$match[2];
}
/** The cookie value that belongs to a code in this poll, or null if no answer has it. */
function proof_for_code(array $poll, string $code): ?string {
    foreach ($poll['voters'] as $voter) {
        if (!is_string($voter['codeSalt'] ?? null)) continue;
        $proof = code_proof($code, $voter['codeSalt']);
        if (hash_equals($voter['proofHash'], token_hash($proof))) return $proof;
    }
    return null;
}
/**
 * A date of a poll is a day ("2027-01-16") or, if the host asks about times (NP-218), a day with a start and an
 * optional end on the same day ("2027-01-16T19:00", "2027-01-16T14:00/18:00"). Text order is chronological order.
 * In a poll with times, a plain day means "no set time".
 */
const NOXPOLL_MAX_DAYS = 24;
const NOXPOLL_MAX_DATES = 40;
const NOXPOLL_MAX_TIMES_PER_DAY = 8;
function valid_date_option(mixed $date): bool {
    if (!is_string($date) || !preg_match('~^(\d{4})-(\d{2})-(\d{2})(?:T((?:[01]\d|2[0-3]):[0-5]\d)(?:/((?:[01]\d|2[0-3]):[0-5]\d))?)?$~D', $date, $part)) return false;
    return checkdate((int)$part[2], (int)$part[3], (int)$part[1]) && (!isset($part[5]) || $part[5] > $part[4]);
}
function date_day(string $date): string { return substr($date, 0, 10); }
function date_time(string $date): string { return substr($date, 11); }
function poll_has_times(array $poll): bool {
    foreach ($poll['dates'] ?? [] as $date) if (date_time($date) !== '') return true;
    return false;
}
/** IANA name of the creator's time zone, or null if the device sent none that is known. */
function valid_time_zone(mixed $zone): ?string {
    return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $zone : null;
}

function valid_poll_id(string $id): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{8}$/D', $id); }

function retention_timestamp(mixed $value): ?DateTimeImmutable {
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|[+-]\d{2}:\d{2})$/D', $value, $parts)) return null;
    if (!checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) || (int)$parts[4] > 23 || (int)$parts[5] > 59 || (int)$parts[6] > 59) return null;
    if ($parts[7] !== 'Z' && ((int)substr($parts[7], 1, 2) > 23 || (int)substr($parts[7], 4, 2) > 59)) return null;
    $normalized = $parts[1].'-'.$parts[2].'-'.$parts[3].'T'.$parts[4].':'.$parts[5].':'.$parts[6].($parts[7] === 'Z' ? '+00:00' : $parts[7]);
    $timestamp = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
    $errors = DateTimeImmutable::getLastErrors();
    if ($timestamp === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return null;
    return $timestamp->setTimezone(new DateTimeZone('UTC'));
}

function anonymous_open_expiry(array $poll): ?DateTimeImmutable {
    if (($poll['retentionPolicy'] ?? null) !== 'anonymous_v1') return null;
    $createdAt = retention_timestamp($poll['createdAt'] ?? null);
    return $createdAt?->add(new DateInterval('P180D'));
}

function poll_expired(array $poll, DateTimeImmutable $now): bool {
    if (($poll['retentionPolicy'] ?? null) !== 'anonymous_v1') return false;
    if (!is_bool($poll['closed'] ?? null)) return false;
    $timestampKey = $poll['closed'] ? 'closedAt' : 'createdAt';
    $timestamp = retention_timestamp($poll[$timestampKey] ?? null);
    if ($timestamp === null) return false;
    $days = $timestampKey === 'closedAt' ? 30 : 180;
    $deadline = $timestamp->add(new DateInterval('P'.$days.'D'));
    return $now->setTimezone(new DateTimeZone('UTC')) >= $deadline;
}

function valid_retention_metadata_for_cleanup(array $poll): bool {
    if (($poll['retentionPolicy'] ?? null) !== 'anonymous_v1' || !is_bool($poll['closed'] ?? null)) return false;
    $createdAt = retention_timestamp($poll['createdAt'] ?? null);
    if ($createdAt === null) return false;
    if ($poll['closed']) {
        $closedAt = retention_timestamp($poll['closedAt'] ?? null);
        $openDeadline = anonymous_open_expiry($poll);
        return $closedAt !== null
            && $openDeadline !== null
            && $closedAt->getTimestamp() >= $createdAt->getTimestamp()
            && $closedAt->getTimestamp() < $openDeadline->getTimestamp();
    }
    return !array_key_exists('closedAt', $poll);
}

function purge_expired_polls_in(array &$polls, DateTimeImmutable $now): int {
    $purged = 0;
    foreach ($polls as $id=>$poll) {
        if (!is_array($poll) || !valid_retention_metadata_for_cleanup($poll) || !poll_expired($poll, $now)) continue;
        unset($polls[$id]);
        ++$purged;
    }
    return $purged;
}

/**
 * Write a full snapshot without touching the current file until replacement.
 * The optional replacement callback is a test seam for deterministic failures.
 */
function write_poll_file(string $path, string $encoded, ?callable $replace = null): void {
    $directory = dirname($path);
    $temp = tempnam($directory, '.polls-');
    $tempDirectory = $temp === false ? false : realpath(dirname($temp));
    $dataDirectory = realpath($directory);
    if ($tempDirectory === false || $dataDirectory === false || $tempDirectory !== $dataDirectory) {
        if ($temp !== false && is_file($temp)) unlink($temp);
        throw new RuntimeException('Cannot create temporary storage in data directory.');
    }
    try {
        if (!chmod($temp, 0600)) throw new RuntimeException('Cannot restrict temporary storage permissions.');
        $stream = fopen($temp, 'wb');
        if ($stream === false) throw new RuntimeException('Cannot open temporary storage.');
        try {
            $length = strlen($encoded);
            for ($written = 0; $written < $length; $written += $count) {
                $count = fwrite($stream, substr($encoded, $written));
                if ($count === false || $count === 0) throw new RuntimeException('Incomplete poll storage write.');
            }
            if (!fflush($stream)) throw new RuntimeException('Cannot flush poll storage.');
            if (function_exists('fsync') && !fsync($stream)) throw new RuntimeException('Cannot sync poll storage.');
        } finally {
            if (!fclose($stream)) throw new RuntimeException('Cannot close poll storage.');
        }
        $performReplace = $replace ?? static fn(string $from, string $to): bool => rename($from, $to);
        if (!$performReplace($temp, $path)) throw new RuntimeException('Cannot replace poll storage.');
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

function encode_poll_snapshot(array $polls): string {
    return json_encode($polls, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function encode_limited_poll_snapshot(array $polls, int $maxBytes): string {
    $encoded = encode_poll_snapshot($polls);
    if (strlen($encoded) > $maxBytes) throw new CapacityLimitException('storage');
    return $encoded;
}

function mutation_storage_limit(int $maxStorageBytes): int {
    if ($maxStorageBytes < 0 || $maxStorageBytes > NOXPOLL_MAX_STORAGE_BYTES) {
        throw new InvalidArgumentException('Invalid storage capacity test limit.');
    }
    return $maxStorageBytes;
}

/**
 * While var/maintenance exists (next to polls.json) nothing is read or written. Its content is a key of at least
 * 16 characters; a browser that opened /?maintenance=KEY may still use the site to check a storage change.
 */
function maintenance_path(): string { return dirname(data_path()).'/maintenance'; }
function maintenance_key(): ?string {
    clearstatcache(true, maintenance_path());
    if (!file_exists(maintenance_path())) return null;
    $key = trim((string)@file_get_contents(maintenance_path(), false, null, 0, 256));
    return strlen($key) >= 16 ? $key : '';
}
function maintenance_key_matches(mixed $input): bool {
    $key = maintenance_key();
    return $key !== null && $key !== '' && is_string($input) && hash_equals($key, $input);
}
function require_open_storage(): void {
    if (maintenance_key() !== null && !maintenance_key_matches($_COOKIE['noxpoll_maintenance'] ?? null)) {
        throw new PollStorageUnavailableException('Maintenance.');
    }
}

/**
 * All readers and writers use one stable lock, independent of the replaced data file.
 * Storage must already exist: a missing directory or polls.json is never treated as an empty
 * database. First installation explicitly creates polls.json containing [] (docs/DEPLOYMENT.md).
 */
function with_polls(callable $action, bool $write = false, ?callable $writeWhen = null, ?callable $afterAction = null, ?callable $replace = null, ?int $maxStorageBytes = null): mixed {
    require_open_storage();
    $path = data_path();
    if (!is_dir(dirname($path))) throw new PollStorageUnavailableException('Poll storage directory missing.');
    // Expected filesystem failures become typed exceptions; @ keeps native warnings (with paths) out of responses.
    $lock = @fopen($path.'.lock', 'c');
    if ($lock === false) throw new PollStorageUnavailableException('Poll storage lock unavailable.');
    try {
        if (!@flock($lock, $write ? LOCK_EX : LOCK_SH)) throw new PollStorageUnavailableException('Poll storage busy.');
        // Checked under the lock, so no locked writer can initialize storage after the check.
        if (!is_file($path)) throw new PollStorageUnavailableException('Poll storage missing.');
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') throw new PollStorageUnavailableException('Cannot read valid poll storage.');
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new PollStorageUnavailableException('Invalid poll storage.', 0, $error);
        }
        if (!is_array($data)) throw new PollStorageUnavailableException('Invalid poll storage.');
        $result = $action($data);
        if ($write && ($writeWhen === null || $writeWhen($result))) {
            $encoded = $maxStorageBytes === null
                ? encode_poll_snapshot($data)
                : encode_limited_poll_snapshot($data, $maxStorageBytes);
            write_poll_file($path, $encoded, $replace);
        }
        if ($afterAction !== null) $afterAction($result);
        return $result;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

/**
 * One poll, whichever storage is in use. $action receives it by reference, or null if it does not exist;
 * setting it to null deletes it. The optional storage limit applies to the file only.
 */
function with_poll(string $id, callable $action, bool $write = false, ?int $maxStorageBytes = null): mixed {
    if (database_enabled()) return with_database_poll($id, $action, $write);
    return with_polls(static function (array &$polls) use ($id, $action): mixed {
        $poll = $polls[$id] ?? null;
        $result = $action($poll);
        if ($poll === null) unset($polls[$id]); else $polls[$id] = $poll;
        return $result;
    }, $write, null, null, null, $maxStorageBytes);
}

/** @param callable(string): bool $used */
function unused_poll_id(callable $used): string {
    for ($attempt = 0; $attempt < 10; ++$attempt) {
        $candidate = new_poll_id();
        if (!$used($candidate)) return $candidate;
    }
    throw new RuntimeException('Cannot generate a unique poll ID.');
}

function purge_expired_polls(DateTimeImmutable $now, ?callable $replace = null): int {
    return with_polls(
        fn(&$polls): int => purge_expired_polls_in($polls, $now),
        true,
        static fn(int $purged): bool => $purged > 0,
        null,
        $replace
    );
}

function retention_cleanup_marker_path(): string {
    return data_path().'.retention-cleanup-date';
}

function retention_cleanup_marker_date(string $path): ?string {
    if (!file_exists($path)) return null;
    if (!is_file($path)) throw new RuntimeException('Invalid retention cleanup marker.');
    $contents = file_get_contents($path);
    if ($contents === false) throw new RuntimeException('Cannot read retention cleanup marker.');
    $date = trim($contents);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) return null;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $parsed->format('Y-m-d') !== $date) return null;
    return $date;
}

function run_daily_retention_cleanup(DateTimeImmutable $now, ?callable $replace = null): int {
    $utcNow = $now->setTimezone(new DateTimeZone('UTC'));
    if (database_enabled()) return database_daily_cleanup($utcNow);
    $today = $utcNow->format('Y-m-d');
    $marker = retention_cleanup_marker_path();
    if (retention_cleanup_marker_date($marker) === $today) return 0;
    $result = with_polls(
        function (&$polls) use ($today,$utcNow,$marker): array {
            if (retention_cleanup_marker_date($marker) === $today) return ['due'=>false,'purged'=>0];
            return ['due'=>true,'purged'=>purge_expired_polls_in($polls,$utcNow)];
        },
        true,
        static fn(array $result): bool => $result['due'] && $result['purged'] > 0,
        static function (array $result) use ($marker,$today): void {
            if ($result['due']) write_poll_file($marker, $today."\n");
        },
        $replace
    );
    return $result['purged'];
}

function rate_limit_state_path(): string { return data_path().'.ratelimit.json'; }
function rate_limit_key_path(): string { return data_path().'.ratelimit.key'; }

/** IPv4-mapped IPv6 counts as IPv4; IPv6 clients are grouped by their /64 prefix. */
function rate_limit_client_identity(string $remoteAddr): string {
    if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) return 'unknown';
    $binary = inet_pton($remoteAddr);
    if ($binary === false) return 'unknown';
    if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) $binary = substr($binary, 12);
    return strlen($binary) === 4 ? 'ipv4:'.inet_ntop($binary) : 'ipv6:'.bin2hex(substr($binary, 0, 8)).'/64';
}

function rate_limit_key(string $path): string {
    if (!file_exists($path)) {
        if (file_exists(rate_limit_state_path())) throw new RuntimeException('Missing rate-limit key for existing state.');
        write_poll_file($path, bin2hex(random_bytes(32))."\n");
    }
    if (!is_file($path)) throw new RuntimeException('Invalid rate-limit key.');
    $raw = file_get_contents($path);
    if ($raw === false || !preg_match('/^[a-f0-9]{64}\n?$/D', $raw)) throw new RuntimeException('Invalid rate-limit key.');
    return hex2bin(trim($raw));
}

function read_rate_limit_entries(string $path): array {
    if (!file_exists($path)) return [];
    if (!is_file($path)) throw new RuntimeException('Invalid rate-limit storage.');
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') throw new RuntimeException('Cannot read rate-limit storage.');
    $state = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($state) || array_keys($state) !== ['version', 'entries'] || $state['version'] !== 1 || !is_array($state['entries'])) {
        throw new RuntimeException('Invalid rate-limit storage.');
    }
    foreach ($state['entries'] as $hash => $entry) {
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash) || !is_array($entry)
            || array_keys($entry) !== ['action', 'expires', 'count']
            || !is_string($entry['action']) || !is_int($entry['expires']) || !is_int($entry['count']) || $entry['count'] < 1) {
            throw new RuntimeException('Invalid rate-limit storage.');
        }
    }
    return $state['entries'];
}

/**
 * Counts one attempt in a fixed per-client window, stored apart from poll data.
 * Returns 0 when permitted, otherwise the seconds until the window ends.
 * $now, $limits and $maxEntries are deterministic test seams; request handling omits them.
 */
function consume_rate_limit(string $action, string $remoteAddr, ?int $now = null, ?array $limits = null, int $maxEntries = NOXPOLL_RATE_LIMIT_MAX_ENTRIES): int {
    $rule = ($limits ?? NOXPOLL_RATE_LIMITS)[$action] ?? null;
    if (!is_array($rule) || !is_int($rule['limit'] ?? null) || !is_int($rule['window'] ?? null)
        || $rule['limit'] < 1 || $rule['window'] < 1 || $maxEntries < 1) {
        throw new InvalidArgumentException('Invalid rate-limit configuration.');
    }
    $now ??= time();
    $statePath = rate_limit_state_path();
    $directory = dirname($statePath);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Rate-limit directory unavailable.');
    }
    $lock = fopen($statePath.'.lock', 'c');
    if ($lock === false) throw new RuntimeException('Rate-limit lock unavailable.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Rate-limit storage busy.');
        $key = rate_limit_key(rate_limit_key_path());
        $entries = read_rate_limit_entries($statePath);
        $stored = $entries;
        $hash = hash_hmac('sha256', $action."\n".rate_limit_client_identity($remoteAddr), $key);
        foreach ($entries as $entryHash => $entry) {
            // A window ending further ahead than its length means the clock moved backwards.
            if ($entry['expires'] <= $now || ($entryHash === $hash && $entry['expires'] - $now > $rule['window'])) {
                unset($entries[$entryHash]);
            }
        }
        $entry = $entries[$hash] ?? null;
        $retryAfter = 0;
        if ($entry !== null && $entry['count'] >= $rule['limit']) {
            $retryAfter = $entry['expires'] - $now;
        } elseif ($entry !== null) {
            ++$entries[$hash]['count'];
        } else {
            while (count($entries) >= $maxEntries) {
                $oldest = null;
                foreach ($entries as $entryHash => $candidate) {
                    if ($oldest === null || $candidate['expires'] < $entries[$oldest]['expires']) $oldest = $entryHash;
                }
                unset($entries[$oldest]);
            }
            $entries[$hash] = ['action' => $action, 'expires' => $now + $rule['window'], 'count' => 1];
        }
        if ($entries !== $stored) {
            write_poll_file($statePath, json_encode(['version' => 1, 'entries' => $entries], JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR));
        }
        return $retryAfter;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

/** One line of user text, limited by characters (never cuts inside a UTF-8 sequence). Invalid UTF-8 becomes empty. */
/** Replaces invalid UTF-8 with U+FFFD, so that user input can always be cut and stored. */
/**
 * Earliest selectable day of a new poll: the date on the creator's device if it is at most one day away from the
 * server's UTC date (every time zone is), otherwise the UTC date. The value is only used for this check, never stored.
 */
function earliest_poll_date(mixed $deviceDate, DateTimeImmutable $now): string {
    $utc = $now->setTimezone(new DateTimeZone('UTC'));
    $today = $utc->format('Y-m-d');
    $plausible = [$utc->modify('-1 day')->format('Y-m-d'), $today, $utc->modify('+1 day')->format('Y-m-d')];
    return in_array($deviceDate, $plausible, true) ? $deviceDate : $today;
}
function valid_utf8(string $value): string {
    return (string)json_decode((string)json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
}

/** Multi-line user text cut by characters (like maxlength, a line break counts once). Needs no mbstring. */
function clean_text(mixed $value, int $maxCharacters): string {
    if (!is_string($value)) return '';
    $text = trim(str_replace(["\r\n", "\r"], "\n", valid_utf8($value)));
    preg_match('/^.{0,'.$maxCharacters.'}/su', $text, $match);
    return trim($match[0] ?? '');
}

function clean_line(mixed $value, int $maxCharacters): string {
    if (!is_string($value)) return '';
    $value = valid_utf8($value);
    $line = preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $value);
    if ($line === null) return '';
    preg_match('/^.{0,'.$maxCharacters.'}/u', trim($line), $match);
    return trim($match[0] ?? '');
}

/**
 * Host settings with the defaults for polls stored before the settings existed.
 * "Prefer on site" only means something while participants may answer "online only".
 */
function poll_settings(array $poll): array {
    $allowOnline = ($poll['allowOnline'] ?? false) === true;
    return [
        'location' => is_string($poll['location'] ?? null) ? $poll['location'] : '',
        'allowMaybe' => ($poll['allowMaybe'] ?? true) !== false,
        'allowOnline' => $allowOnline,
        'preferOnsite' => $allowOnline && ($poll['preferOnsite'] ?? false) === true,
        'onlineDays' => array_values(array_intersect($poll['dates'] ?? [], is_array($poll['onlineDays'] ?? null) ? $poll['onlineDays'] : [])),
    ];
}

/** How one stored answer is shown: yes, yes-online, maybe, maybe-online, no or '' (open). */
function answer_kind(array $voter, string $date, array $settings): string {
    $choice = $voter['votes'][$date] ?? '';
    if ($choice !== 'yes' && $choice !== 'maybe') return $choice === 'no' ? 'no' : '';
    $online = in_array($date, $settings['onlineDays'], true)
        || ($settings['allowOnline'] && in_array($date, is_array($voter['online'] ?? null) ? $voter['online'] : [], true));
    return $online ? $choice.'-online' : $choice;
}

/**
 * Ranking rule of docs/UI_DESIGN.md. public/assets/rank.js mirrors it for the live preview;
 * tests/test_ranking.py keeps both identical.
 *
 * @param list<int> $required indexes into $poll['voters'] of people who have to attend
 * @return array{ranked: list<array>, winners: list<string>}
 */
function rank_dates(array $poll, array $required = []): array {
    $settings = poll_settings($poll);
    $days = [];
    foreach ($poll['dates'] as $index => $date) {
        $day = ['date'=>$date,'index'=>$index,'yes'=>0,'yesOnline'=>0,'maybe'=>0,'no'=>0,'online'=>0,'missing'=>0,
            'net'=>in_array($date, $settings['onlineDays'], true)];
        foreach ($poll['voters'] as $voterIndex => $voter) {
            $kind = answer_kind($voter, $date, $settings);
            if ($kind === 'yes') ++$day['yes'];
            elseif ($kind === 'yes-online') { ++$day['yesOnline']; ++$day['online']; }
            elseif ($kind === 'maybe' || $kind === 'maybe-online') { ++$day['maybe']; if ($kind === 'maybe-online') ++$day['online']; }
            elseif ($kind === 'no') { ++$day['no']; if (in_array($voterIndex, $required, true)) ++$day['missing']; }
        }
        $day['can'] = $day['yes'] + $day['yesOnline'] + $day['maybe'];
        $day['total'] = $day['can'] + $day['no'];
        // Doubled so that "two online only answers weigh as much as one No" stays in integers.
        $day['weight'] = 2 * $day['no'] + ($settings['preferOnsite'] && !$day['net'] ? $day['online'] : 0);
        $days[] = $day;
    }
    if ($settings['preferOnsite']) {
        // An online-only day goes behind every on-site day that at least as many can attend.
        // Done through the weight, not pairwise, so the order cannot contradict itself.
        $onsite = array_filter($days, static fn(array $day): bool => !$day['net']);
        foreach ($days as &$day) {
            if (!$day['net']) continue;
            foreach ($onsite as $other) {
                if ($other['missing'] === $day['missing'] && $other['can'] >= $day['can']) $day['weight'] = max($day['weight'], $other['weight']);
            }
        }
        unset($day);
    }
    $key = static fn(array $day): array => [$day['missing'], $day['weight'], $settings['preferOnsite'] && $day['net'] ? 1 : 0, $day['no'], -$day['yes'], -$day['yesOnline']];
    usort($days, static fn(array $a, array $b): int => ($key($a) <=> $key($b)) ?: ($a['index'] <=> $b['index']));
    $winners = [];
    foreach ($days as $day) {
        if ($key($day) === $key($days[0])) $winners[] = $day['date'];
    }
    return ['ranked'=>$days,'winners'=>$winners];
}

/** The optional lower storage limit is a deterministic boundary-test seam. */
function create_poll(string $title, string $description, array $dates, int $maxStorageBytes = NOXPOLL_MAX_STORAGE_BYTES, array $options = []): array {
    $manage = new_token(24);
    $build = static function (string $id) use ($title, $description, $dates, $options, $manage): array {
        $settings = poll_settings($options + ['dates'=>$dates]);
        $settings['location'] = clean_line($settings['location'], NOXPOLL_MAX_LOCATION_LENGTH);
        $poll = ['id'=>$id,'title'=>$title,'description'=>$description,'dates'=>$dates,
            'ownerHash'=>token_hash($manage),'closed'=>false,'createdAt'=>gmdate('c'),'retentionPolicy'=>'anonymous_v1','voters'=>[]] + $settings;
        $zone = poll_has_times($poll) ? valid_time_zone($options['timeZone'] ?? null) : null;
        return $zone === null ? $poll : $poll + ['timeZone'=>$zone];
    };
    $limit = mutation_storage_limit($maxStorageBytes);
    if (database_enabled()) return [database_create_poll($build)['id'], $manage];
    return with_polls(static function (&$polls) use ($build, $manage): array {
        if (count($polls) >= NOXPOLL_MAX_STORED_POLLS) throw new CapacityLimitException('polls');
        $id = unused_poll_id(static fn(string $candidate): bool => array_key_exists($candidate, $polls));
        $polls[$id] = $build($id);
        return [$id, $manage];
    }, true, null, null, null, $limit);
}
function find_poll(string $id, ?DateTimeImmutable $now = null): ?array {
    if (!valid_poll_id($id)) return null;
    return with_poll($id, static fn(?array $poll): ?array =>
        $poll === null || poll_expired($poll, $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'))) ? null : $poll);
}
/** An expired poll stays deletable for its host until the daily cleanup removes it. */
function is_expired_poll_of(string $id, string $manage, ?DateTimeImmutable $now = null): bool {
    return with_poll($id, static fn(?array $poll): bool => $poll !== null && is_string($poll['ownerHash'] ?? null)
        && hash_equals($poll['ownerHash'], token_hash($manage))
        && poll_expired($poll, $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'))));
}
/** The optional lower storage limit is a deterministic boundary-test seam. */
function record_vote(string $pollId, string $name, array $votes, ?string $proof, ?DateTimeImmutable $now = null, int $maxStorageBytes = NOXPOLL_MAX_STORAGE_BYTES, array $online = [], string $comment = ''): string {
    return with_poll($pollId, function (?array &$poll) use ($name, $votes, $proof, $now, $online, $comment) {
        if ($poll === null) throw new PollRequestException('notFound');
        if (poll_expired($poll, $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))) throw new PollRequestException('expired');
        if ($poll['closed']) throw new PollClosedException('This poll is closed.');
        $submittedDates = array_keys($votes);
        $expectedDates = $poll['dates'];
        sort($submittedDates);
        sort($expectedDates);
        if ($submittedDates !== $expectedDates) throw new PollRequestException('answersMissing');
        $settings = poll_settings($poll);
        $choices = $settings['allowMaybe'] ? ['yes','maybe','no'] : ['yes','no'];
        foreach ($poll['dates'] as $date) {
            if (!isset($votes[$date]) || !in_array($votes[$date], $choices, true)) {
                throw new PollRequestException('answersMissing');
            }
        }
        // "Online only" is stored only where the participant could choose it.
        $extras = [];
        if ($settings['allowOnline']) {
            $chosen = array_values(array_filter($poll['dates'], static fn(string $date): bool =>
                in_array($date, $online, true) && $votes[$date] !== 'no' && !in_array($date, $settings['onlineDays'], true)));
            if ($chosen) $extras['online'] = $chosen;
        }
        $comment = clean_line($comment, NOXPOLL_MAX_COMMENT_LENGTH);
        if ($comment !== '') $extras['comment'] = $comment;
        $found = null;
        if ($proof) foreach ($poll['voters'] as $i=>$voter) {
            if (hash_equals($voter['proofHash'], token_hash($proof))) { $found=$i; break; }
        }
        if ($found === null) {
            if (count($poll['voters']) >= NOXPOLL_MAX_PARTICIPANTS_PER_POLL) throw new CapacityLimitException('participants');
            do { $code = new_participant_code(); } while (proof_for_code($poll, $code) !== null);
            $salt = new_token(16);
            $proof = code_proof($code, $salt);
            $poll['voters'][] = ['name'=>$name,'votes'=>$votes,'proofHash'=>token_hash($proof),'codeSalt'=>$salt,'updatedAt'=>gmdate('c')] + $extras;
        } else {
            $poll['voters'][$found]['name']=$name;
            $poll['voters'][$found]['votes']=$votes;
            $poll['voters'][$found]['updatedAt']=gmdate('c');
            unset($poll['voters'][$found]['online'], $poll['voters'][$found]['comment']);
            $poll['voters'][$found] += $extras;
        }
        return $proof;
    }, true, mutation_storage_limit($maxStorageBytes));
}
/** Returns the cookie value for a code typed in on another device. Reads only. */
function redeem_participant_code(string $pollId, mixed $input, ?DateTimeImmutable $now = null): string {
    $poll = find_poll($pollId, $now);
    if ($poll === null) throw new PollRequestException('notFound');
    if ($poll['closed']) throw new PollClosedException('This poll is closed.');
    $code = normalize_participant_code($input);
    $proof = $code === null ? null : proof_for_code($poll, $code);
    if ($proof === null) throw new PollRequestException('codeUnknown');
    return $proof;
}
/** Removes the participant's own answer completely; only a counter without name or time remains. */
function withdraw_vote(string $pollId, ?string $proof, ?DateTimeImmutable $now = null): void {
    with_poll($pollId, function (?array &$poll) use ($proof, $now): void {
        if ($poll === null) throw new PollRequestException('notFound');
        if (poll_expired($poll, $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))) throw new PollRequestException('expired');
        if ($poll['closed']) throw new PollClosedException('This poll is closed.');
        if ($proof) foreach ($poll['voters'] as $i=>$voter) {
            if (!hash_equals($voter['proofHash'], token_hash($proof))) continue;
            array_splice($poll['voters'], $i, 1);
            $poll['withdrawn'] = withdrawn_count($poll) + 1;
            return;
        }
        throw new PollRequestException('answerGone');
    }, true);
}
/** An (empty) file live-off next to polls.json stops the live updates, also in pages that are already open. */
function live_seconds(): int { return file_exists(dirname(data_path()).'/live-off') ? 0 : NOXPOLL_LIVE_SECONDS; }
/** The stored answer that belongs to the cookie of this browser. */
function own_answer(array $poll, mixed $proof): ?array {
    if (is_string($proof)) foreach ($poll['voters'] as $voter) if (hash_equals($voter['proofHash'], token_hash($proof))) return $voter;
    return null;
}
/**
 * What changes while a poll page is open, as its visitor may see it. Never includes proof or owner hashes.
 * `version` covers everything else in it, so equal versions mean that nothing has changed.
 */
function poll_state(array $poll, ?array $existing): array {
    // Names are not unique. The key tells people apart; the proof behind it holds a random salt and cannot be guessed from it.
    $voters = array_map(static fn(array $v): array => [
        'key'=>substr(hash('sha256', 'live:'.$v['proofHash']), 0, 12),
        'name'=>$v['name'], 'votes'=>(object)$v['votes'], 'online'=>$v['online'] ?? [], 'comment'=>$v['comment'] ?? '',
        'own'=>$existing !== null && $v['proofHash'] === $existing['proofHash'],
    ], $poll['voters']);
    // Says which stored answer in which state the form shows, without exposing its proof hash.
    $base = $existing === null ? '' : substr(hash('sha256', json_encode([$poll['id'] ?? '', $existing['proofHash'], $existing['name'], $existing['votes'], $existing['online'] ?? [], $existing['comment'] ?? ''], JSON_THROW_ON_ERROR)), 0, 24);
    $state = ['base'=>$base, 'closed'=>$poll['closed'], 'withdrawn'=>withdrawn_count($poll), 'voters'=>$voters];
    return ['version'=>substr(hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)), 0, 24)] + $state;
}
function withdrawn_count(array $poll): int { return max(0, is_int($poll['withdrawn'] ?? null) ? $poll['withdrawn'] : 0); }
function set_closed(string $id, string $manage, bool $closed, ?DateTimeImmutable $now = null): void {
    with_poll($id, function (?array &$poll) use ($manage,$closed,$now): void {
        if ($poll === null || !hash_equals($poll['ownerHash'], token_hash($manage))) {
            throw new PollRequestException('notAuthorized');
        }
        $evaluationTime = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (($poll['retentionPolicy'] ?? null) === 'anonymous_v1' && !is_bool($poll['closed'] ?? null)) {
            throw new DomainException('Invalid poll state.');
        }
        if (poll_expired($poll, $evaluationTime)) throw new PollRequestException('expired');
        if ($closed === ($poll['closed'] ?? false)) return;
        if (!$closed && ($poll['retentionPolicy'] ?? null) === 'anonymous_v1') {
            $openDeadline = anonymous_open_expiry($poll);
            if ($openDeadline === null || $evaluationTime->setTimezone(new DateTimeZone('UTC')) >= $openDeadline) {
                throw new PollRequestException('expired');
            }
        }
        $poll['closed']=$closed;
        if (($poll['retentionPolicy'] ?? null) === 'anonymous_v1') {
            if ($closed) $poll['closedAt']=$evaluationTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
            else unset($poll['closedAt']);
        }
    },true);
}
/** Host edit of title, description and location. Dates, answer settings, votes and retention timestamps stay as they are. */
function update_poll_info(string $id, string $manage, string $title, string $description, string $location, ?DateTimeImmutable $now = null, int $maxStorageBytes = NOXPOLL_MAX_STORAGE_BYTES): void {
    with_poll($id, function (?array &$poll) use ($manage,$title,$description,$location,$now): void {
        if ($poll === null || !hash_equals($poll['ownerHash'], token_hash($manage))) {
            throw new PollRequestException('notAuthorized');
        }
        if (poll_expired($poll, $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))) throw new PollRequestException('expired');
        if ($title === '') throw new PollRequestException('titleMissing');
        $poll['title'] = $title;
        $poll['description'] = $description;
        $poll['location'] = clean_line($location, NOXPOLL_MAX_LOCATION_LENGTH);
    }, true, mutation_storage_limit($maxStorageBytes));
}
function delete_poll(string $id, string $manage): void {
    with_poll($id, function (?array &$poll) use ($manage): void {
        if ($poll === null || !hash_equals($poll['ownerHash'], token_hash($manage))) {
            throw new PollRequestException('notAuthorized');
        }
        $poll = null;
    }, true);
}
function tally(array $poll): array {
    $totals = [];
    foreach ($poll['dates'] as $date) $totals[$date] = ['yes'=>0,'maybe'=>0,'no'=>0];
    foreach ($poll['voters'] as $voter) foreach ($voter['votes'] as $date=>$choice) {
        if (isset($totals[$date][$choice])) ++$totals[$date][$choice];
    }
    return $totals;
}
