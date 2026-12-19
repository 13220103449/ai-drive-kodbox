<?php
// AiDriveApplicationBackup, owner policy since 2026-12-19: no backup history is kept on the server, and a backup is
// rejected only when files change while it is built. The database snapshot follows the file copy, so database-only
// writes (task logs, sessions, audit rows) no longer matter; the files are re-hashed against the snapshot.
$tmp=sys_get_temp_dir().'/aidrive-appbackup-'.bin2hex(random_bytes(4)).'/';mkdir($tmp,0777,true);
$root=$tmp.'site/';$private=$tmp.'private/backups/';mkdir($root.'data/system',0777,true);mkdir($root.'data/files',0777,true);
$database=$root.'data/system/db.php';$db=new SQLite3($database);$db->exec('CREATE TABLE t(id INTEGER PRIMARY KEY,v TEXT)');$db->exec("INSERT INTO t(v) VALUES('one')");$db->close();
file_put_contents($root.'index.php',"<?php\n");file_put_contents($root.'data/files/a.txt',"alpha\n");
require dirname(__DIR__).'/plugins/aiDrive/lib/ApplicationBackup.class.php';
function check($condition,$message){if(!$condition)throw new RuntimeException($message);}
$checks=0;function ok($condition,$message){global $checks;check($condition,$message);$checks++;}
function listing($directory){$names=array();foreach(scandir($directory) as $name)if($name!=='.'&&$name!=='..')$names[]=$name;sort($names);return $names;}
function removeTree($path){if(is_link($path)||is_file($path))unlink($path);else{foreach(scandir($path) as $name)if($name!=='.'&&$name!=='..')removeTree($path.'/'.$name);rmdir($path);}}
function attempt($service){$message='';try{$service->create();}catch(RuntimeException $e){$message=$e->getMessage();}return $message;}
// 'exec' makes the helper itself the child process, so proc_terminate() reaches it instead of a wrapping shell.
function spawn($script,$argument){return proc_open('exec '.PHP_BINARY.' '.escapeshellarg($script).' '.escapeshellarg($argument).' 60',array(0=>array('pipe','r'),1=>array('file','/dev/null','w'),2=>array('file','/dev/null','w')),$pipes);}
function stop($process){proc_terminate($process);proc_close($process);}
$changed='Local content changed during backup; retry during maintenance';
file_put_contents($tmp.'tick.php',<<<'PHP'
<?php $end=microtime(true)+(float)$argv[2];while(microtime(true)<$end){$db=new SQLite3($argv[1],SQLITE3_OPEN_READWRITE);$db->busyTimeout(10000);$db->exec("INSERT INTO t(v) VALUES('tick')");$db->close();usleep(100000);}
PHP);
file_put_contents($tmp.'touch.php',<<<'PHP'
<?php $end=microtime(true)+(float)$argv[2];while(microtime(true)<$end){file_put_contents($argv[1],'changed '.microtime(true)."\n");usleep(100000);}
PHP);
file_put_contents($tmp.'add.php',<<<'PHP'
<?php $end=microtime(true)+(float)$argv[2];$i=0;while(microtime(true)<$end){file_put_contents($argv[1].'/new-'.getmypid().'-'.($i++).'.txt',"new\n");usleep(100000);}
PHP);
try{
	$service=new AiDriveApplicationBackup($root,$private);

	// prune(): only the newest verified archive survives, with its checksum; unjudged archives are left alone.
	$ids=array('application-20261201-000000-aaaaaaaa','application-20261202-000000-bbbbbbbb','application-20261203-000000-cccccccc');
	foreach($ids as $id){file_put_contents($private.$id.'.zip','archive');file_put_contents($private.$id.'.zip.sha256',hash('sha256','archive')."\n");}
	file_put_contents($private.'application-20261101-000000-99999999.zip.sha256',"orphan\n");
	file_put_contents($private.'application-20261204-000000-dddddddd.zip.incomplete','failed run');
	mkdir($private.'application-20261204-000000-eeeeeeee.stage');file_put_contents($private.'application-20261204-000000-eeeeeeee.stage/x','staged');file_put_contents($private.'application-20261204-000000-eeeeeeee.zip','never verified');
	file_put_contents($private.'application-20261205-000000-ffffffff.zip','not ours to judge');
	$removed=$service->prune();sort($removed);
	ok(listing($private)===array('.backup.lock','application-20261203-000000-cccccccc.zip','application-20261203-000000-cccccccc.zip.sha256','application-20261205-000000-ffffffff.zip'),'prune() must keep only the newest verified archive, its checksum and archives it cannot judge');
	ok($removed===array('application-20261101-000000-99999999.zip.sha256','application-20261201-000000-aaaaaaaa.zip','application-20261201-000000-aaaaaaaa.zip.sha256','application-20261202-000000-bbbbbbbb.zip','application-20261202-000000-bbbbbbbb.zip.sha256','application-20261204-000000-dddddddd.zip.incomplete','application-20261204-000000-eeeeeeee.zip'),'prune() must report every removed file');
	unlink($private.'application-20261205-000000-ffffffff.zip');
	file_put_contents($private.'application-20261201-000000-aaaaaaaa.zip','archive');file_put_contents($private.'application-20261201-000000-aaaaaaaa.zip.sha256',"x\n");
	$service->prune(2);
	ok(listing($private)===array('.backup.lock','application-20261201-000000-aaaaaaaa.zip','application-20261201-000000-aaaaaaaa.zip.sha256','application-20261203-000000-cccccccc.zip','application-20261203-000000-cccccccc.zip.sha256'),'prune(2) must keep the two newest verified archives');

	// create(): a new verified archive replaces the previous one.
	foreach(listing($private) as $name)if($name!=='.backup.lock')unlink($private.$name);
	$first=$service->create();sleep(1);$second=$service->create();
	ok($second['file']!==$first['file'],'each create() must produce its own archive');
	ok(in_array($first['file'],$second['pruned'],true)&&in_array($first['file'].'.sha256',$second['pruned'],true),'a successful create() must prune the previous archive and its checksum');
	ok(listing($private)===array('.backup.lock',$second['file'],$second['file'].'.sha256'),'after create() only the newest archive remains');
	ok(count($service->verify($private.$second['file'])['files'])===3,'the retained archive must verify');

	// A refused create() (symlink) must not leave its archive behind.
	symlink($tmp,$root.'outside');$message=attempt($service);unlink($root.'outside');
	ok(strpos($message,'Symlink found')===0,'create() must still refuse symlinks (got: '.$message.')');
	ok(listing($private)===array('.backup.lock',$second['file'],$second['file'].'.sha256'),'a refused create() must leave neither fragment nor staging behind');

	// 96MB keeps every later backup open for at least a few hundred milliseconds, longer than the helpers' 100ms cadence.
	$big=$root.'data/files/big.bin';$h=fopen($big,'wb');for($i=0;$i<24;$i++)fwrite($h,random_bytes(4*1048576));fclose($h);

	// The production failure of 2026-12: a database write during the backup. It must not matter any more, and the
	// archived database must be the state at snapshot time, i.e. after those writes began.
	$writer=spawn($tmp.'tick.php',$database);usleep(300000);$third=$service->create();stop($writer);
	ok($third['file']!==$second['file'],'database writes during the backup must not reject it');
	$zip=new ZipArchive();$zip->open($private.$third['file']);$zip->extractTo($tmp.'check/','data/system/db.php');$zip->close();
	$db=new SQLite3($tmp.'check/data/system/db.php');$ticks=(int)$db->querySingle("SELECT COUNT(*) FROM t WHERE v='tick'");$db->close();removeTree($tmp.'check');
	ok($ticks>0,'the archived database must be the snapshot taken after the copy phase (tick rows: '.$ticks.')');
	ok(count($service->verify($private.$third['file'])['files'])===4,'the archive must hold every file and the database');
	ok(in_array($second['file'],$third['pruned'],true),'a successful create() must prune the previous archive');
	ok(listing($private)===array('.backup.lock',$third['file'],$third['file'].'.sha256'),'after create() only the newest archive remains');

	// A file modified while the backup is built must still reject it, without leaving anything behind.
	$modifier=spawn($tmp.'touch.php',$root.'data/files/a.txt');usleep(300000);$message=attempt($service);stop($modifier);file_put_contents($root.'data/files/a.txt',"alpha\n");
	ok($message===$changed,'a file modified during the backup must reject it (got: '.$message.')');
	ok(listing($private)===array('.backup.lock',$third['file'],$third['file'].'.sha256'),'a rejected create() must leave neither fragment nor staging behind');

	// So must a file added while the backup is built.
	$adder=spawn($tmp.'add.php',$root.'data/files');usleep(300000);$message=attempt($service);stop($adder);foreach(glob($root.'data/files/new-*') as $file)unlink($file);
	ok($message===$changed,'a file added during the backup must reject it (got: '.$message.')');
	ok(listing($private)===array('.backup.lock',$third['file'],$third['file'].'.sha256'),'a rejected create() must leave neither fragment nor staging behind');

	// prune() never competes with a running backup.
	$lock=fopen($private.'.backup.lock','c+');flock($lock,LOCK_EX);$refused='';
	try{$service->prune();}catch(RuntimeException $e){$refused=$e->getMessage();}
	flock($lock,LOCK_UN);fclose($lock);
	ok($refused==='A backup is already running','prune() must not run while a backup holds the lock');

	// CLI: application-backup.php prune
	file_put_contents($private.'application-20261206-000000-0a0a0a0a.zip.incomplete','stale');
	exec(PHP_BINARY.' '.escapeshellarg(dirname(__DIR__).'/plugins/aiDrive/bin/application-backup.php').' prune '.escapeshellarg($root).' '.escapeshellarg($private).' 2>/dev/null',$lines,$code);
	$output=json_decode((string)end($lines),true);
	ok($code===0&&is_array($output)&&in_array('application-20261206-000000-0a0a0a0a.zip.incomplete',$output['removed'],true),'the prune CLI operation must remove and report leftovers');
	ok(listing($private)===array('.backup.lock',$third['file'],$third['file'].'.sha256'),'the prune CLI operation must keep the verified archive');
}catch(Throwable $e){removeTree($tmp);throw $e;}
removeTree($tmp);echo "AI Drive application backup retention and consistency tests passed ($checks checks)\n";
