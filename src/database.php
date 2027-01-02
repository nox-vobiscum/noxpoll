<?php
declare(strict_types=1);

/**
 * MariaDB storage (STORAGE-001). Loads and saves one poll in exactly the array shape that src/store.php works with,
 * so every domain rule exists once. Used as soon as database.conf exists next to polls.json; there is no fallback
 * from a failing database to the file. Messages never contain credentials, addresses or SQL.
 */
function database_config_path(): string {
    // The environment variable serves tests only and never applies to the configured staging site.
    return (defined('NOXPOLL_STAGING_DATA_PATH') ? '' : (string)getenv('NOXPOLL_DATABASE_CONFIG')) ?: dirname(data_path()).'/database.conf';
}

function database_enabled(): bool {
    clearstatcache(true, database_config_path());
    return file_exists(database_config_path()) || is_link(database_config_path());
}

/** Lines of the form "key = value"; everything after the first "=" belongs to the value. */
function database_config(string $path): array {
    $raw = is_file($path) ? @file_get_contents($path, false, null, 0, 4096) : false;
    if ($raw === false) throw new PollStorageUnavailableException('Cannot read database settings.');
    $config = ['host'=>'localhost', 'port'=>''];
    foreach (preg_split('/\R/', preg_replace('/^\xEF\xBB\xBF/', '', $raw)) as $line) {
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) continue;
        $parts = explode('=', $line, 2);
        $key = trim($parts[0]);
        if (count($parts) !== 2 || !in_array($key, ['host','port','name','user','password'], true)) {
            throw new PollStorageUnavailableException('Invalid database settings.');
        }
        $config[$key] = trim($parts[1]);
    }
    foreach (['host','name','user','password'] as $key) {
        if (($config[$key] ?? '') === '') throw new PollStorageUnavailableException('Incomplete database settings.');
    }
    // These two end up in the DSN, where a semicolon would start another option.
    if (!preg_match('/^[A-Za-z0-9._-]+$/D', $config['host']) || !preg_match('/^[A-Za-z0-9_$-]+$/D', $config['name'])
        || !preg_match('/^\d{0,5}$/D', $config['port'])) {
        throw new PollStorageUnavailableException('Invalid database settings.');
    }
    return $config;
}

