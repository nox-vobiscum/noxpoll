<?php
declare(strict_types=1);

// Test helper: shows the database as the content of polls.json and replaces it. Goes through the converter both ways.
// Usage: NOXPOLL_DATA_PATH=... php tests/database_bridge.php create|dump|load|state [VALUE|-] [< polls.json]
require dirname(__DIR__).'/tools/storage/convert.php';

function bridge_statements(PDO $db, string $sql): void {
    foreach (preg_split('/;\s*(?:\n|$)/', preg_replace('/^--.*$/m', '', $sql)) as $statement) {
        if (trim($statement) === '') continue;
        $result = $db->query($statement);
        if ($result->columnCount() > 0) $result->fetchAll();
    }
}
function bridge_create(PDO $db): void {
    if (!str_starts_with((string)$db->query('SELECT DATABASE()')->fetchColumn(), 'noxpoll_test')) throw new RuntimeException('Test databases only.');
    foreach (['answers','voters','poll_options','polls','app_state'] as $table) $db->exec("DROP TABLE IF EXISTS $table");
    bridge_statements($db, file_get_contents(dirname(__DIR__).'/tools/storage/schema.sql'));
}
function bridge_dump(PDO $db): array {
    $tables = [];
    foreach (['polls','poll_options','voters','answers'] as $table) $tables[$table] = $db->query("SELECT * FROM $table")->fetchAll();
    return polls_from_tables($tables);
}
function bridge_load(PDO $db, array $polls): void {
    $db->exec('DELETE FROM polls');
    bridge_statements($db, sql_from_tables(checked_tables($polls)));
}
function bridge_state(PDO $db, ?string $value): void {
    if ($value === null) { echo $db->query("SELECT value FROM app_state WHERE name='cleanup_date'")->fetchColumn(); return; }
    $db->exec("DELETE FROM app_state WHERE name='cleanup_date'");
    if ($value !== '-') $db->prepare("INSERT INTO app_state (name,value) VALUES ('cleanup_date',?)")->execute([$value]);
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    match ($argv[1] ?? '') {
        'create' => bridge_create(database()),
        'dump' => print(json_encode(bridge_dump(database()) ?: [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        // Day of the last cleanup: show, set, or remove the row ("-") so that the cleanup fails.
        'state' => bridge_state(database(), $argv[2] ?? null),
        'load' => bridge_load(database(), json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)),
    };
}
