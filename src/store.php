<?php
declare(strict_types=1);

function data_path(): string { return getenv('EASYPOLL_DATA_PATH') ?: dirname(__DIR__).'/var/polls.json'; }
function new_token(int $bytes = 18): string { return bin2hex(random_bytes($bytes)); }
function token_hash(string $token): string { return hash('sha256', $token); }
function valid_poll_id(string $id): bool { return (bool)preg_match('/^[a-f0-9]{24}$/D', $id); }

/** Exclusive file lock for all mutations. No public directory contains poll data. */
function with_polls(callable $action, bool $write = false): mixed {
    $path = data_path();
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
    $file = fopen($path, 'c+');
    if (!$file) throw new RuntimeException('Storage unavailable.');
    if (!flock($file, $write ? LOCK_EX : LOCK_SH)) { fclose($file); throw new RuntimeException('Storage busy.'); }
    try {
        rewind($file);
        $raw = stream_get_contents($file);
        $data = $raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Invalid poll storage.');
        $result = $action($data);
        if ($write) {
            rewind($file); ftruncate($file, 0);
            fwrite($file, json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            fflush($file);
        }
        return $result;
    } finally { flock($file, LOCK_UN); fclose($file); }
}

function create_poll(string $title, string $description, array $dates): array {
    $id = new_token(12); $manage = new_token(24);
    $record = ['id'=>$id,'title'=>$title,'description'=>$description,'dates'=>$dates,
        'ownerHash'=>token_hash($manage),'closed'=>false,'createdAt'=>gmdate('c'),'voters'=>[]];
    with_polls(function (&$polls) use ($id, $record): void { $polls[$id] = $record; }, true);
    return [$id, $manage];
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
        if (count($votes) !== count($poll['dates'])) throw new DomainException('Invalid vote set.');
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
function tally(array $poll): array {
    $totals = [];
    foreach ($poll['dates'] as $date) $totals[$date] = ['yes'=>0,'maybe'=>0,'no'=>0];
    foreach ($poll['voters'] as $voter) foreach ($voter['votes'] as $date=>$choice) {
        if (isset($totals[$date][$choice])) ++$totals[$date][$choice];
    }
    return $totals;
}
