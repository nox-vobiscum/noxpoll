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

    // Corrupt data must be rejected; it must never be silently treated as an empty database.
    file_put_contents($path, '');
    rejects(fn() => find_poll($id), 'empty existing data file');
    verify(file_get_contents($path) === '', 'Corrupt file is not overwritten');
    echo "PASS: atomic storage, stable lock, exact vote set, invalid input, identity, authorization, failed replacement, corruption refusal\n";
} finally {
    foreach (glob($directory.'/*') ?: [] as $file) unlink($file);
    rmdir($directory);
}
