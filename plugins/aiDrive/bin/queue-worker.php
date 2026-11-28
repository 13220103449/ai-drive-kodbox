<?php
// Run via cron as the website owner; never exposed as an HTTP worker endpoint.
// Consumes the Baidu mirror queue and runs the periodic reconcile (v0.9.0+).
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
define('MOD','plugin');define('ST','aiDrive');define('ACT','queueWorker');define('ACTION','plugin.aiDrive.queueWorker');
$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_HOST']='localhost';$_SERVER['SCRIPT_NAME']='/index.php';$_SERVER['SCRIPT_FILENAME']=dirname(__DIR__,3).'/index.php';$_SERVER['REQUEST_URI']='/index.php';
ob_start();require dirname(__DIR__,3).'/config/config.php';think_config($GLOBALS['config']['databaseDefault']);think_config($GLOBALS['config']['database']);KodIO::initSystemPath();if(!defined('STATIC_PATH'))define('STATIC_PATH',BASIC_PATH.'static/');require dirname(__DIR__).'/app.php';
// Yield to application-backup while its maintenance flag is fresh (set in
// application-backup.php create); without this the worker keeps writing the
// SQLite database mid-backup and every scheduled backup fails with
// "Database changed during backup". A stale flag (backup crashed, finally
// never ran) older than 30 minutes is removed so backups can resume.
$maintFlag=BASIC_PATH.'data/ai-drive/maintenance.flag';
if(is_file($maintFlag)){
	ob_end_clean();
	if(time()-(int)@file_get_contents($maintFlag)<1800){exit;}
	@unlink($maintFlag);
	ob_start();
}
try{$plugin=new aiDrivePlugin();$result=$plugin->runMirrorWorker();ob_end_clean();echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";}catch(Throwable $e){ob_end_clean();fwrite(STDERR,"AI Drive mirror worker failed; inspect private application logs\n");exit(1);}