/** One connection per request. A failed attempt is remembered, so one request waits for a dead server only once. */
function database(bool $reset = false): ?PDO {
    static $connection = null, $openedFor = null, $failed = false;
    if ($reset) { $connection = null; $openedFor = null; $failed = false; return null; }
    $path = database_config_path();
    if ($openedFor === $path) {
        if ($failed) throw new PollStorageUnavailableException('Cannot connect to the database.');
        if ($connection !== null) return $connection;
    }
    $openedFor = $path; $connection = null; $failed = true;
    $config = database_config($path);
    if (!extension_loaded('pdo_mysql')) throw new PollStorageUnavailableException('Database driver missing.');
    try {
        $opened = new PDO('mysql:host='.$config['host'].($config['port'] === '' ? '' : ';port='.$config['port'])
            .';dbname='.$config['name'].';charset=utf8mb4', $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        $opened->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION', innodb_lock_wait_timeout=5");
    } catch (PDOException $error) {
        // The original exception names the server and the user, so it is neither logged nor chained.
        throw new PollStorageUnavailableException('Cannot connect to the database (code '.(int)$error->getCode().').');
    }
    $failed = false;
    return $connection = $opened;
}

/**
 * Runs $action in one transaction and repeats it after a deadlock or lock timeout, so $action must only depend on
 * what it reads. Writers lock the poll row first and read everything else afterwards (READ COMMITTED is then exact);
 * readers see one consistent snapshot of a poll.
 */
function database_transaction(callable $action, bool $write): mixed {
    require_open_storage();
    for ($attempt = 1; ; ++$attempt) {
        $db = database();
        try {
            $db->exec('SET TRANSACTION ISOLATION LEVEL '.($write ? 'READ COMMITTED' : 'REPEATABLE READ, READ ONLY'));
            $db->beginTransaction();
            $result = $action($db);
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            try { if ($db->inTransaction()) $db->rollBack(); } catch (PDOException) { /* The server drops the open transaction itself. */ }
            if (!$error instanceof PDOException) throw $error;
            $code = (int)($error->errorInfo[1] ?? 0);
            if (!in_array($code, [1020, 1205, 1213], true) || $attempt >= 5) {
                throw new PollStorageUnavailableException('Database request failed (code '.$code.').');
            }
            usleep(random_int(5000, 20000) * $attempt);
        }
    }
}

function database_rows(PDO $db, string $sql, array $values = []): array {
    $statement = $db->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll();
}

function database_insert(PDO $db, string $table, array $row): int {
    $columns = array_keys($row);
    $db->prepare("INSERT INTO $table (".implode(',', $columns).') VALUES ('.implode(',', array_fill(0, count($row), '?')).')')->execute(array_values($row));
    return (int)$db->lastInsertId();
}

/** Stored UTC time as text, null for an absent value. Anything unreadable is refused instead of being dropped. */
function database_time(mixed $value): ?string {
    if ($value === null) return null;
    $time = retention_timestamp($value);
    if ($time === null) throw new UnexpectedValueException('Unreadable timestamp.');
    return $time->format('Y-m-d H:i:s');
}

function poll_row(array $poll): array {
    $settings = poll_settings($poll);
    return [
        'id'=>$poll['id'], 'title'=>$poll['title'], 'description'=>$poll['description'], 'location'=>$settings['location'],
        'allow_maybe'=>(int)$settings['allowMaybe'], 'allow_online'=>(int)$settings['allowOnline'], 'prefer_onsite'=>(int)$settings['preferOnsite'],
        'owner_hash'=>$poll['ownerHash'], 'closed'=>(int)$poll['closed'],
        'created_at'=>database_time($poll['createdAt'] ?? null), 'closed_at'=>database_time($poll['closedAt'] ?? null),
        'retention_policy'=>$poll['retentionPolicy'] ?? null, 'withdrawn'=>withdrawn_count($poll),
        'time_zone'=>$poll['timeZone'] ?? null,
    ];
}

/** Minutes after midnight, as poll_options stores times. */
function time_minutes(string $time): ?int {
    return $time === '' ? null : 60 * (int)substr($time, 0, 2) + (int)substr($time, 3, 2);
}

/** The date of src/store.php for a row of poll_options. */
function date_from_option(array $row): string {
    $text = static fn(mixed $minutes): string => sprintf('%02d:%02d', intdiv((int)$minutes, 60), (int)$minutes % 60);
    if (($row['starts_at'] ?? null) === null) return $row['day'];
    return $row['day'].'T'.$text($row['starts_at']).(($row['ends_at'] ?? null) === null ? '' : '/'.$text($row['ends_at']));
}

function option_rows(array $poll): array {
    $rows = [];
    foreach ($poll['dates'] as $position=>$date) {
        [$start, $end] = explode('/', date_time($date)) + [1=>''];
        $rows[] = ['poll_id'=>$poll['id'], 'position'=>$position, 'day'=>date_day($date), 'starts_at'=>time_minutes($start), 'ends_at'=>time_minutes($end), 'online_only'=>(int)in_array($date, poll_settings($poll)['onlineDays'], true)];
    }
    return $rows;
}

function voter_row(string $pollId, array $voter): array {
    return ['poll_id'=>$pollId, 'name'=>$voter['name'], 'comment'=>$voter['comment'] ?? '', 'proof_hash'=>$voter['proofHash'],
        'code_salt'=>$voter['codeSalt'] ?? null, 'updated_at'=>database_time($voter['updatedAt'] ?? null)];
}

/** @param array<string,int> $optionIds option number by date */
function answer_rows(array $voter, int $voterId, array $optionIds): array {
    $rows = [];
    foreach ($optionIds as $date=>$optionId) {
        if (!isset($voter['votes'][$date])) continue;
        $rows[] = ['voter_id'=>$voterId, 'option_id'=>$optionId, 'choice'=>$voter['votes'][$date], 'online'=>(int)in_array($date, $voter['online'] ?? [], true)];
    }
    return $rows;
}

/** The array shape of src/store.php. Options come in their order, voters in the order in which they answered. */
function poll_from_rows(array $row, array $options, array $voters, array $answers): array {
    $time = static fn(?string $value): ?string => $value === null ? null : str_replace(' ', 'T', $value).'+00:00';
    $dates = array_combine(array_column($options, 'id'), array_map('date_from_option', $options));
    $answersByVoter = [];
    foreach ($answers as $answer) $answersByVoter[$answer['voter_id']][$answer['option_id']] = $answer;
    $poll = ['id'=>$row['id'], 'title'=>$row['title'], 'description'=>$row['description'], 'dates'=>array_values($dates),
        'ownerHash'=>$row['owner_hash'], 'closed'=>(bool)$row['closed']];
    if ($row['created_at'] !== null) $poll['createdAt'] = $time($row['created_at']);
    if ($row['retention_policy'] !== null) $poll['retentionPolicy'] = $row['retention_policy'];
    $poll['voters'] = [];
    foreach ($voters as $stored) {
        $votes = []; $online = [];
        foreach ($dates as $optionId=>$date) {
            $answer = $answersByVoter[$stored['id']][$optionId] ?? null;
            if ($answer === null) continue;
            $votes[$date] = $answer['choice'];
            if ($answer['online']) $online[] = $date;
        }
        $voter = ['name'=>$stored['name'], 'votes'=>$votes, 'proofHash'=>$stored['proof_hash']];
        if ($stored['code_salt'] !== null) $voter['codeSalt'] = $stored['code_salt'];
        if ($stored['updated_at'] !== null) $voter['updatedAt'] = $time($stored['updated_at']);
        if ($online) $voter['online'] = $online;
        if ($stored['comment'] !== '') $voter['comment'] = $stored['comment'];
        $poll['voters'][] = $voter;
    }
    $poll += ['location'=>$row['location'], 'allowMaybe'=>(bool)$row['allow_maybe'], 'allowOnline'=>(bool)$row['allow_online'],
        'preferOnsite'=>(bool)$row['prefer_onsite'], 'onlineDays'=>array_map('date_from_option', array_values(array_filter($options, static fn(array $option): bool => (bool)$option['online_only'])))];
    if (($row['time_zone'] ?? null) !== null) $poll['timeZone'] = $row['time_zone'];
    if ((int)$row['withdrawn'] > 0) $poll['withdrawn'] = (int)$row['withdrawn'];
    if ($row['closed_at'] !== null) $poll['closedAt'] = $time($row['closed_at']);
    return $poll;
}

/** @return array{poll: array, options: array<string,int>, voters: array<string,int>}|null */
function database_load_poll(PDO $db, string $id, bool $lock): ?array {
    if (!valid_poll_id($id)) return null;
    $row = database_rows($db, 'SELECT * FROM polls WHERE id=?'.($lock ? ' FOR UPDATE' : ''), [$id])[0] ?? null;
    if ($row === null) return null;
    $options = database_rows($db, 'SELECT * FROM poll_options WHERE poll_id=? ORDER BY position', [$id]);
    $voters = database_rows($db, 'SELECT * FROM voters WHERE poll_id=? ORDER BY id', [$id]);
    $answers = database_rows($db, 'SELECT answers.* FROM voters JOIN answers ON answers.voter_id=voters.id WHERE voters.poll_id=?', [$id]);
    $poll = poll_from_rows($row, $options, $voters, $answers);
    return ['poll'=>$poll, 'options'=>array_combine($poll['dates'], array_map('intval', array_column($options, 'id'))), 'voters'=>array_map('intval', array_column($voters, 'id', 'proof_hash'))];
}

function database_insert_poll(PDO $db, array $poll): void {
    if ($poll['voters'] !== []) throw new LogicException('A new poll has no answers.');
    database_insert($db, 'polls', poll_row($poll));
    foreach (option_rows($poll) as $row) database_insert($db, 'poll_options', $row);
}

/** Writes only what changed. The identity of an answer is its proof hash, which never changes. */
function database_save_changes(PDO $db, array $loaded, ?array $poll): void {
    $before = $loaded['poll'];
    if ($poll === $before) return;
    if ($poll === null) {
        $db->prepare('DELETE FROM polls WHERE id=?')->execute([$before['id']]);
        return;
    }
    if (option_rows($poll) !== option_rows($before)) throw new LogicException('Changing dates is not supported.');
    $changed = array_diff_assoc(poll_row($poll), poll_row($before));
    if ($changed) {
        $db->prepare('UPDATE polls SET '.implode(',', array_map(static fn(string $column): string => $column.'=?', array_keys($changed))).' WHERE id=?')
            ->execute([...array_values($changed), $before['id']]);
    }
    $known = array_column($before['voters'], null, 'proofHash');
    $kept = [];
    foreach ($poll['voters'] as $voter) {
        $hash = $voter['proofHash'];
        $kept[$hash] = true;
        if (($known[$hash] ?? null) === $voter) continue;
        $row = voter_row($before['id'], $voter);
        if (isset($known[$hash])) {
            $voterId = $loaded['voters'][$hash];
            $db->prepare('UPDATE voters SET name=?, comment=?, updated_at=? WHERE id=?')->execute([$row['name'], $row['comment'], $row['updated_at'], $voterId]);
        } else {
            $voterId = database_insert($db, 'voters', $row);
        }
        $save = $db->prepare('INSERT INTO answers (voter_id,option_id,choice,online) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE choice=VALUES(choice), online=VALUES(online)');
        foreach (answer_rows($voter, $voterId, $loaded['options']) as $answer) $save->execute(array_values($answer));
    }
    foreach (array_diff_key($known, $kept) as $hash=>$voter) {
        $db->prepare('DELETE FROM voters WHERE id=?')->execute([$loaded['voters'][$hash]]);
    }
}

function with_database_poll(string $id, callable $action, bool $write): mixed {
    return database_transaction(static function (PDO $db) use ($id, $action, $write): mixed {
        $loaded = database_load_poll($db, $id, $write);
        $poll = $loaded['poll'] ?? null;
        $result = $action($poll);
        if ($write && $loaded !== null) database_save_changes($db, $loaded, $poll);
        return $result;
    }, $write);
}

/** Locks one row of app_state until the transaction ends. Missing rows mean missing tables, never a fresh start. */
function database_locked_state(PDO $db, string $name): string {
    $row = database_rows($db, 'SELECT value FROM app_state WHERE name=? FOR UPDATE', [$name])[0] ?? null;
    if ($row === null) throw new PollStorageUnavailableException('Database state missing.');
    return $row['value'];
}

/** @param callable(string): array $build the complete new poll for an unused ID */
function database_create_poll(callable $build): array {
    return database_transaction(static function (PDO $db) use ($build): array {
        database_locked_state($db, 'poll_limit');
        if ((int)database_rows($db, 'SELECT COUNT(*) AS number FROM polls')[0]['number'] >= NOXPOLL_MAX_STORED_POLLS) throw new CapacityLimitException('polls');
        $id = unused_poll_id(static fn(string $candidate): bool => database_rows($db, 'SELECT 1 FROM polls WHERE id=?', [$candidate]) !== []);
        $poll = $build($id);
        database_insert_poll($db, $poll);
        return $poll;
    }, true);
}

/** Deleting a full poll removes thousands of answers and runs inside a visitor's request, so a backlog is spread over several. */
const NOXPOLL_CLEANUP_BATCH = 20;

/**
 * Same rules as the file: once per UTC day, anonymous polls with valid metadata only. If more than one batch has
 * expired, the day stays open and the next request continues.
 */
function database_daily_cleanup(DateTimeImmutable $utcNow): int {
    $today = $utcNow->format('Y-m-d');
    $last = database_transaction(static fn(PDO $db): ?string => database_rows($db, "SELECT value FROM app_state WHERE name='cleanup_date'")[0]['value'] ?? null, false);
    if ($last === $today) return 0;
    return database_transaction(static function (PDO $db) use ($utcNow, $today): int {
        if (database_locked_state($db, 'cleanup_date') === $today) return 0;
        $purged = 0;
        $candidates = database_rows($db, "SELECT id FROM polls WHERE retention_policy='anonymous_v1' AND ((closed=0 AND created_at<=?) OR (closed=1 AND closed_at<=?)) ORDER BY id",
            [$utcNow->modify('-180 days')->format('Y-m-d H:i:s'), $utcNow->modify('-30 days')->format('Y-m-d H:i:s')]);
        foreach ($candidates as $candidate) {
            if ($purged >= NOXPOLL_CLEANUP_BATCH) return $purged;
            // Checked again under the lock, because the host may have changed the poll in the meantime.
            $row = database_rows($db, 'SELECT * FROM polls WHERE id=? FOR UPDATE', [$candidate['id']])[0] ?? null;
            if ($row === null) continue;
            $poll = poll_from_rows($row, [], [], []);
            if (!valid_retention_metadata_for_cleanup($poll) || !poll_expired($poll, $utcNow)) continue;
            $db->prepare('DELETE FROM polls WHERE id=?')->execute([$row['id']]);
            ++$purged;
        }
        $db->prepare("UPDATE app_state SET value=? WHERE name='cleanup_date'")->execute([$today]);
        return $purged;
    }, true);
}
