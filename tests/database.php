<?php
declare(strict_types=1);

// Database rules that the shared scenarios cannot show. Started by tests/test_database.py with a private test database.
require __DIR__.'/database_bridge.php';

function verify(bool $condition, string $message): void { if (!$condition) throw new RuntimeException('FAILED: '.$message); }
function caught(callable $action): ?Throwable { try { $action(); } catch (Throwable $error) { return $error; } return null; }
/** Starts the same PHP snippet several times at once; {n} is the number of the process. */
function together(int $count, string $script): array {
    $running = [];
    for ($n = 0; $n < $count; ++$n) {
        $process = proc_open([PHP_BINARY, '-r', "require 'src/store.php'; ".str_replace('{n}', (string)$n, $script)], [1=>['pipe','w'], 2=>['pipe','w']], $pipes, dirname(__DIR__));
        $running[] = [$process, $pipes];
    }
    return array_map(static function (array $entry): string {
        $output = stream_get_contents($entry[1][1]).stream_get_contents($entry[1][2]);
        verify(proc_close($entry[0]) === 0, 'Parallel process: '.$output);
        return $output;
    }, $running);
}
$reset = static fn() => bridge_create(database());

// 1. Simultaneous answers: none is lost, none is mixed up, and the limit of 100 people holds.
$reset();
$dates = ['2030-06-05', '2030-06-06', '2030-06-07'];
[$id, $manage] = create_poll('Gleichzeitig', '', $dates);
$vote = static fn(int $start): string => '$n='.$start.'+{n}; $c=["yes","maybe","no"]; try { record_vote("'.$id.'","Person $n",["2030-06-05"=>$c[$n%3],"2030-06-06"=>$c[($n+1)%3],"2030-06-07"=>$c[($n+2)%3]],null); echo "ok"; } catch (CapacityLimitException $e) { echo $e->limit; }';
for ($round = 0; $round < 3; ++$round) verify(array_unique(together(30, $vote($round * 30))) === ['ok'], 'Ninety simultaneous answers are accepted');
$results = array_count_values(together(30, $vote(90)));
ksort($results);
verify($results === ['ok'=>10, 'participants'=>20], 'Exactly 100 people fit: '.json_encode($results));
$voters = find_poll($id)['voters'];
verify(count($voters) === 100 && count(array_unique(array_column($voters, 'name'))) === 100, 'Every accepted answer is stored once');
foreach ($voters as $voter) {
    $n = (int)substr($voter['name'], 7); $c = ['yes','maybe','no'];
    verify($voter['votes'] === ['2030-06-05'=>$c[$n % 3], '2030-06-06'=>$c[($n + 1) % 3], '2030-06-07'=>$c[($n + 2) % 3]], 'Answers stay with their person');
}

