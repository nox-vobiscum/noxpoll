<?php
declare(strict_types=1);

// Run from the repository root: php tests/store.php
$directory = sys_get_temp_dir().'/noxpoll-store-'.bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) throw new RuntimeException('Cannot create test directory.');
$path = $directory.'/polls.json';
putenv('NOXPOLL_DATA_PATH='.$path);
require dirname(__DIR__).'/src/store.php';

function verify(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAILED: '.$message);
}
function rejects(callable $action, string $message): void {
    try { $action(); } catch (DomainException|JsonException|RuntimeException $e) { return; }
    throw new RuntimeException('FAILED: expected rejection of '.$message);
}
function verify_earliest_poll_date(): void {
    foreach (['2026-12-31 23:30:00 UTC', '2027-01-01 00:30:00 UTC', '2027-01-01 01:30:00 +02:00'] as $moment) {
        $now = new DateTimeImmutable($moment);
        $today = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $shift = static fn(string $change): string => (new DateTimeImmutable($today))->modify($change)->format('Y-m-d');
        foreach ([$shift('-1 day'), $today, $shift('+1 day')] as $device) {
            verify(earliest_poll_date($device, $now) === $device, 'device date within one day of UTC at '.$moment);
        }
        foreach ([$shift('-2 days'), $shift('+2 days'), '2000-01-01', '', 'today', null, [$today], 20270101] as $device) {
            verify(earliest_poll_date($device, $now) === $today, 'implausible device date falls back to UTC at '.$moment);
        }
    }
}
verify_earliest_poll_date();
function rejects_capacity(callable $action, string $limit, string $message): void {
    try { $action(); } catch (CapacityLimitException $e) {
        verify($e->limit === $limit, 'Correct capacity limit rejects '.$message);
        return;
    }
    throw new RuntimeException('FAILED: expected capacity rejection of '.$message);
}
function rejects_with_reason(callable $action, string $reason, string $message): void {
    try { $action(); } catch (PollRequestException $e) {
        verify($e->reason === $reason, 'Language-neutral reason for '.$message);
        return;
    }
    throw new RuntimeException('FAILED: expected rejection of '.$message);
}
function rejects_unavailable_storage(callable $action, string $message): void {
    try { $action(); } catch (PollStorageUnavailableException $e) { return; }
    throw new RuntimeException('FAILED: expected unavailable poll storage for '.$message);
}
/** Mirrors the documented first-installation step: storage is created explicitly as []. */
function initialize_storage(string $storagePath): void {
    verify(!file_exists($storagePath) && file_put_contents($storagePath, '[]') === 2, 'Explicitly initialize empty poll storage');
}

