<?php
declare(strict_types=1);

function data_path(): string { return getenv('NOXPOLL_DATA_PATH') ?: dirname(__DIR__).'/var/polls.json'; }
function new_token(int $bytes = 18): string { return bin2hex(random_bytes($bytes)); }
function new_poll_id(): string { return rtrim(strtr(base64_encode(random_bytes(6)), '+/', '-_'), '='); }
function token_hash(string $token): string { return hash('sha256', $token); }
function valid_poll_id(string $id): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{8}$/D', $id); }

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

/** All POC readers and writers use one stable lock, independent of the replaced data file. */
function with_polls(callable $action, bool $write = false): mixed {
    $path = data_path();
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Storage directory unavailable.');
    }
    $lock = fopen($path.'.lock', 'c');
    if ($lock === false) throw new RuntimeException('Storage lock unavailable.');
    try {
        if (!flock($lock, $write ? LOCK_EX : LOCK_SH)) throw new RuntimeException('Storage busy.');
        $exists = is_file($path);
        $raw = $exists ? file_get_contents($path) : '';
        if ($raw === false || ($exists && $raw === '')) throw new RuntimeException('Cannot read valid poll storage.');
        $data = !$exists ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Invalid poll storage.');
        $result = $action($data);
        if ($write) {
            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            write_poll_file($path, $encoded);
        }
        return $result;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function create_poll(string $title, string $description, array $dates): array {
    return with_polls(function (&$polls) use ($title, $description, $dates): array {
        $id = null;
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $candidate = new_poll_id();
            if (!array_key_exists($candidate, $polls)) { $id = $candidate; break; }
        }
        if ($id === null) throw new RuntimeException('Cannot generate a unique poll ID.');
        $manage = new_token(24);
        $polls[$id] = ['id'=>$id,'title'=>$title,'description'=>$description,'dates'=>$dates,
            'ownerHash'=>token_hash($manage),'closed'=>false,'createdAt'=>gmdate('c'),'voters'=>[]];
        return [$id, $manage];
    }, true);
}
function find_poll(string $id): ?array {
    if (!valid_poll_id($id)) return null;
    return with_polls(fn($polls) => $polls[$id] ?? null);
}
function record_vote(string $pollId, string $name, array $votes, ?string $proof): string {
    return with_polls(function (&$polls) use ($pollId, $name, $votes, $proof) {
        if (!isset($polls[$pollId])) throw new DomainException('Poll not found.');
        $poll = &$polls[$pollId];
        if ($poll['closed']) throw new DomainException('This poll is closed.');
        $submittedDates = array_keys($votes);
        $expectedDates = $poll['dates'];
        sort($submittedDates);
        sort($expectedDates);
        if ($submittedDates !== $expectedDates) throw new DomainException('Invalid vote set.');
        foreach ($poll['dates'] as $date) {
            if (!isset($votes[$date]) || !in_array($votes[$date], ['yes','maybe','no'], true)) {
                throw new DomainException('Invalid vote set.');
            }
        }
        $found = null;
        if ($proof) foreach ($poll['voters'] as $i=>$voter) {
            if (hash_equals($voter['proofHash'], token_hash($proof))) { $found=$i; break; }
        }
        if ($found === null) {
            $proof = new_token(24);
            $poll['voters'][] = ['name'=>$name,'votes'=>$votes,'proofHash'=>token_hash($proof),'updatedAt'=>gmdate('c')];
        } else {
            $poll['voters'][$found]['name']=$name;
            $poll['voters'][$found]['votes']=$votes;
            $poll['voters'][$found]['updatedAt']=gmdate('c');
        }
        return $proof;
    }, true);
}
function set_closed(string $id, string $manage, bool $closed): void {
    with_polls(function (&$polls) use ($id,$manage,$closed): void {
        if (!isset($polls[$id]) || !hash_equals($polls[$id]['ownerHash'], token_hash($manage))) {
            throw new DomainException('Not authorized.');
        }
        $polls[$id]['closed']=$closed;
    },true);
}
function delete_poll(string $id, string $manage): void {
    with_polls(function (&$polls) use ($id,$manage): void {
        if (!isset($polls[$id]) || !hash_equals($polls[$id]['ownerHash'], token_hash($manage))) {
            throw new DomainException('Not authorized.');
        }
        unset($polls[$id]);
    },true);
}
function tally(array $poll): array {
    $totals = [];
    foreach ($poll['dates'] as $date) $totals[$date] = ['yes'=>0,'maybe'=>0,'no'=>0];
    foreach ($poll['voters'] as $voter) foreach ($voter['votes'] as $date=>$choice) {
        if (isset($totals[$date][$choice])) ++$totals[$date][$choice];
    }
    return $totals;
}