// 2. Simultaneous changes of one answer, withdrawals and answers in other polls do not disturb each other.
$reset();
[$id] = create_poll('Mischbetrieb', '', $dates);
[$other] = create_poll('Andere Umfrage', '', $dates);
$proof = record_vote($id, 'Fix', array_fill_keys($dates, 'yes'), null);
$leaving = [];
for ($n = 0; $n < 10; ++$n) $leaving[] = record_vote($id, "Geht $n", array_fill_keys($dates, 'no'), null);
together(30, '$n={n}; $d=["2030-06-05","2030-06-06","2030-06-07"]; $gone='.var_export($leaving, true).';
    if ($n<10) record_vote("'.$id.'","Fix $n",array_fill_keys($d,$n%2?"yes":"no"),"'.$proof.'");
    elseif ($n<20) withdraw_vote("'.$id.'",$gone[$n-10]);
    else record_vote("'.$other.'","Neu $n",array_fill_keys($d,"maybe"),null);');
$poll = find_poll($id);
verify(count($poll['voters']) === 1 && $poll['withdrawn'] === 10 && count(find_poll($other)['voters']) === 10, 'Changes, withdrawals and other polls keep their own results');
verify(count(array_unique($poll['voters'][0]['votes'])) === 1, 'A change is stored completely or not at all');
verify((int)database()->query('SELECT COUNT(*) FROM answers')->fetchColumn() === 33, 'No answers are left behind');

// 3. The limit of stored polls holds while many are created at once.
$reset();
$base = ['title'=>'Voll','description'=>'','dates'=>['2030-06-05'],'closed'=>false,'createdAt'=>gmdate('c'),'retentionPolicy'=>'anonymous_v1','voters'=>[]];
$polls = [];
for ($n = 0; $n < NOXPOLL_MAX_STORED_POLLS - 5; ++$n) { $key = sprintf('P%07d', $n); $polls[$key] = ['id'=>$key,'ownerHash'=>str_repeat('a', 64)] + $base; }
bridge_load(database(), $polls);
$results = array_count_values(together(20, 'try { create_poll("Neu {n}","",["2030-06-05"]); echo "ok"; } catch (CapacityLimitException $e) { echo $e->limit; }'));
ksort($results);
verify($results === ['ok'=>5, 'polls'=>15], 'Exactly the configured number of polls fits: '.json_encode($results));

// 3b. Many expired polls are removed in batches; the day is done only after the last one.
$reset();
$polls = [];
for ($n = 0; $n < 2 * NOXPOLL_CLEANUP_BATCH + 5; ++$n) { $key = sprintf('A%07d', $n); $polls[$key] = ['id'=>$key,'ownerHash'=>str_repeat('a', 64),'createdAt'=>'2026-01-01T00:00:00+00:00'] + $base; }
$polls['Bleibt01'] = ['id'=>'Bleibt01','ownerHash'=>str_repeat('a', 64),'createdAt'=>'2026-12-01T00:00:00+00:00'] + $base;
bridge_load(database(), $polls);
$day = new DateTimeImmutable('2027-01-02T10:00:00Z');
$state = static fn(): string => (string)database()->query("SELECT value FROM app_state WHERE name='cleanup_date'")->fetchColumn();
$purged = [];
for ($n = 0; $n < 4; ++$n) { $purged[] = run_daily_retention_cleanup($day); $states[] = $state(); }
verify($purged === [NOXPOLL_CLEANUP_BATCH, NOXPOLL_CLEANUP_BATCH, 5, 0], 'Expired polls are removed in batches: '.json_encode($purged));
verify($states === ['', '', '2027-01-02', '2027-01-02'], 'The day is marked only when nothing expired is left');
verify(array_keys(bridge_dump(database())) === ['Bleibt01'], 'Polls that have not expired stay');

// 4. A failure in the middle changes nothing, and a refused statement ends in the typed error.
$reset();
[$id, $manage] = create_poll('Abbruch', 'Vorher', $dates);
$before = bridge_dump(database());
verify(caught(fn() => with_poll($id, function (?array &$poll): void { $poll['title'] = 'Halb'; throw new DomainException('stop'); }, true)) instanceof DomainException, 'The original error arrives');
verify(caught(fn() => with_poll($id, function (?array &$poll): void {
    $poll['title'] = 'Halb'; $poll['voters'][] = ['name'=>str_repeat('x', 300),'votes'=>[],'proofHash'=>str_repeat('b', 64)];
}, true)) instanceof PollStorageUnavailableException, 'A refused statement becomes the typed error');
verify(caught(fn() => with_poll($id, function (?array &$poll): void { $poll['dates'][] = '2030-07-01'; }, true)) instanceof LogicException, 'Dates cannot change by accident');
verify(bridge_dump(database()) === $before, 'Every failure leaves the poll untouched');
$calls = 0;
$result = database_transaction(function (PDO $db) use (&$calls): string {
    if (++$calls < 3) { $error = new PDOException('deadlock'); $error->errorInfo = ['40001', 1213, 'deadlock']; throw $error; }
    return 'done';
}, true);
verify($result === 'done' && $calls === 3, 'A deadlock is repeated');

// 5. Conversion: everything survives there and back, and doubtful data stops the run.
$reset();
$full = ['Ab-_0001'=>['id'=>'Ab-_0001','title'=>"Ännchen's \"Runde\"; DROP TABLE polls; -- 🎲\\",'description'=>"Zeile 1\nZeile 2\t100 % _ \\n",'dates'=>['2030-06-07','2030-06-05'],'ownerHash'=>str_repeat('c', 64),
        'closed'=>true,'createdAt'=>'2026-12-31T23:30:00+00:00','closedAt'=>'2027-01-01T00:30:00+00:00','retentionPolicy'=>'anonymous_v1','location'=>'Café „Jäger“','allowMaybe'=>false,'allowOnline'=>true,'preferOnsite'=>true,
        'onlineDays'=>['2030-06-05'],'withdrawn'=>2,'voters'=>[
            ['name'=>'Jörg <b>','votes'=>['2030-06-07'=>'yes','2030-06-05'=>'no'],'proofHash'=>str_repeat('1', 64),'codeSalt'=>str_repeat('d', 32),'updatedAt'=>'2026-12-31T23:40:00+00:00','online'=>['2030-06-07'],'comment'=>"Ich bring' Kekse; 50 %"],
            ['name'=>'Zoë','votes'=>['2030-06-07'=>'no','2030-06-05'=>'yes'],'proofHash'=>str_repeat('0', 64),'updatedAt'=>'2026-12-31T23:41:00+00:00']]],
    // Case matters in IDs; this one is from before settings, retention and codes existed.
    'ab-_0001'=>['id'=>'ab-_0001','title'=>'Alt','description'=>'','dates'=>['2030-06-05'],'ownerHash'=>str_repeat('e', 64),'closed'=>false,'createdAt'=>'2026-11-20T10:00:00+01:00',
        'voters'=>[['name'=>'Vera','votes'=>['2030-06-05'=>'maybe'],'proofHash'=>str_repeat('2', 64),'updatedAt'=>'2026-11-20T10:05:00+01:00']]],
    'Zeiten01'=>['id'=>'Zeiten01','title'=>'Mit Uhrzeiten','description'=>'','dates'=>['2030-06-05T00:00','2030-06-05T09:05/23:59','2030-06-06'],'ownerHash'=>str_repeat('9', 64),'closed'=>false,
        'createdAt'=>'2027-01-01T10:00:00+00:00','retentionPolicy'=>'anonymous_v1','allowOnline'=>true,'onlineDays'=>['2030-06-05T00:00','2030-06-05T09:05/23:59'],'timeZone'=>'Europe/Vienna',
        'voters'=>[['name'=>'Uli','votes'=>['2030-06-05T00:00'=>'yes','2030-06-05T09:05/23:59'=>'maybe','2030-06-06'=>'no'],'proofHash'=>str_repeat('3', 64),'updatedAt'=>'2027-01-01T10:05:00+00:00']]],
    '12345678'=>['id'=>'12345678','title'=>'Nur Ziffern','description'=>'','dates'=>['2030-06-05'],'ownerHash'=>str_repeat('f', 64),'closed'=>false,'voters'=>[]]];
bridge_load(database(), $full);
verify(canonical_polls(bridge_dump(database())) === canonical_polls($full), 'The database holds exactly the imported polls');
foreach (array_keys($full) as $key) verify(canonical_poll((string)$key, find_poll((string)$key, new DateTimeImmutable('2027-01-02T00:00:00Z'))) === canonical_poll((string)$key, $full[$key]), 'The application reads the imported poll '.$key);
$directory = sys_get_temp_dir().'/noxpoll-convert-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
$convert = static function (string ...$arguments): array {
    $process = proc_open([PHP_BINARY, 'tools/storage/convert.php', ...$arguments], [1=>['pipe','w'], 2=>['pipe','w']], $pipes, dirname(__DIR__));
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    return [proc_close($process), $output];
};
try {
    file_put_contents("$directory/polls.json", json_encode($full));
    [$code, $report] = $convert('import', "$directory/polls.json", "$directory/import.sql");
    verify($code === 0 && str_contains($report, "Polls: 4\nDates: 7\nPeople: 4\nAnswers: 8\n") && (fileperms("$directory/import.sql") & 0777) === 0600, 'Import file and report: '.$report);
    verify($convert('import', "$directory/polls.json", "$directory/import.sql")[0] === 1, 'Existing files are never overwritten');
    // phpMyAdmin exports every value as text.
    $export = [['type'=>'header','version'=>'5.2.1'], ['type'=>'database','name'=>'noxpoll']];
    foreach (['answers','app_state','poll_options','polls','voters'] as $table) {
        $rows = array_map(static fn(array $row): array => array_map(static fn($value) => $value === null ? null : (string)$value, $row), database()->query("SELECT * FROM $table")->fetchAll());
        $export[] = ['type'=>'table','name'=>$table,'database'=>'noxpoll','data'=>$rows];
    }
    file_put_contents("$directory/export.json", json_encode($export));
    verify($convert('restore', "$directory/export.json", "$directory/back.json")[0] === 0, 'The way back works');
    verify(canonical_polls(json_decode(file_get_contents("$directory/back.json"), true)) === canonical_polls($full), 'The way back loses nothing');
    $spoil = [
        'unknown field'=>function (&$p) { $p['Ab-_0001']['extra'] = 1; },
        'unknown answer field'=>function (&$p) { $p['Ab-_0001']['voters'][0]['extra'] = 1; },
        'foreign date'=>function (&$p) { $p['Ab-_0001']['voters'][0]['votes']['2031-01-01'] = 'yes'; },
        'unknown choice'=>function (&$p) { $p['Ab-_0001']['voters'][0]['votes']['2030-06-05'] = 'perhaps'; },
        'unreadable time'=>function (&$p) { $p['Ab-_0001']['createdAt'] = 'yesterday'; },
        'same identity twice'=>function (&$p) { $p['Ab-_0001']['voters'][1]['proofHash'] = str_repeat('1', 64); },
        'wrong key'=>function (&$p) { $p['Ab-_0001']['id'] = 'Ab-_0002'; },
        'impossible date'=>function (&$p) { $p['12345678']['dates'] = ['2030-02-30']; },
        'impossible time'=>function (&$p) { $p['Zeiten01']['dates'][1] = '2030-06-05T09:05/08:00'; },
        'unknown time zone'=>function (&$p) { $p['Zeiten01']['timeZone'] = 'Europe/Nowhere'; },
        'missing state'=>function (&$p) { unset($p['12345678']['closed']); },
    ];
    foreach ($spoil as $what=>$change) {
        $broken = $full; $change($broken);
        file_put_contents("$directory/broken.json", json_encode($broken));
        [$code] = $convert('import', "$directory/broken.json", "$directory/broken.sql");
        verify($code === 1 && !file_exists("$directory/broken.sql"), 'The converter stops at: '.$what);
    }
} finally { array_map('unlink', glob("$directory/*")); rmdir($directory); }

// Changing an answer in a poll with times touches only the chosen time.
$reset();
$times = ['2030-06-05T14:00/18:00','2030-06-05T19:30','2030-06-06'];
[$id] = create_poll('Uhrzeiten', '', $times, NOXPOLL_MAX_STORAGE_BYTES, ['timeZone'=>'Europe/Vienna','onlineDays'=>['2030-06-06']]);
$proof = record_vote($id, 'Uli', array_combine($times, ['yes','no','maybe']), null);
record_vote($id, 'Uli', array_combine($times, ['yes','yes','maybe']), $proof);
$poll = find_poll($id);
verify($poll['dates'] === $times && $poll['timeZone'] === 'Europe/Vienna' && $poll['onlineDays'] === ['2030-06-06'] && $poll['voters'][0]['votes'] === array_combine($times, ['yes','yes','maybe']), 'Times, time zone and answers are stored');
verify(database()->query('SELECT GROUP_CONCAT(CONCAT_WS("-", starts_at, ends_at) ORDER BY position) FROM poll_options')->fetchColumn() === '840-1080,1170,', 'Times are stored in minutes');

// 6. Maintenance and settings. Everything fails closed, without falling back to the file.
$reset();
[$id] = create_poll('Wartung', '', ['2030-06-05']);
$work = sys_get_temp_dir().'/noxpoll-maintenance-'.bin2hex(random_bytes(6));
mkdir($work, 0700);
$settings = file_get_contents(database_config_path());
putenv('NOXPOLL_DATABASE_CONFIG');
putenv("NOXPOLL_DATA_PATH=$work/polls.json");
try {
    file_put_contents("$work/polls.json", '[]');
    file_put_contents("$work/database.conf", $settings);
    database(reset: true);
    verify(find_poll($id) !== null, 'database.conf next to polls.json switches to the database');
    foreach (['', 'short', 'a-long-enough-key'] as $key) {
        file_put_contents("$work/maintenance", $key."\n");
        unset($_COOKIE['noxpoll_maintenance']);
        verify(caught(fn() => find_poll($id)) instanceof PollStorageUnavailableException, 'Maintenance stops reading');
        verify(caught(fn() => record_vote($id, 'X', ['2030-06-05'=>'yes'], null)) instanceof PollStorageUnavailableException, 'Maintenance stops writing');
        verify(caught(fn() => run_daily_retention_cleanup(new DateTimeImmutable('+1 year'))) instanceof PollStorageUnavailableException, 'Maintenance stops the cleanup');
        $_COOKIE['noxpoll_maintenance'] = $key;
        verify((caught(fn() => find_poll($id)) === null) === ($key === 'a-long-enough-key'), 'Only the complete key opens the site for its owner');
    }
    unset($_COOKIE['noxpoll_maintenance']);
    unlink("$work/maintenance");
    foreach (['', "host = localhost\n", 'nonsense', str_replace('password', 'passwort', $settings), str_replace('name = ', 'name = x;host=y', $settings),
        str_replace('password = ', 'password = no-', $settings), preg_replace('/port = \d+/', 'port = 1', $settings)] as $broken) {
        file_put_contents("$work/database.conf", $broken);
        database(reset: true);
        $error = caught(fn() => find_poll($id));
        verify($error instanceof PollStorageUnavailableException && $error->getPrevious() === null && !preg_match('/127\.0|noxpoll_|user/i', $error->getMessage()), 'Broken settings fail closed without details');
    }
    file_put_contents("$work/database.conf", $settings);
    database(reset: true);
    database()->exec('DROP TABLE answers, voters, poll_options, polls, app_state');
    verify(caught(fn() => create_poll('Leer', '', ['2030-06-05'])) instanceof PollStorageUnavailableException, 'Missing tables are never created by a request');
} finally { array_map('unlink', glob("$work/*")); rmdir($work); }
echo "PASS: simultaneous answers, limits under load, rollback, deadlock retry, conversion there and back, maintenance and fail-closed settings\n";
