<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../src/dispatch_helpers.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$migrationPath = dirname(__DIR__, 3) . '/database/migrations/001_responder_dispatch.sql';
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    mdrrmoDispatchAuthorize('INCIDENT_READ_TOKEN');
    if (!is_file($migrationPath) || !is_readable($migrationPath)) {
        mdrrmoDispatchJson(503, ['success' => false, 'migration_file_available' => false, 'error' => 'migration_file_missing_from_deployment']);
    }
    $size = filesize($migrationPath);
    mdrrmoDispatchJson(200, [
        'success' => true,
        'migration_file_available' => true,
        'migration' => '001_responder_dispatch',
        'migration_file_bytes' => (int)$size
    ]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: GET, POST');
    mdrrmoDispatchJson(405, ['success' => false, 'error' => 'method_not_allowed']);
}
mdrrmoDispatchAuthorize('INCIDENT_WRITE_TOKEN');

try {
    $pdo = mdrrmoDispatchDatabase();
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS public.schema_migrations (
        version TEXT PRIMARY KEY,
        applied_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $check = $pdo->prepare('SELECT version FROM public.schema_migrations WHERE version = :version FOR UPDATE');
    $check->execute([':version' => '001_responder_dispatch']);
    if ($check->fetchColumn()) {
        $pdo->commit();
        mdrrmoDispatchJson(200, ['success' => true, 'already_applied' => true, 'migration' => '001_responder_dispatch']);
    }
    $migrationPath = dirname(__DIR__, 3) . '/database/migrations/001_responder_dispatch.sql';
    $sql = file_get_contents($migrationPath);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('Migration file is unavailable.');
    }
    $statements = preg_split('/;\s*(?:\r?\n|$)/', trim($sql));
    foreach ($statements as $statement) {
        if (trim($statement) !== '') $pdo->exec($statement);
    }
    $record = $pdo->prepare('INSERT INTO public.schema_migrations (version) VALUES (:version)');
    $record->execute([':version' => '001_responder_dispatch']);
    $pdo->commit();
    mdrrmoDispatchJson(200, ['success' => true, 'already_applied' => false, 'migration' => '001_responder_dispatch']);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('MDRRMO dispatch migration failed: ' . get_class($e));
    mdrrmoDispatchJson(500, ['success' => false, 'error' => 'migration_failed']);
}
