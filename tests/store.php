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

try {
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
    rejects(fn() => record_vote($id, 'Julia', ['2030-06-05'=>'yes', '2030-06-08'=>'no'], $proof), 'unexpected date replacing expected date');
    rejects(fn() => record_vote($id, 'Julia', [...$vote, '2030-06-08'=>'yes'], $proof), 'extra date');
    rejects(fn() => record_vote($id, 'Julia', ['2030-06-05'=>'yes'], $proof), 'missing date');
    rejects(fn() => record_vote($id, 'Julia', ['2030-06-05'=>'yes', '2030-06-07'=>'INVALID'], $proof), 'invalid choice');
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
    rejects(fn() => set_closed($id, 'not-a-real-secret', true), 'invalid host token');
    set_closed($id, $manage, true);
    rejects(fn() => record_vote($id, 'Max', $vote, null), 'write to closed poll');
    set_closed($id, $manage, false);
    verify(find_poll($id)['closed'] === false, 'Reopen persists');

    $secondVote = ['2030-06-05'=>'yes'];
    $secondProof = record_vote($secondId, 'Max', $secondVote, null);
    [$survivorId] = create_poll('Survivor test', '', ['2030-06-07']);
    $survivorProof = record_vote($survivorId, 'Sam', ['2030-06-07'=>'maybe'], null);
    $beforeRejectedDeletes = file_get_contents($path);
    rejects(fn() => delete_poll($id, 'not-a-real-secret'), 'invalid deletion token');
    rejects(fn() => delete_poll('notfound', $manage), 'missing poll deletion');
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
    rejects(fn() => record_vote($expiredOpenId, 'Lee', ['2030-06-05'=>'yes'], null, $openDeadline), 'vote on expired open poll');
    rejects(fn() => set_closed($expiredOpenId, $expiredOpenManage, true, $openDeadline), 'close expired open poll');
    verify(find_poll($expiredOpenId, $openDeadline->modify('-1 second'))['title'] === 'Expired open test', 'Rejected expiry operations do not change unrelated polls');

    [$expiredClosedId, $expiredClosedManage] = $makeRetentionFixture('Expired closed test', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2030-01-01T00:00:00Z'
    ]);
    verify(find_poll($expiredClosedId, $closedDeadline->modify('-1 second')) !== null, 'Closed poll remains available before expiry');
    verify(find_poll($expiredClosedId, $closedDeadline) === null, 'Expired closed poll is hidden by lookup');
    rejects(fn() => set_closed($expiredClosedId, $expiredClosedManage, false, $closedDeadline), 'reopen expired closed poll');

    [$reopenAfterLifetimeId, $reopenAfterLifetimeManage] = $makeRetentionFixture('Reopen lifetime test', [
        'retentionPolicy'=>'anonymous_v1','createdAt'=>'2030-01-01T00:00:00Z','closed'=>true,'closedAt'=>'2030-06-29T00:00:00Z'
    ]);
    rejects(fn() => set_closed($reopenAfterLifetimeId, $reopenAfterLifetimeManage, false, $openDeadline), 'reopen after original 180-day deadline');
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

    // Corrupt data must be rejected; it must never be silently treated as an empty database.
    file_put_contents($path, '');
    rejects(fn() => find_poll($id), 'empty existing data file');
    verify(file_get_contents($path) === '', 'Corrupt file is not overwritten');
    echo "PASS: atomic storage, stable lock, exact vote set, invalid input, identity, authorization, failed replacement, corruption refusal\n";
} finally {
    if (isset($cleanupDirectory) && is_dir($cleanupDirectory)) {
        foreach (array_merge(glob($cleanupDirectory.'/*') ?: [], glob($cleanupDirectory.'/.polls-*') ?: []) as $file) {
            if (is_file($file)) unlink($file);
        }
        rmdir($cleanupDirectory);
    }
    foreach (glob($directory.'/*') ?: [] as $file) if (is_file($file)) unlink($file);
    rmdir($directory);
}
