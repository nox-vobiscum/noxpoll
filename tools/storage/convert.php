<?php
declare(strict_types=1);

/**
 * Moves stored polls between polls.json and the MariaDB tables. Runs on the owner's computer, never on the server.
 *
 *   php tools/storage/convert.php import  polls.json  import.sql   file -> SQL for phpMyAdmin (empty tables)
 *   php tools/storage/convert.php restore export.json polls.json   phpMyAdmin JSON export of all tables -> file
 *   php tools/storage/convert.php count   polls.json               report only
 *
 * Every result is read back and compared before anything is written. Anything unknown or unreadable stops the run.
 * The files contain real names: delete them after the change.
 */
require_once dirname(__DIR__, 2).'/src/store.php';

const NOXPOLL_POLL_KEYS = ['id','title','description','dates','ownerHash','closed','createdAt','closedAt','retentionPolicy','voters',
    'location','allowMaybe','allowOnline','preferOnsite','onlineDays','withdrawn'];
const NOXPOLL_VOTER_KEYS = ['name','votes','proofHash','codeSalt','updatedAt','online','comment'];

function refuse(string $message): never { throw new UnexpectedValueException($message); }

/** One strict, complete form of a poll; two storages hold the same poll exactly if these are identical. */
function canonical_poll(string $id, mixed $poll): array {
    $where = "Poll $id: ";
    if (!is_array($poll) || ($poll['id'] ?? null) !== $id || !valid_poll_id($id)) refuse($where.'invalid identity.');
    if ($unknown = array_diff(array_keys($poll), NOXPOLL_POLL_KEYS)) refuse($where.'unknown field '.implode(', ', $unknown).'.');
    foreach (['title','description','ownerHash'] as $key) if (!is_string($poll[$key] ?? null)) refuse($where."invalid $key.");
    if (!preg_match('/^[a-f0-9]{64}$/D', $poll['ownerHash'])) refuse($where.'invalid ownerHash.');
    if (!is_bool($poll['closed'] ?? null)) refuse($where.'invalid closed state.');
    if (isset($poll['retentionPolicy']) && (!is_string($poll['retentionPolicy']) || !preg_match('/^[a-z0-9_]{1,32}$/D', $poll['retentionPolicy']))) refuse($where.'invalid retention policy.');
    if (!is_array($poll['dates'] ?? null) || !array_is_list($poll['dates']) || count(array_unique($poll['dates'])) !== count($poll['dates'])) refuse($where.'invalid dates.');
    foreach ($poll['dates'] as $date) {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $part) || !checkdate((int)$part[2], (int)$part[3], (int)$part[1])) refuse($where.'invalid date.');
    }
    foreach (['allowMaybe','allowOnline','preferOnsite'] as $key) if (isset($poll[$key]) && !is_bool($poll[$key])) refuse($where."invalid $key.");
    if (isset($poll['location']) && !is_string($poll['location'])) refuse($where.'invalid location.');
    if (isset($poll['onlineDays']) && (!is_array($poll['onlineDays']) || array_diff($poll['onlineDays'], $poll['dates']))) refuse($where.'invalid online days.');
    if (isset($poll['withdrawn']) && (!is_int($poll['withdrawn']) || $poll['withdrawn'] < 0)) refuse($where.'invalid counter.');
    if (!is_array($poll['voters'] ?? null) || !array_is_list($poll['voters'])) refuse($where.'invalid answers.');
    $voters = [];
    foreach ($poll['voters'] as $number=>$voter) {
        $who = $where.'answer '.($number + 1).': ';
        if (!is_array($voter) || ($unknown = array_diff(array_keys($voter), NOXPOLL_VOTER_KEYS))) refuse($who.'unknown field '.implode(', ', $unknown ?? []).'.');
        if (!is_string($voter['name'] ?? null) || !is_string($voter['proofHash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $voter['proofHash'])) refuse($who.'invalid identity.');
        if (isset($voter['codeSalt']) && (!is_string($voter['codeSalt']) || !preg_match('/^[a-f0-9]{1,64}$/D', $voter['codeSalt']))) refuse($who.'invalid code.');
        if (isset($voter['comment']) && !is_string($voter['comment'])) refuse($who.'invalid comment.');
        $votes = $voter['votes'] ?? null; $online = $voter['online'] ?? [];
        if (!is_array($votes) || array_diff(array_keys($votes), $poll['dates']) || array_diff($votes, ['yes','maybe','no'])) refuse($who.'invalid votes.');
        if (!is_array($online) || array_diff($online, array_keys($votes))) refuse($who.'invalid online days.');
        $ordered = [];
        foreach ($poll['dates'] as $date) if (isset($votes[$date])) $ordered[$date] = $votes[$date];
        $voters[] = ['name'=>$voter['name'], 'votes'=>$ordered, 'proofHash'=>$voter['proofHash'], 'codeSalt'=>$voter['codeSalt'] ?? null,
            'updatedAt'=>database_time($voter['updatedAt'] ?? null), 'online'=>array_values(array_intersect($poll['dates'], $online)), 'comment'=>$voter['comment'] ?? ''];
    }
    if (count(array_unique(array_column($voters, 'proofHash'))) !== count($voters)) refuse($where.'two answers with the same identity.');
    return ['id'=>$id, 'title'=>$poll['title'], 'description'=>$poll['description'], 'dates'=>$poll['dates'], 'ownerHash'=>$poll['ownerHash'],
        'closed'=>$poll['closed'], 'createdAt'=>database_time($poll['createdAt'] ?? null), 'closedAt'=>database_time($poll['closedAt'] ?? null),
        'retentionPolicy'=>$poll['retentionPolicy'] ?? null, 'withdrawn'=>withdrawn_count($poll), 'voters'=>$voters] + poll_settings($poll);
}

function canonical_polls(mixed $polls): array {
    if (!is_array($polls)) refuse('Not a poll storage file.');
    $result = [];
    foreach ($polls as $id=>$poll) $result[(string)$id] = canonical_poll((string)$id, $poll);
    ksort($result, SORT_STRING);
    return $result;
}

/** All rows of the tables, numbered from 1. @return array<string, list<array>> */
function tables_from_polls(array $polls): array {
    $tables = ['polls'=>[], 'poll_options'=>[], 'voters'=>[], 'answers'=>[]];
    foreach ($polls as $poll) {
        $tables['polls'][] = poll_row($poll);
        $optionIds = [];
        foreach (option_rows($poll) as $row) {
            $optionIds[$row['day']] = count($tables['poll_options']) + 1;
            $tables['poll_options'][] = ['id'=>$optionIds[$row['day']]] + $row;
        }
        foreach ($poll['voters'] as $voter) {
            $voterId = count($tables['voters']) + 1;
            $tables['voters'][] = ['id'=>$voterId] + voter_row($poll['id'], $voter);
            array_push($tables['answers'], ...answer_rows($voter, $voterId, $optionIds));
        }
    }
    return $tables;
}

/** @return array<string, array> polls in the shape of polls.json */
function polls_from_tables(array $tables): array {
    $options = $voters = $answers = $pollOfVoter = $pollOfOption = [];
    foreach ($tables['poll_options'] as $row) {
        if (($row['starts_at'] ?? null) !== null || ($row['ends_at'] ?? null) !== null) refuse('Poll '.$row['poll_id'].': times do not fit into polls.json.');
        $options[$row['poll_id']][] = $row; $pollOfOption[$row['id']] = $row['poll_id'];
    }
    foreach ($tables['voters'] as $row) { $voters[$row['poll_id']][] = $row; $pollOfVoter[$row['id']] = $row['poll_id']; }
    foreach ($tables['answers'] as $row) {
        $poll = $pollOfVoter[$row['voter_id']] ?? null;
        if ($poll === null || $poll !== ($pollOfOption[$row['option_id']] ?? null)) refuse('An answer belongs to no poll or to two polls.');
        $answers[$poll][] = $row;
    }
    $polls = [];
    foreach ($tables['polls'] as $row) {
        $id = $row['id'];
        $ownOptions = $options[$id] ?? []; $ownVoters = $voters[$id] ?? [];
        usort($ownOptions, static fn(array $a, array $b): int => (int)$a['position'] <=> (int)$b['position']);
        usort($ownVoters, static fn(array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
        $polls[$id] = poll_from_rows($row, $ownOptions, $ownVoters, $answers[$id] ?? []);
        unset($options[$id], $voters[$id]);
    }
    if ($options || $voters) refuse('Dates or answers without a poll.');
    return $polls;
}

/** Text as hexadecimal UTF-8, so that no character can be misread by phpMyAdmin or the server. */
function sql_value(mixed $value): string {
    if ($value === null) return 'NULL';
    if (is_int($value)) return (string)$value;
    if ($value === '') return "''";
    if (preg_match('/^[A-Za-z0-9 :_-]+$/D', $value)) return "'".$value."'";
    return 'CONVERT(0x'.bin2hex($value).' USING utf8mb4)';
}

function sql_from_tables(array $tables): string {
    $sql = "-- NoxPoll import. Contains real names: delete after use.\nSET NAMES utf8mb4;\nSTART TRANSACTION;\n";
    foreach ($tables as $name=>$rows) {
        foreach (array_chunk($rows, 200) as $chunk) {
            $values = array_map(static fn(array $row): string => '('.implode(',', array_map('sql_value', $row)).')', $chunk);
            $sql .= "INSERT INTO $name (".implode(',', array_keys($chunk[0])).") VALUES\n".implode(",\n", $values).";\n";
        }
    }
    return $sql."COMMIT;\nSELECT (SELECT COUNT(*) FROM polls) AS polls, (SELECT COUNT(*) FROM poll_options) AS dates,\n"
        ." (SELECT COUNT(*) FROM voters) AS people, (SELECT COUNT(*) FROM answers) AS answers;\n";
}

function storage_report(array $tables): string {
    return sprintf("Polls: %d\nDates: %d\nPeople: %d\nAnswers: %d\n", count($tables['polls']), count($tables['poll_options']), count($tables['voters']), count($tables['answers']));
}

/** Converts there and back and insists on the same content. */
function checked_tables(mixed $polls): array {
    $expected = canonical_polls($polls);
    $tables = tables_from_polls($polls);
    if (canonical_polls(polls_from_tables($tables)) !== $expected) refuse('The converted polls differ from the original.');
    return $tables;
}

/** phpMyAdmin's JSON export: a list with one entry per table. */
function tables_from_export(mixed $export): array {
    if (!is_array($export)) refuse('Not a phpMyAdmin JSON export.');
    $tables = [];
    foreach ($export as $entry) {
        if (($entry['type'] ?? null) !== 'table') continue;
        if (isset($tables[$entry['name']])) refuse('Table '.$entry['name'].' appears twice.');
        $tables[$entry['name']] = $entry['data'] ?? null;
    }
    foreach (['polls','poll_options','voters','answers'] as $name) if (!is_array($tables[$name] ?? null)) refuse("Table $name is missing in the export.");
    return $tables;
}

function convert_main(array $arguments): void {
    [, $command, $source, $target] = $arguments + [1=>'', 2=>'', 3=>''];
    if (!in_array($command, ['import','restore','count'], true) || $source === '' || ($command === 'count') !== ($target === '')) {
        refuse('Usage: php tools/storage/convert.php import|restore|count SOURCE [TARGET]');
    }
    if ($target !== '' && file_exists($target)) refuse('The target file already exists.');
    $raw = @file_get_contents($source);
    if ($raw === false) refuse('Cannot read the source file.');
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if ($command === 'restore') {
        $polls = polls_from_tables(tables_from_export($data));
        $tables = checked_tables($polls);
        $output = encode_poll_snapshot($polls);
        if (strlen($output) > NOXPOLL_MAX_STORAGE_BYTES) refuse('The result is larger than the file storage allows.');
    } else {
        $tables = checked_tables($data);
        $output = sql_from_tables($tables);
    }
    if ($target !== '') {
        $old = umask(0077);
        $written = file_put_contents($target, $output);
        umask($old);
        if ($written !== strlen($output)) refuse('Cannot write the target file.');
    }
    echo storage_report($tables), $target === '' ? '' : "Written: $target\n";
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try { convert_main($argv); }
    catch (UnexpectedValueException|JsonException $error) { fwrite(STDERR, 'Stopped, nothing written. '.$error->getMessage()."\n"); exit(1); }
}
