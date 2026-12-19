<?php
// AiDriveApplicationBackup retention: no backup history is kept on the server (owner policy, 2026-12-19).
$tmp=sys_get_temp_dir().'/aidrive-appbackup-'.bin2hex(random_bytes(4)).'/';mkdir($tmp,0777,true);
$root=$tmp.'site/';$private=$tmp.'private/backups/';mkdir($root.'data/system',0777,true);mkdir($root.'data/files',0777,true);
$database=$root.'data/system/db.php';$db=new SQLite3($database);$db->exec('CREATE TABLE t(id INTEGER PRIMARY KEY,v TEXT)');$db->exec("INSERT INTO t(v) VALUES('one')");$db->close();
file_put_contents($root.'index.php',"<?php\n");file_put_contents($root.'data/files/a.txt',"alpha\n");
require dirname(__DIR__).'/plugins/aiDrive/lib/ApplicationBackup.class.php';
function check($condition,$message){if(!$condition)throw new RuntimeException($message);}
$checks=0;function ok($condition,$message){global $checks;check($condition,$message);$checks++;}
function listing($directory){$names=array();foreach(scandir($directory) as $name)if($name!=='.'&&$name!=='..')$names[]=$name;sort($names);return $names;}
function removeTree($path){if(is_link($path)||is_file($path))unlink($path);else{foreach(scandir($path) as $name)if($name!=='.'&&$name!=='..')removeTree($path.'/'.$name);rmdir($path);}}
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
	symlink($tmp,$root.'outside');$message='';try{$service->create();}catch(RuntimeException $e){$message=$e->getMessage();}
	unlink($root.'outside');
	ok(strpos($message,'Symlink found')===0,'create() must still refuse symlinks (got: '.$message.')');
	ok(listing($private)===array('.backup.lock',$second['file'],$second['file'].'.sha256'),'a refused create() must leave neither fragment nor staging behind');

	// The production failure: a database write during the copy phase. The fragment must go, the previous archive must stay.
	$big=$root.'data/files/big.bin';$h=fopen($big,'wb');for($i=0;$i<48;$i++)fwrite($h,random_bytes(4*1048576));fclose($h);// 192MB keeps the copy phase open for the writer below
	file_put_contents($tmp.'writer.php','<?php $end=microtime(true)+(float)$argv[2];while(microtime(true)<$end){$db=new SQLite3($argv[1],SQLITE3_OPEN_READWRITE);$db->busyTimeout(10000);$db->exec("INSERT INTO t(v) VALUES(\'tick\')");$db->close();usleep(100000);}');
	$writer=proc_open(PHP_BINARY.' '.escapeshellarg($tmp.'writer.php').' '.escapeshellarg($database).' 60',array(0=>array('pipe','r'),1=>array('file','/dev/null','w'),2=>array('file','/dev/null','w')),$pipes);
	usleep(150000);$message='';try{$service->create();}catch(RuntimeException $e){$message=$e->getMessage();}
	proc_terminate($writer);proc_close($writer);unlink($big);
	ok($message==='Database changed during backup; retry during maintenance','a database write during the copy phase must still reject the snapshot (got: '.$message.')');
	ok(listing($private)===array('.backup.lock',$second['file'],$second['file'].'.sha256'),'a retryable failure must remove its fragment and keep the previous archive');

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
	ok(listing($private)===array('.backup.lock',$second['file'],$second['file'].'.sha256'),'the prune CLI operation must keep the verified archive');
}catch(Throwable $e){removeTree($tmp);throw $e;}
removeTree($tmp);echo "AI Drive application backup retention tests passed ($checks checks)\n";
