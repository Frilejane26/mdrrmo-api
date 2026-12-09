<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/dispatch_helpers.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    mdrrmoDispatchJson(405,['success'=>false,'error'=>'method_not_allowed']);
}
mdrrmoDispatchAuthorize('INCIDENT_WRITE_TOKEN');
try {
    $pdo=mdrrmoDispatchDatabase();
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS public.schema_migrations (
        version TEXT PRIMARY KEY,
        applied_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $version='002_gis_facilities';
    $check=$pdo->prepare('SELECT version FROM public.schema_migrations WHERE version=:version FOR UPDATE');
    $check->execute([':version'=>$version]);
    if($check->fetchColumn()){
        $pdo->commit();
        mdrrmoDispatchJson(200,['success'=>true,'already_applied'=>true,'migration'=>$version]);
    }
    $path=dirname(__DIR__,3).'/database/migrations/002_gis_facilities.sql';
    if(!is_file($path)||!is_readable($path)) throw new RuntimeException('Migration file unavailable.');
    $sql=file_get_contents($path);
    if($sql===false||trim($sql)==='') throw new RuntimeException('Migration file empty.');
    $statements=preg_split('/;\s*(?:\r?\n|$)/',trim($sql));
    foreach($statements as $statement) if(trim($statement)!=='') $pdo->exec($statement);
    $record=$pdo->prepare('INSERT INTO public.schema_migrations(version) VALUES(:version)');
    $record->execute([':version'=>$version]);
    $pdo->commit();
    mdrrmoDispatchJson(200,['success'=>true,'already_applied'=>false,'migration'=>$version]);
} catch(Throwable $e) {
    if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
    error_log('MDRRMO GIS facility migration failed: '.get_class($e));
    mdrrmoDispatchJson(500,['success'=>false,'error'=>'migration_failed']);
}