try {
    initialize_storage($path);
    verify(NOXPOLL_MAX_STORED_POLLS === 2000, 'Configured poll limit is 2000 stored polls');
    verify(NOXPOLL_MAX_PARTICIPANTS_PER_POLL === 100, 'Configured participant limit is 100 per poll');
    verify(NOXPOLL_MAX_STORAGE_BYTES === 16 * 1024 * 1024, 'Configured active storage limit is 16 MiB');
    verify(clean_text(str_repeat('ö', 120), 110) === str_repeat('ö', 110), 'Text is cut by characters, not bytes');
    verify(clean_text('a'.str_repeat('😀', 5), 3) === 'a😀😀', 'A multibyte character is never split');
    verify(clean_text("  one\r\ntwo\rthree  ", 800) === "one\ntwo\nthree" && clean_text("ab\r\ncd", 5) === "ab\ncd", 'A line break counts as one character');
    verify(clean_text("a\xff b\xc3", 10) === "a\u{FFFD} b\u{FFFD}" && clean_line("a\xff  b", 10) === "a\u{FFFD} b", 'Invalid UTF-8 is replaced');
    verify(clean_text(['x'], 10) === '' && clean_text('', 10) === '', 'Non-text and empty input stay empty');
    $emptyStorage = file_get_contents($path);
    rejects_capacity(fn() => create_poll(str_repeat('€', 110), str_repeat('😀', 800), ['2030-06-05'], 2000), 'storage', 'a multibyte poll beyond the byte limit');
    verify(file_get_contents($path) === $emptyStorage, 'The storage limit counts bytes, not characters');
    [$id, $manage] = create_poll('Review test', '', ['2030-06-05', '2030-06-07']);
    verify(valid_poll_id($id), 'Generated poll ID matches the URL-safe format');
    verify(preg_match('/^[A-Za-z0-9_-]{8}$/D', $id) === 1, 'Generated poll ID has eight URL-safe characters');
    verify(preg_match('/^[a-f0-9]{48}$/D', $manage) === 1, 'Management token remains 48 hexadecimal characters');
    verify(!valid_poll_id(str_repeat('a', 24)), 'Legacy-length poll IDs are rejected');
    verify(find_poll($id)['retentionPolicy'] === 'anonymous_v1', 'New polls receive the server-controlled anonymous retention policy');
    verify(retention_timestamp(find_poll($id)['createdAt']) instanceof DateTimeImmutable, 'New poll creation timestamp is valid UTC ISO-8601');
    [$secondId, $secondManage] = create_poll('Second review test', '', ['2030-06-05']);
    verify($id !== $secondId, 'New poll IDs do not overwrite existing polls');
    verify(find_poll($id)['title'] === 'Review test' && find_poll($secondId)['title'] === 'Second review test', 'Both polls remain stored');
    verify(is_file($path), 'Poll data created');
    verify(is_file($path.'.lock'), 'Separate stable lock created');

    // Windows may return backslash paths from tempnam(), while the caller
    // supplies a slash-normalized path. Both must identify one directory.
    $slashPath = str_replace('\\', '/', $path);
    $beforePathCheck = file_get_contents($path);
    write_poll_file($slashPath, $beforePathCheck);
    verify(file_get_contents($path) === $beforePathCheck, 'Mixed path separators preserve storage');

    $vote = ['2030-06-05'=>'yes', '2030-06-07'=>'no'];
    $proof = record_vote($id, 'Julia', $vote, null);
    verify(tally(find_poll($id))['2030-06-05']['yes'] === 1, 'First vote persisted');
    $before = file_get_contents($path);
    rejects_with_reason(fn() => record_vote($id, 'Julia', ['2030-06-05'=>'yes', '2030-06-08'=>'no'], $proof), 'answersMissing', 'unexpected date replacing expected date');
    rejects_with_reason(fn() => record_vote($id, 'Julia', [...$vote, '2030-06-08'=>'yes'], $proof), 'answersMissing', 'extra date');
    rejects_with_reason(fn() => record_vote($id, 'Julia', ['2030-06-05'=>'yes'], $proof), 'answersMissing', 'missing date');
    rejects_with_reason(fn() => record_vote($id, 'Julia', ['2030-06-05'=>'yes', '2030-06-07'=>'INVALID'], $proof), 'answersMissing', 'invalid choice');
    verify(file_get_contents($path) === $before, 'Rejected votes never change storage');
    rejects(fn() => with_polls(function (&$polls): void { $polls = []; throw new RuntimeException('Injected failure'); }, true), 'mutation exception');
    verify(file_get_contents($path) === $before, 'Callback failure preserves storage bytes');

    // A replacement failure happens after the temporary file has been fully written.
    // It must preserve the original data and clean up the temporary file.
    $replaceCalled = false;
    rejects(function () use ($path, $before, &$replaceCalled): void {
        write_poll_file($path, '{"injected":"not committed"}', function (string $from, string $to) use (&$replaceCalled, $path): bool {
            verify(is_file($from), 'Replacement sees fully written temp file');
            verify($to === $path, 'Replacement uses intended destination');
            $replaceCalled = true;
            return false;
        });
    }, 'failed atomic replacement');
    verify($replaceCalled, 'Failure injected at replacement point');
    verify(file_get_contents($path) === $before, 'Replacement failure preserves existing storage bytes');
    verify(glob($directory.'/.polls-*') === [], 'Replacement failure cleans temporary files');
    rejects(fn() => write_poll_file($path, '{"injected":"not committed"}', function (): never {
        throw new RuntimeException('Injected replacement exception');
    }), 'replacement exception');
    verify(file_get_contents($path) === $before, 'Replacement exception preserves storage');
    verify(glob($directory.'/.polls-*') === [], 'Replacement exception cleans temporary files');

    $proof2 = record_vote($id, 'Julia', ['2030-06-05'=>'maybe','2030-06-07'=>'yes'], $proof);
    verify($proof2 === $proof, 'Edit preserves identity');
    verify(count(find_poll($id)['voters']) === 1, 'Edit never duplicates participant');
    rejects_with_reason(fn() => update_poll_info($id, 'not-a-real-secret', 'Taken over', '', ''), 'notAuthorized', 'editing with an invalid host token');
    rejects_with_reason(fn() => update_poll_info('notfound', $manage, 'Taken over', '', ''), 'notAuthorized', 'editing a missing poll');
    rejects_with_reason(fn() => update_poll_info($id, $manage, '', 'x', 'y'), 'titleMissing', 'editing without a title');
    $beforeEdit = json_decode(file_get_contents($path), true)[$id];
    rejects_capacity(fn() => update_poll_info($id, $manage, 'Larger', str_repeat('x', 500), '', null, strlen(file_get_contents($path))), 'storage', 'an edit beyond the storage limit');
    verify(json_decode(file_get_contents($path), true)[$id] === $beforeEdit, 'Rejected edits change nothing');
    update_poll_info($id, $manage, 'New title', "Line one\nLine two", "  Room\n4  ");
    $afterEdit = json_decode(file_get_contents($path), true)[$id];
    verify($afterEdit['title'] === 'New title' && $afterEdit['description'] === "Line one\nLine two" && $afterEdit['location'] === 'Room 4', 'Host edit stores title, description and the one-line location');
    $untouched = static fn(array $poll): array => array_diff_key($poll, ['title'=>1, 'description'=>1, 'location'=>1]);
    verify($untouched($afterEdit) === $untouched($beforeEdit), 'Host edit keeps dates, settings, votes and retention timestamps');
    update_poll_info($id, $manage, $beforeEdit['title'], $beforeEdit['description'], $beforeEdit['location'] ?? '');
    rejects_with_reason(fn() => set_closed($id, 'not-a-real-secret', true), 'notAuthorized', 'invalid host token');
    set_closed($id, $manage, true);
    rejects(fn() => record_vote($id, 'Max', $vote, null), 'write to closed poll');
    try {
        record_vote($id, 'Max', $vote, null);
        verify(false, 'Closed poll write must throw');
    } catch (PollClosedException $error) {
        verify($error instanceof DomainException, 'Closed-poll error remains a domain error');
    }
    verify(count(find_poll($id)['voters']) === 1, 'Closed poll rejection adds no participant');
    set_closed($id, $manage, false);
    verify(find_poll($id)['closed'] === false, 'Reopen persists');

    // Participant code (NP-222) and withdrawing one's own answer (NP-220).
    [$codeId, $codeManage] = create_poll('Code test', '', ['2030-06-05']);
    $ada = record_vote($codeId, 'Ada', ['2030-06-05'=>'yes'], null);
    $bob = record_vote($codeId, 'Bob', ['2030-06-05'=>'no'], null, null, NOXPOLL_MAX_STORAGE_BYTES, [], 'Bob says no');
    $adaCode = proof_code($ada);
    verify(preg_match('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/D', (string)$adaCode) === 1 && $adaCode !== proof_code($bob), 'Every new answer gets its own readable code');
    $rawStorage = file_get_contents($path);
    foreach ([$ada, $bob] as $secret) {
        verify(!str_contains($rawStorage, $secret) && !str_contains($rawStorage, proof_code($secret)) && !str_contains($rawStorage, substr($secret, 0, 8)), 'Neither code nor cookie value is stored');
    }
    foreach ([$adaCode, strtolower($adaCode), str_replace('-', '', $adaCode), ' '.str_replace('-', ' – ', $adaCode).' '] as $typed) {
        verify(redeem_participant_code($codeId, $typed) === $ada, 'A code works regardless of case, hyphen and spaces');
    }
    foreach (['', 'AAAA-AAAA', substr($adaCode, 0, 8), $adaCode.'A', $ada, "\xff", null, [$adaCode], str_repeat('A', 5000)] as $typed) {
        rejects_with_reason(fn() => redeem_participant_code($codeId, $typed), 'codeUnknown', 'an unknown or malformed code');
    }
    rejects_with_reason(fn() => redeem_participant_code($id, $adaCode), 'codeUnknown', 'a code of another poll');
    rejects_with_reason(fn() => redeem_participant_code('notfound', $adaCode), 'notFound', 'a code for a missing poll');
    verify(record_vote($codeId, 'Ada', ['2030-06-05'=>'no'], redeem_participant_code($codeId, $adaCode)) === $ada && count(find_poll($codeId)['voters']) === 2, 'A code edits the own answer and keeps itself valid');
    foreach ([null, '', $adaCode, str_replace('-', '', $adaCode), new_token(24)] as $wrong) {
        rejects_with_reason(fn() => withdraw_vote($codeId, $wrong), 'answerGone', 'withdrawing without the cookie value');
    }
    set_closed($codeId, $codeManage, true);
    $closedStorage = file_get_contents($path);
    foreach ([fn() => withdraw_vote($codeId, $bob), fn() => redeem_participant_code($codeId, $adaCode)] as $onClosed) {
        $refused = false;
        try { $onClosed(); } catch (PollClosedException $error) { $refused = true; }
        verify($refused, 'A closed poll accepts neither withdrawal nor code');
    }
    verify(file_get_contents($path) === $closedStorage, 'Refused requests on a closed poll change nothing');
    set_closed($codeId, $codeManage, false);
    withdraw_vote($codeId, $bob);
    $afterWithdrawal = find_poll($codeId);
    verify(array_column($afterWithdrawal['voters'], 'name') === ['Ada'] && array_is_list($afterWithdrawal['voters']) && withdrawn_count($afterWithdrawal) === 1, 'Withdrawal removes exactly the own answer and counts it');
    verify(!str_contains(json_encode($afterWithdrawal), 'Bob'), 'Nothing of a withdrawn answer stays stored');
    rejects_with_reason(fn() => withdraw_vote($codeId, $bob), 'answerGone', 'a second withdrawal');
    rejects_with_reason(fn() => redeem_participant_code($codeId, proof_code($bob)), 'codeUnknown', 'the code of a withdrawn answer');
    $again = record_vote($codeId, 'Bob', ['2030-06-05'=>'yes'], $bob);
    verify($again !== $bob && count(find_poll($codeId)['voters']) === 2 && withdrawn_count(find_poll($codeId)) === 1, 'Voting again is a new answer with a new code');
    // Answers from before the codes keep their long secret; they can be edited and withdrawn, but have no code.
    $legacy = new_token(24);
    with_polls(function (&$polls) use ($codeId, $legacy): void {
        $polls[$codeId]['voters'][] = ['name'=>'Old', 'votes'=>['2030-06-05'=>'yes'], 'proofHash'=>token_hash($legacy), 'updatedAt'=>gmdate('c')];
    }, true);
    verify(proof_code($legacy) === null && record_vote($codeId, 'Old', ['2030-06-05'=>'no'], $legacy) === $legacy, 'An older answer stays editable without a code');
    verify(redeem_participant_code($codeId, $adaCode) === $ada, 'Older answers do not disturb code lookup');
    withdraw_vote($codeId, $legacy);
    verify(withdrawn_count(find_poll($codeId)) === 2 && withdrawn_count(['withdrawn'=>'x']) === 0 && withdrawn_count([]) === 0, 'An older answer can be withdrawn');
    delete_poll($codeId, $codeManage);

    $secondVote = ['2030-06-05'=>'yes'];
    $secondProof = record_vote($secondId, 'Max', $secondVote, null);
    [$survivorId] = create_poll('Survivor test', '', ['2030-06-07']);
    $survivorProof = record_vote($survivorId, 'Sam', ['2030-06-07'=>'maybe'], null);
    $beforeRejectedDeletes = file_get_contents($path);
    rejects_with_reason(fn() => delete_poll($id, 'not-a-real-secret'), 'notAuthorized', 'invalid deletion token');
    rejects_with_reason(fn() => delete_poll('notfound', $manage), 'notAuthorized', 'missing poll deletion');
    verify(file_get_contents($path) === $beforeRejectedDeletes, 'Rejected deletions preserve storage bytes');

    delete_poll($id, $manage);
    verify(find_poll($id) === null, 'Authorized deletion removes the poll and all responses');
    verify(find_poll($secondId)['voters'][0]['proofHash'] === token_hash($secondProof), 'Deleting one poll preserves another poll and its response');
    verify(find_poll($survivorId)['voters'][0]['proofHash'] === token_hash($survivorProof), 'Deleting one poll preserves unrelated data');
    set_closed($secondId, $secondManage, true);
    delete_poll($secondId, $secondManage);
    verify(find_poll($secondId) === null, 'Closed poll can be deleted');
    verify(find_poll($survivorId)['title'] === 'Survivor test', 'Closed-poll deletion preserves remaining polls');

    $instant = static fn(string $value): DateTimeImmutable => new DateTimeImmutable($value);
    $openRetention = ['retentionPolicy'=>'anonymous_v1','closed'=>false,'createdAt'=>'2030-01-01T00:00:00Z'];
    $openDeadline = $instant('2030-06-30T00:00:00Z');
    verify(!poll_expired($openRetention, $openDeadline->modify('-1 second')), 'Open poll is not expired one second before 180-day boundary');
    verify(poll_expired($openRetention, $openDeadline), 'Open poll expires exactly at 180-day boundary');
    verify(poll_expired($openRetention, $openDeadline->modify('+1 second')), 'Open poll remains expired after boundary');
    $offsetRetention = ['retentionPolicy'=>'anonymous_v1','closed'=>false,'createdAt'=>'2030-01-01T02:00:00+02:00'];
    verify(poll_expired($offsetRetention, $openDeadline), 'Timestamp UTC offset is normalized before expiry calculation');

    $closedRetention = ['retentionPolicy'=>'anonymous_v1','closed'=>true,'closedAt'=>'2030-01-01T02:00:00+02:00'];
    $closedDeadline = $instant('2030-01-31T00:00:00Z');
    verify(!poll_expired($closedRetention, $closedDeadline->modify('-1 second')), 'Closed poll is not expired one second before 30-day boundary');
    verify(poll_expired($closedRetention, $closedDeadline), 'Closed poll expires exactly at 30-day boundary');
    verify(poll_expired($closedRetention, $closedDeadline->modify('+1 second')), 'Closed poll remains expired after boundary');
    foreach ([
        ['retentionPolicy'=>'anonymous_v1','closed'=>false,'createdAt'=>'not-a-timestamp'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>false],
        ['retentionPolicy'=>'anonymous_v1','closed'=>true,'closedAt'=>'2030-02-30T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>true],
        ['retentionPolicy'=>'account_v1','closed'=>false,'createdAt'=>'2020-01-01T00:00:00Z'],
        ['closed'=>false,'createdAt'=>'2020-01-01T00:00:00Z']
    ] as $untrustedMetadata) {
        verify(!poll_expired($untrustedMetadata, $instant('2040-01-01T00:00:00Z')), 'Invalid, missing or unknown retention metadata never expires automatically');
    }
    $makeRetentionFixture = static function (string $title, array $metadata): array {
        [$fixtureId, $fixtureManage] = create_poll($title, '', ['2030-06-05']);
        with_polls(function (&$polls) use ($fixtureId, $metadata): void {
            foreach (['retentionPolicy','createdAt','closed','closedAt'] as $key) {
                if (!array_key_exists($key, $metadata)) unset($polls[$fixtureId][$key]);
            }
            $polls[$fixtureId] = array_merge($polls[$fixtureId], $metadata);
        }, true);
        return [$fixtureId, $fixtureManage];
    };
    $cleanupDirectory = $directory.'/cleanup';
    verify(mkdir($cleanupDirectory, 0700), 'Isolated cleanup test directory created');
    $cleanupPath = $cleanupDirectory.'/polls.json';
    initialize_storage($cleanupPath);
    putenv('NOXPOLL_DATA_PATH='.$cleanupPath);
    $makeCleanupFixture = static function (string $title, array $metadata): string {
        [$fixtureId] = create_poll($title, '', ['2030-06-05']);
        with_polls(function (&$polls) use ($fixtureId, $metadata): void {
            foreach (['retentionPolicy','createdAt','closed','closedAt'] as $key) {
                if (!array_key_exists($key, $metadata)) unset($polls[$fixtureId][$key]);
            }
            $polls[$fixtureId] = array_merge($polls[$fixtureId], $metadata);
        }, true);
        return $fixtureId;
    };
    $openPre = $makeCleanupFixture('Open before deadline', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:01Z','closed'=>false]);
    $openAt = $makeCleanupFixture('Open at deadline', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>false]);
    $openAfter = $makeCleanupFixture('Open after deadline', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2029-12-31T23:59:59Z','closed'=>false]);
    $closedPre = $makeCleanupFixture('Closed before deadline', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2030-05-31T00:00:01Z']);
    $closedAt = $makeCleanupFixture('Closed at deadline', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2030-05-31T00:00:00Z']);
    $closedAfter = $makeCleanupFixture('Closed after deadline', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2030-05-30T23:59:59Z']);
    $lifecycleDeadlinePre = $makeCleanupFixture('Closed before original creation deadline', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2029-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2029-06-29T23:59:59Z'
    ]);
    $lifecycleDeadlineAt = $makeCleanupFixture('Closed at original creation deadline', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2029-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2029-06-30T00:00:00Z'
    ]);
    $lifecycleDeadlineAfter = $makeCleanupFixture('Closed after original creation deadline', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2029-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2029-06-30T00:00:01Z'
    ]);
    $legacyCleanup = $makeCleanupFixture('Legacy cleanup poll', ['createdAt'=>'2020-01-01T00:00:00Z','closed'=>false]);
    $unknownCleanup = $makeCleanupFixture('Unknown policy cleanup poll', ['retentionPolicy'=>'account_persistent_v1','createdAt'=>'2020-01-01T00:00:00Z','closed'=>false]);
    $invalidCleanupMetadata = [
        ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2020-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>null,'createdAt'=>'2020-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>'false','createdAt'=>'2020-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>1,'createdAt'=>'2020-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>false,'createdAt'=>'invalid'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>true,'createdAt'=>'2020-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>true,'createdAt'=>'2020-01-01T00:00:00Z','closedAt'=>'invalid'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>true,'createdAt'=>'2020-01-02T00:00:00Z','closedAt'=>'2020-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','closed'=>false,'createdAt'=>'2020-01-01T00:00:00Z','closedAt'=>'2020-01-02T00:00:00Z']
    ];
    $invalidCleanupIds = [];
    foreach ($invalidCleanupMetadata as $index=>$metadata) $invalidCleanupIds[] = $makeCleanupFixture('Invalid cleanup metadata '.$index, $metadata);
    $cleanupSurvivor = $makeCleanupFixture('Cleanup survivor', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-06-29T00:00:00Z','closed'=>false]);
    with_polls(function (&$polls) use ($openAt,$closedAt,$cleanupSurvivor): void {
        foreach ([$openAt,$closedAt] as $id) $polls[$id]['voters'] = [[
            'name'=>'Private response','votes'=>['2030-06-05'=>'yes'],'proofHash'=>str_repeat('a',64),'updatedAt'=>'2030-01-01T00:00:00Z'
        ]];
        $polls[$cleanupSurvivor]['voters'] = [[
            'name'=>'Unrelated response','votes'=>['2030-06-05'=>'maybe'],'proofHash'=>str_repeat('b',64),'updatedAt'=>'2030-01-01T00:00:00Z'
        ]];
    }, true);
    $cleanupNow = $instant('2030-06-30T00:00:00Z');
    $cleanupSurvivorBefore = find_poll($cleanupSurvivor, $cleanupNow);
    verify(purge_expired_polls($cleanupNow) === 5, 'Cleanup removes open and closed polls at and after exact retention boundaries, including a valid pre-180-day closure');
    $afterCleanup = with_polls(fn($polls) => $polls);
    foreach ([$openAt,$openAfter,$closedAt,$closedAfter,$lifecycleDeadlinePre] as $id) verify(!isset($afterCleanup[$id]), 'Expired eligible poll is physically removed');
    foreach ([$openPre,$closedPre,$lifecycleDeadlineAt,$lifecycleDeadlineAfter,$legacyCleanup,$unknownCleanup,$cleanupSurvivor,...$invalidCleanupIds] as $id) {
        verify(isset($afterCleanup[$id]), 'Non-expired, legacy, unknown-policy or invalid-metadata poll is preserved');
    }
    verify($afterCleanup[$cleanupSurvivor] === $cleanupSurvivorBefore, 'Unrelated poll and response remain unchanged');
    verify(purge_expired_polls($cleanupNow) === 0, 'Repeated purge is idempotent');
    $afterRepeatedCleanup = file_get_contents($cleanupPath);
    verify(purge_expired_polls($cleanupNow) === 0 && file_get_contents($cleanupPath) === $afterRepeatedCleanup, 'No-op purge does not rewrite the storage snapshot');

    $retryCleanupPath = $cleanupDirectory.'/retry-polls.json';
    initialize_storage($retryCleanupPath);
    putenv('NOXPOLL_DATA_PATH='.$retryCleanupPath);
    $retryId = $makeCleanupFixture('Retry cleanup poll', ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2020-01-01T00:00:00Z','closed'=>false]);
    $retrySnapshot = file_get_contents($retryCleanupPath);
    $triggerNow = $instant('2031-02-01T00:30:00+02:00');
    rejects(fn() => run_daily_retention_cleanup($triggerNow, static fn(string $from, string $to): bool => false), 'cleanup storage replacement failure');
    verify(file_get_contents($retryCleanupPath) === $retrySnapshot, 'Failed cleanup replacement preserves the original snapshot');
    verify(!file_exists(retention_cleanup_marker_path()), 'Failed cleanup does not advance the daily marker');
    verify(run_daily_retention_cleanup($triggerNow) === 1, 'Daily cleanup retries and removes expired poll');
    verify(find_poll($retryId, $triggerNow) === null, 'Successful daily retry removes the expired poll');
    verify(file_get_contents(retention_cleanup_marker_path()) === "2031-01-31\n", 'Daily marker uses the UTC calendar date');
    $afterDailyCleanup = file_get_contents($retryCleanupPath);
    verify(run_daily_retention_cleanup($triggerNow) === 0, 'Daily cleanup runs at most once per UTC date');
    verify(file_get_contents($retryCleanupPath) === $afterDailyCleanup, 'Subsequent same-day request does not rewrite poll storage');
    verify(run_daily_retention_cleanup($instant('2031-02-01T12:00:00Z')) === 0, 'Next UTC date scans safely when no polls are expired');
    verify(file_get_contents(retention_cleanup_marker_path()) === "2031-02-01\n", 'Daily marker advances after a successful no-op scan');
    putenv('NOXPOLL_DATA_PATH='.$path);
    $invalidClosedStates = [
        ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2020-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2020-01-01T00:00:00Z','closed'=>null],
        ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2020-01-01T00:00:00Z','closed'=>'true'],
        ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2020-01-01T00:00:00Z','closed'=>1],
        ['retentionPolicy'=>'anonymous_v1','createdAt'=>'2020-01-01T00:00:00Z','closed'=>[]]
    ];
    foreach ($invalidClosedStates as $index=>$metadata) {
        [$invalidStateId,$invalidStateManage] = $makeRetentionFixture('Invalid closed state '.$index, $metadata);
        $invalidStateSnapshot = file_get_contents($path);
        $invalidState = find_poll($invalidStateId, $instant('2040-01-01T00:00:00Z'));
        verify($invalidState !== null && !poll_expired($invalidState, $instant('2040-01-01T00:00:00Z')), 'Invalid or missing closed state is never inferred as expired');
        verify(file_get_contents($path) === $invalidStateSnapshot, 'Invalid closed-state lookup does not mutate storage');
        rejects(fn() => set_closed($invalidStateId, $invalidStateManage, true, $instant('2040-01-01T00:00:00Z')), 'mutation of invalid closed state');
        verify(file_get_contents($path) === $invalidStateSnapshot, 'Rejected invalid closed-state mutation preserves storage snapshot');
    }
    verify(retention_timestamp('2030-01-01 00:00:00Z') === null, 'Timestamp parser rejects non-ISO date/time separator');
    verify(retention_timestamp('2030-01-01T00:00:00+24:00') === null, 'Timestamp parser rejects invalid UTC offset');

    [$lifecycleId, $lifecycleManage] = $makeRetentionFixture('Lifecycle test', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2026-01-01T00:00:00Z','closed'=>false
    ]);
    $firstClose = $instant('2026-01-10T12:00:00Z');
    set_closed($lifecycleId, $lifecycleManage, true, $firstClose);
    $firstClosedAt = find_poll($lifecycleId, $firstClose)['closedAt'];
    set_closed($lifecycleId, $lifecycleManage, true, $instant('2026-01-11T12:00:00Z'));
    verify(find_poll($lifecycleId, $firstClose)['closedAt'] === $firstClosedAt, 'Repeated close does not reset closedAt');
    set_closed($lifecycleId, $lifecycleManage, false, $instant('2026-01-12T12:00:00Z'));
    verify(!array_key_exists('closedAt', find_poll($lifecycleId, $instant('2026-01-12T12:00:00Z'))), 'Reopening removes closedAt');
    $lifecycleCreatedAt = find_poll($lifecycleId, $instant('2026-01-12T12:00:00Z'))['createdAt'];
    record_vote($lifecycleId, 'Taylor', ['2030-06-05'=>'yes'], null, $instant('2026-01-15T12:00:00Z'));
    verify(find_poll($lifecycleId, $instant('2026-01-15T12:00:00Z'))['createdAt'] === $lifecycleCreatedAt, 'Voting does not extend open-poll lifetime');
    set_closed($lifecycleId, $lifecycleManage, true, $instant('2026-01-20T12:00:00Z'));
    verify(find_poll($lifecycleId, $instant('2026-01-20T12:00:00Z'))['closedAt'] === '2026-01-20T12:00:00+00:00', 'Re-closing establishes a fresh closed-poll deadline');

    [$expiredOpenId, $expiredOpenManage] = $makeRetentionFixture('Expired open test', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>false
    ]);
    verify(find_poll($expiredOpenId, $openDeadline->modify('-1 second')) !== null, 'Open poll remains available before expiry');
    verify(find_poll($expiredOpenId, $openDeadline) === null, 'Expired open poll is hidden by lookup');
    rejects_with_reason(fn() => record_vote($expiredOpenId, 'Lee', ['2030-06-05'=>'yes'], null, $openDeadline), 'expired', 'vote on expired open poll');
    rejects_with_reason(fn() => set_closed($expiredOpenId, $expiredOpenManage, true, $openDeadline), 'expired', 'close expired open poll');
    verify(find_poll($expiredOpenId, $openDeadline->modify('-1 second'))['title'] === 'Expired open test', 'Rejected expiry operations do not change unrelated polls');

    [$expiredClosedId, $expiredClosedManage] = $makeRetentionFixture('Expired closed test', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2030-01-01T00:00:00Z'
    ]);
    verify(find_poll($expiredClosedId, $closedDeadline->modify('-1 second')) !== null, 'Closed poll remains available before expiry');
    verify(find_poll($expiredClosedId, $closedDeadline) === null, 'Expired closed poll is hidden by lookup');
    rejects_with_reason(fn() => set_closed($expiredClosedId, $expiredClosedManage, false, $closedDeadline), 'expired', 'reopen expired closed poll');

    [$reopenAfterLifetimeId, $reopenAfterLifetimeManage] = $makeRetentionFixture('Reopen lifetime test', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2030-06-29T00:00:00Z'
    ]);
    rejects_with_reason(fn() => set_closed($reopenAfterLifetimeId, $reopenAfterLifetimeManage, false, $openDeadline), 'expired', 'reopen after original 180-day deadline');
    verify(find_poll($reopenAfterLifetimeId, $openDeadline)['closed'] === true, 'Failed reopen preserves still-retained closed poll');
    foreach ([
        ['retentionPolicy'=>'anonymous_v1','closed'=>true,'closedAt'=>'2026-01-01T00:00:00Z'],
        ['retentionPolicy'=>'anonymous_v1','createdAt'=>'invalid','closed'=>true,'closedAt'=>'2026-01-01T00:00:00Z']
    ] as $invalidCreationMetadata) {
        [$invalidCreationId,$invalidCreationManage] = $makeRetentionFixture('Invalid creation time closed poll', $invalidCreationMetadata);
        $invalidCreationSnapshot = file_get_contents($path);
        rejects(fn() => set_closed($invalidCreationId, $invalidCreationManage, false, $instant('2026-01-02T00:00:00Z')), 'reopen closed poll without valid creation timestamp');
        verify(file_get_contents($path) === $invalidCreationSnapshot, 'Rejected reopen with invalid creation timestamp preserves storage snapshot');
    }

    [$legacyId, $legacyManage] = $makeRetentionFixture('Legacy retention test', [
        'createdAt'=>'2020-01-01T00:00:00Z','closed'=>false
    ]);
    $storedLegacy = with_polls(fn($polls) => $polls[$legacyId] ?? null);
    verify(valid_poll_id($legacyId), 'Legacy fixture uses a valid eight-character poll ID');
    verify($storedLegacy !== null && !array_key_exists('retentionPolicy', $storedLegacy), 'Legacy fixture is persisted without retention metadata');
    [$unknownPolicyId,$unknownPolicyManage] = $makeRetentionFixture('Unknown policy test', [
        'retentionPolicy'=>'account_persistent_v1','createdAt'=>'2020-01-01T00:00:00Z','closed'=>false
    ]);
    verify(find_poll($legacyId, $instant('2040-01-01T00:00:00Z'))['title'] === 'Legacy retention test', 'Legacy poll without policy is not expired or migrated');
    verify(find_poll($unknownPolicyId, $instant('2040-01-01T00:00:00Z'))['title'] === 'Unknown policy test', 'Unknown future policy is not expired');
    set_closed($unknownPolicyId, $unknownPolicyManage, true, $instant('2040-01-01T00:00:00Z'));
    $unknownPolicyClosed = find_poll($unknownPolicyId, $instant('2040-01-01T00:00:00Z'));
    verify($unknownPolicyClosed['closed'] === true && !array_key_exists('closedAt', $unknownPolicyClosed), 'Closing an unknown-policy poll remains supported without adding retention metadata');
    $legacyBeforeClose = find_poll($legacyId, $instant('2026-01-01T00:00:00Z'));
    set_closed($legacyId, $legacyManage, true, $instant('2026-01-02T00:00:00Z'));
    $legacyAfterClose = find_poll($legacyId, $instant('2026-01-02T00:00:00Z'));
    verify(!array_key_exists('retentionPolicy', $legacyAfterClose) && !array_key_exists('closedAt', $legacyAfterClose), 'Closing legacy poll does not silently migrate retention metadata');
    verify($legacyBeforeClose['title'] === $legacyAfterClose['title'] && find_poll($lifecycleId, $instant('2026-01-20T12:00:00Z'))['title'] === 'Lifecycle test', 'Retention mutations preserve other polls');

    $snapshotFixture = ['fixed'=>['title'=>str_repeat('x', 32)]];
    $fixtureSnapshot = encode_poll_snapshot($snapshotFixture);
    $fixtureBytes = strlen($fixtureSnapshot);
    verify(strlen(encode_limited_poll_snapshot($snapshotFixture, $fixtureBytes + 1)) === $fixtureBytes, 'Storage snapshot below byte limit is accepted');
    verify(strlen(encode_limited_poll_snapshot($snapshotFixture, $fixtureBytes)) === $fixtureBytes, 'Storage snapshot exactly at byte limit is accepted');
    rejects_capacity(fn() => encode_limited_poll_snapshot($snapshotFixture, $fixtureBytes - 1), 'storage', 'snapshot one byte above storage limit');

    $pollLimitPath = $directory.'/poll-limit.json';
    initialize_storage($pollLimitPath);
    putenv('NOXPOLL_DATA_PATH='.$pollLimitPath);
    $pollLimitIds = [];
    for ($index = 0; $index < 2; ++$index) $pollLimitIds[] = create_poll('Poll limit '.$index, '', ['2030-06-05'])[0];
    // The rest is filled in one write; creating them one by one would rewrite the growing file 2000 times.
    with_polls(function (&$polls) use ($pollLimitIds): void {
        for ($index = 2; $index < NOXPOLL_MAX_STORED_POLLS - 1; ++$index) {
            $fillId = sprintf('F%07d', $index);
            $polls[$fillId] = ['id'=>$fillId,'title'=>'Poll limit '.$index] + $polls[$pollLimitIds[0]];
        }
    }, true);
    verify(count(with_polls(fn($polls) => $polls)) === NOXPOLL_MAX_STORED_POLLS - 1, 'Poll creation succeeds immediately below the configured limit');
    [$lastPollId, $lastPollManage] = create_poll('Poll at limit', '', ['2030-06-05']);
    verify(count(with_polls(fn($polls) => $polls)) === NOXPOLL_MAX_STORED_POLLS, 'Poll creation reaches the configured limit');
    with_polls(function (&$polls) use ($pollLimitIds): void {
        unset($polls[$pollLimitIds[0]]['retentionPolicy']);
        $polls[$pollLimitIds[1]]['retentionPolicy'] = 'account_persistent_v1';
    }, true);
    set_closed($lastPollId, $lastPollManage, true);
    set_closed($lastPollId, $lastPollManage, false);
    verify(count(with_polls(fn($polls) => $polls)) === NOXPOLL_MAX_STORED_POLLS, 'Closing and reopening are allowed at the poll-count limit');
    $atPollLimitSnapshot = file_get_contents($pollLimitPath);
    rejects_capacity(fn() => create_poll('Over poll limit', '', ['2030-06-05']), 'polls', 'creation at the poll limit');
    verify(file_get_contents($pollLimitPath) === $atPollLimitSnapshot, 'Rejected poll creation preserves exact stored snapshot');
    $limitedPolls = with_polls(fn($polls) => $polls);
    verify(!array_key_exists('retentionPolicy', $limitedPolls[$pollLimitIds[0]]), 'Capacity rejection does not migrate legacy records');
    verify($limitedPolls[$pollLimitIds[1]]['retentionPolicy'] === 'account_persistent_v1', 'Capacity rejection does not modify unknown-policy records');
    delete_poll($lastPollId, $lastPollManage);
    verify(count(with_polls(fn($polls) => $polls)) === NOXPOLL_MAX_STORED_POLLS - 1, 'Deletion succeeds while the poll-count limit is exhausted');
    putenv('NOXPOLL_DATA_PATH='.$path);

    $participantLimitPath = $directory.'/participant-limit.json';
    initialize_storage($participantLimitPath);
    putenv('NOXPOLL_DATA_PATH='.$participantLimitPath);
    [$participantPollId] = create_poll('Participant limit', '', ['2030-06-05']);
    $participantProofs = [];
    for ($index = 0; $index < NOXPOLL_MAX_PARTICIPANTS_PER_POLL; ++$index) {
        $participantProofs[] = record_vote($participantPollId, 'Participant '.$index, ['2030-06-05'=>'yes'], null);
    }
    verify(count(find_poll($participantPollId)['voters']) === NOXPOLL_MAX_PARTICIPANTS_PER_POLL, 'New participants can fill the participant limit');
    $atParticipantLimitSnapshot = file_get_contents($participantLimitPath);
    rejects_capacity(fn() => record_vote($participantPollId, 'Additional participant', ['2030-06-05'=>'no'], null), 'participants', 'new participant at participant limit');
    verify(file_get_contents($participantLimitPath) === $atParticipantLimitSnapshot, 'Rejected participant preserves exact stored snapshot');
    verify(record_vote($participantPollId, 'Updated participant', ['2030-06-05'=>'maybe'], $participantProofs[0]) === $participantProofs[0], 'Existing participant can update with valid proof at the participant limit');
    $updatedParticipantPoll = find_poll($participantPollId);
    verify(count($updatedParticipantPoll['voters']) === NOXPOLL_MAX_PARTICIPANTS_PER_POLL, 'Existing participant update does not increase participant count');
    verify($updatedParticipantPoll['voters'][0]['name'] === 'Updated participant', 'Existing participant update is stored');
    putenv('NOXPOLL_DATA_PATH='.$path);

    $storageLimitPath = $directory.'/storage-limit.json';
    initialize_storage($storageLimitPath);
    putenv('NOXPOLL_DATA_PATH='.$storageLimitPath);
    [$storageLimitId, $storageLimitManage] = create_poll('Storage limit', '', ['2030-06-05']);
    $beforeRejectedStorageMutations = file_get_contents($storageLimitPath);
    rejects_capacity(fn() => create_poll('Rejected storage create', '', ['2030-06-05'], 1), 'storage', 'creation exceeding test storage limit');
    verify(file_get_contents($storageLimitPath) === $beforeRejectedStorageMutations, 'Rejected storage-limited creation preserves exact snapshot');
    rejects_capacity(fn() => record_vote($storageLimitId, 'Rejected voter', ['2030-06-05'=>'yes'], null, null, 1), 'storage', 'vote exceeding test storage limit');
    verify(file_get_contents($storageLimitPath) === $beforeRejectedStorageMutations, 'Rejected storage-limited vote preserves exact snapshot');
    set_closed($storageLimitId, $storageLimitManage, true);
    verify(find_poll($storageLimitId)['closed'] === true, 'Closing a poll is not blocked by a smaller storage test limit');
    set_closed($storageLimitId, $storageLimitManage, false);
    delete_poll($storageLimitId, $storageLimitManage);
    verify(find_poll($storageLimitId) === null, 'Deletion is not blocked when the snapshot exceeds the test capacity');
    [$cleanupAtCapacityId] = create_poll('Cleanup at capacity', '', ['2030-06-05']);
    with_polls(function (&$polls) use ($cleanupAtCapacityId): void {
        $polls[$cleanupAtCapacityId]['createdAt'] = '2020-01-01T00:00:00Z';
    }, true);
    verify(run_daily_retention_cleanup($instant('2031-01-01T00:00:00Z')) === 1, 'Automatic cleanup is not blocked when the snapshot exceeds the test capacity');
    verify(find_poll($cleanupAtCapacityId) === null, 'Cleanup removes the expired poll while over the test capacity');
    putenv('NOXPOLL_DATA_PATH='.$path);

    $rateLimitPath = $directory.'/rate-limit.json';
    putenv('NOXPOLL_DATA_PATH='.$rateLimitPath);
    $rateStatePath = rate_limit_state_path();
    $rateKeyPath = rate_limit_key_path();
    $rateEntries = static fn(): array => json_decode(file_get_contents($rateStatePath), true, 8, JSON_THROW_ON_ERROR)['entries'];
    verify(NOXPOLL_RATE_LIMITS === ['create'=>['limit'=>6,'window'=>3600], 'vote'=>['limit'=>150,'window'=>600], 'code'=>['limit'=>20,'window'=>600]], 'Configured provisional rate limits are 6 creates/hour, 150 votes and 20 code entries/10 minutes');
    $t0 = 1900000000;
    verify(!file_exists($rateKeyPath) && !file_exists($rateStatePath), 'Limiter initialization starts without key or state');
    for ($attempt = 0; $attempt < 6; ++$attempt) {
        verify(consume_rate_limit('create', '192.0.2.10', $t0 + $attempt) === 0, 'Create attempt '.($attempt + 1).' of 6 is permitted');
    }
    verify(is_file($rateKeyPath) && is_file($rateStatePath), 'Normal initialization creates key and state');
    verify(consume_rate_limit('create', '192.0.2.10', $t0 + 10) === 3590, 'Seventh create attempt is blocked until the fixed window ends');
    $blockedRateState = file_get_contents($rateStatePath);
    verify(consume_rate_limit('create', '192.0.2.10', $t0 + 20) === 3580, 'Blocked create attempts do not extend the window');
    verify(file_get_contents($rateStatePath) === $blockedRateState, 'Blocked attempt leaves limiter state unchanged');
    $originalRateKey = file_get_contents($rateKeyPath);
    verify(unlink($rateKeyPath), 'Missing-key fixture preserves exhausted limiter state');
    rejects(fn() => consume_rate_limit('create', '192.0.2.10', $t0 + 21), 'missing key with existing exhausted limiter state');
    verify(!file_exists($rateKeyPath), 'Missing key is not regenerated while limiter state exists');
    verify(file_get_contents($rateStatePath) === $blockedRateState, 'Missing-key rejection preserves the exact limiter snapshot');
    write_poll_file($rateKeyPath, $originalRateKey);
    verify(consume_rate_limit('create', '192.0.2.10', $t0 + 21) === 3579, 'Restoring the original key restores the exhausted create counter');
    verify(file_get_contents($rateStatePath) === $blockedRateState, 'Restored exhausted counter leaves the snapshot unchanged');
    verify(consume_rate_limit('create', '192.0.2.10', $t0 + 3599) === 1, 'Create remains blocked in the last second of the window');
    verify(consume_rate_limit('create', '192.0.2.10', $t0 + 3600) === 0, 'Create is permitted again at the next window boundary');
    verify(!file_exists($rateLimitPath), 'Rate limiting never creates or writes poll storage');
    verify(!str_contains(file_get_contents($rateStatePath), '192.0.2.10'), 'Limiter state contains no raw IPv4 address');
    verify(preg_match('/^[a-f0-9]{64}\n$/D', file_get_contents($rateKeyPath)) === 1, 'Private persistent limiter key created');
    $rateKey = file_get_contents($rateKeyPath);
    for ($attempt = 0; $attempt < 150; ++$attempt) {
        verify(consume_rate_limit('vote', '192.0.2.10', $t0 + 3600) === 0, 'Vote attempt '.($attempt + 1).' of 150 is permitted');
    }
    verify(consume_rate_limit('vote', '192.0.2.10', $t0 + 3650) === 550, '151st vote attempt is blocked until its 10-minute window ends');
    verify(consume_rate_limit('vote', '192.0.2.10', $t0 + 4200) === 0, 'Vote is permitted again in the next window');
    verify(file_get_contents($rateKeyPath) === $rateKey, 'Limiter key persists across attempts');
    verify(consume_rate_limit('create', '192.0.2.11', $t0 + 3600) === 0, 'Different IPv4 clients have independent counters');

    $small = ['create'=>['limit'=>2,'window'=>60], 'vote'=>['limit'=>2,'window'=>30]];
    $t1 = $t0 + 100000;
    verify(consume_rate_limit('create', '198.51.100.1', $t1, $small) === 0 && consume_rate_limit('create', '198.51.100.1', $t1, $small) === 0, 'Shared IP permits the documented attempts');
    verify(consume_rate_limit('create', '198.51.100.1', $t1 + 1, $small) === 59, 'All clients behind one shared IP share its create window');
    verify(consume_rate_limit('vote', '198.51.100.1', $t1 + 1, $small) === 0, 'Create and vote counters are independent');
    verify(consume_rate_limit('create', '::ffff:198.51.100.1', $t1 + 2, $small) === 58, 'IPv4-mapped IPv6 address shares the IPv4 counter');
    verify(consume_rate_limit('create', '2001:db8::1', $t1, $small) === 0 && consume_rate_limit('create', '2001:DB8:0:0:ffff::2', $t1, $small) === 0, 'IPv6 addresses in one /64 are counted together');
    verify(consume_rate_limit('create', '2001:0db8:0000:0000::3', $t1 + 1, $small) === 59, 'Equivalent IPv6 notations share the /64 counter');
    verify(consume_rate_limit('create', '2001:db8:0:1::1', $t1 + 1, $small) === 0, 'A different IPv6 /64 has an independent counter');
    verify(!str_contains(strtolower(file_get_contents($rateStatePath)), '2001:db8'), 'Limiter state contains no raw IPv6 address');
    verify(consume_rate_limit('create', '', $t1, $small) === 0 && consume_rate_limit('create', 'not-an-ip', $t1, $small) === 0, 'Missing and malformed addresses use one shared bucket');
    verify(consume_rate_limit('create', '203.0.113.5, 192.0.2.99', $t1 + 1, $small) === 59, 'Proxy-style address lists are not parsed as trusted client addresses');

    verify(consume_rate_limit('create', '198.51.100.2', $t1 + 1000, $small) === 0, 'Attempt after all small windows expired is permitted');
    verify(array_column($rateEntries(), 'count') === [1], 'Expired limiter entries are removed automatically');
    verify(consume_rate_limit('create', '198.51.100.2', $t1 + 1000, $small) === 0 && consume_rate_limit('create', '198.51.100.2', $t1 + 1001, $small) === 59, 'Window is blocked before the clock moves backwards');
    verify(consume_rate_limit('create', '198.51.100.2', $t1 + 500, $small) === 0, 'Backwards clock movement starts a fresh bounded window');
    for ($client = 0; $client < 5; ++$client) {
        verify(consume_rate_limit('vote', '203.0.113.'.$client, $t1 + 1000 + $client, $small, 3) === 0, 'Bounded state accepts new client '.$client);
    }
    verify(count($rateEntries()) === 3, 'Limiter state is bounded to the configured entry count');
    verify(consume_rate_limit('vote', '203.0.113.4', $t1 + 1010, $small, 3) === 0 && consume_rate_limit('vote', '203.0.113.4', $t1 + 1010, $small, 3) === 24, 'Newest bounded entry keeps its counter');
    try {
        consume_rate_limit('close', '192.0.2.10', $t1, $small);
        throw new RuntimeException('FAILED: expected rejection of unknown rate-limit action');
    } catch (InvalidArgumentException $e) {}

    $validRateState = file_get_contents($rateStatePath);
    foreach (['not json', '[]', '{"version":1,"entries":{"bad":{"action":"create","expires":1,"count":1}}}', '{"version":1,"entries":{}, "extra":1}'] as $corruptRateState) {
        file_put_contents($rateStatePath, $corruptRateState);
        rejects(fn() => consume_rate_limit('create', '192.0.2.50', $t1), 'corrupt limiter state');
        verify(file_get_contents($rateStatePath) === $corruptRateState, 'Corrupt limiter state is not overwritten');
    }
    file_put_contents($rateStatePath, $validRateState);
    file_put_contents($rateKeyPath, "short\n");
    rejects(fn() => consume_rate_limit('create', '192.0.2.50', $t1), 'corrupt limiter key');
    verify(file_get_contents($rateKeyPath) === "short\n" && file_get_contents($rateStatePath) === $validRateState, 'Corrupt limiter key is not replaced');
    file_put_contents($rateKeyPath, $rateKey);
    unlink($rateStatePath);
    verify(mkdir($rateStatePath, 0700), 'Inaccessible limiter state fixture created');
    rejects(fn() => consume_rate_limit('create', '192.0.2.50', $t1), 'inaccessible limiter state');
    rmdir($rateStatePath);
    putenv('NOXPOLL_DATA_PATH='.$path);

    // Missing poll storage fails closed; it is never silently initialized as an empty database.
    $storageDirectory = $directory.'/storage';
    $absentDirectory = $storageDirectory.'/absent';
    verify(mkdir($storageDirectory, 0700), 'Isolated missing-storage test directory created');
    $storageNow = $instant('2031-03-01T00:00:00Z');
    $assertStorageOperationsRejected = static function (string $context) use ($storageNow): void {
        rejects_unavailable_storage(fn() => with_polls(fn($polls) => $polls), $context.': read');
        rejects_unavailable_storage(fn() => find_poll('Missing1', $storageNow), $context.': poll lookup');
        rejects_unavailable_storage(fn() => create_poll('Must not be stored', '', ['2030-06-05']), $context.': create');
        rejects_unavailable_storage(fn() => record_vote('Missing1', 'Ada', ['2030-06-05'=>'yes'], null, $storageNow), $context.': vote');
        rejects_unavailable_storage(fn() => set_closed('Missing1', str_repeat('d', 36), true, $storageNow), $context.': close');
        rejects_unavailable_storage(fn() => delete_poll('Missing1', str_repeat('d', 36)), $context.': delete');
        rejects_unavailable_storage(fn() => with_polls(function (&$polls): void { $polls = []; }, true), $context.': raw write');
        rejects_unavailable_storage(fn() => purge_expired_polls($storageNow), $context.': purge');
        rejects_unavailable_storage(fn() => run_daily_retention_cleanup($storageNow), $context.': daily cleanup');
    };

    putenv('NOXPOLL_DATA_PATH='.$absentDirectory.'/polls.json');
    $assertStorageOperationsRejected('missing storage directory');
    verify(!file_exists($absentDirectory), 'Missing storage directory is not recreated by poll storage access');

    $missingPath = $storageDirectory.'/polls.json';
    putenv('NOXPOLL_DATA_PATH='.$missingPath);
    $assertStorageOperationsRejected('missing storage file');
    verify(!file_exists($missingPath), 'Missing storage file is not recreated as an empty database');
    verify(!file_exists(retention_cleanup_marker_path()), 'Failed cleanup on missing storage writes no success marker');
    verify(glob($storageDirectory.'/.polls-*') === [], 'Missing storage leaves no temporary replacement files');

    initialize_storage($missingPath);
    verify(with_polls(fn($polls) => $polls) === [] && find_poll('Unknown1', $storageNow) === null, 'Explicit [] storage is a valid empty database');
    verify(run_daily_retention_cleanup($storageNow) === 0 && file_get_contents(retention_cleanup_marker_path()) === "2031-03-01\n", 'Cleanup succeeds on explicit [] storage and records the marker');
    [$restoreId, $restoreManage] = create_poll('Restore fixture', '', ['2030-06-05', '2030-06-07']);
    $restoreProof = record_vote($restoreId, 'Ada', ['2030-06-05'=>'yes', '2030-06-07'=>'maybe'], null);
    record_vote($restoreId, 'Grace', ['2030-06-05'=>'no', '2030-06-07'=>'yes'], null);
    verify(record_vote($restoreId, 'Ada', ['2030-06-05'=>'maybe', '2030-06-07'=>'yes'], $restoreProof) === $restoreProof, 'Nonempty storage remains writable');
    $restoreBackup = file_get_contents($missingPath);
    $restoreBefore = find_poll($restoreId);
    verify(count($restoreBefore['voters']) === 2, 'Nonempty storage remains readable');

    verify(unlink($missingPath), 'Simulate lost poll storage');
    verify(unlink(retention_cleanup_marker_path()), 'Reset cleanup marker so lost storage exercises the cleanup path');
    $assertStorageOperationsRejected('lost storage file');
    verify(!file_exists($missingPath), 'Lost storage is not replaced by an empty database');
    verify(!file_exists(retention_cleanup_marker_path()), 'Failed cleanup on lost storage writes no success marker');
    verify(file_put_contents($missingPath, $restoreBackup) === strlen($restoreBackup), 'Restore poll storage backup');
    verify(find_poll($restoreId) === $restoreBefore && file_get_contents($missingPath) === $restoreBackup, 'Restored storage preserves original polls and votes');
    set_closed($restoreId, $restoreManage, true);
    verify(find_poll($restoreId)['closed'] === true && find_poll($restoreId)['voters'] === $restoreBefore['voters'], 'Restored storage remains writable without losing votes');

    file_put_contents($missingPath, '{invalid');
    rejects_unavailable_storage(fn() => find_poll($restoreId), 'invalid JSON storage');
    rejects_unavailable_storage(fn() => create_poll('Must not replace corrupt data', '', ['2030-06-05']), 'write to invalid JSON storage');
    verify(file_get_contents($missingPath) === '{invalid', 'Invalid JSON storage is not overwritten');
    putenv('NOXPOLL_DATA_PATH='.$path);

    // Corrupt data must be rejected; it must never be silently treated as an empty database.
    file_put_contents($path, '');
    rejects(fn() => find_poll($id), 'empty existing data file');
    verify(file_get_contents($path) === '', 'Corrupt file is not overwritten');
    echo "PASS: atomic storage, stable lock, vote and capacity limits, fixed-window rate limits, invalid input, identity, authorization, failed replacement, corruption refusal, fail-closed missing storage and restore\n";
} finally {
    if (isset($storageDirectory) && is_dir($storageDirectory)) {
        foreach (array_merge(glob($storageDirectory.'/*') ?: [], glob($storageDirectory.'/.polls-*') ?: []) as $file) {
            if (is_file($file)) unlink($file);
        }
        rmdir($storageDirectory);
    }
    if (isset($cleanupDirectory) && is_dir($cleanupDirectory)) {
        foreach (array_merge(glob($cleanupDirectory.'/*') ?: [], glob($cleanupDirectory.'/.polls-*') ?: []) as $file) {
            if (is_file($file)) unlink($file);
        }
        rmdir($cleanupDirectory);
    }
    foreach (glob($directory.'/*') ?: [] as $file) if (is_file($file)) unlink($file);
    rmdir($directory);
}
