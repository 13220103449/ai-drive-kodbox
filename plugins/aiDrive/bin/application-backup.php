<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/lib/ApplicationBackup.class.php';
if(count($argv)<4){fwrite(STDERR,"Usage: application-backup.php create|verify|stage-restore SITE_ROOT PRIVATE_DIRECTORY [ARCHIVE] [NEW_RESTORE_DIRECTORY]\n");exit(2);}
/* 2026-11-29：一致性校验要求打包全程 SQLite 零写入，而外部 API 调用都会写审计行——家里侧有个每半小时
 * 整点后 5 秒的轮询（03:30:05 的 list 连续五晚撞上 03:30 的备份），queue-worker 让路（d50b84f）管不到它。
 * 对策：①cron 挪到 03:17（避开整/半点轮询，前后各留十余分钟）；②脚本自身重试——被并发写打断后
 * 等 300 秒再试，最多 3 次；两次都撞上的概率对任何偶发写入都足够低。维护标记按次创建/清除，
 * 重试间隔里 queue-worker 正常干活。 */
$marker='';
try{
	$service=new AiDriveApplicationBackup($argv[2],$argv[3]);
	switch($argv[1]){
		case 'create':
			$maxAttempts=3;
			for($attempt=1;;$attempt++){
				$path=realpath($argv[2]).'/data/ai-drive/maintenance.flag';
				$handle=@fopen($path,'x');
				if(!$handle)throw new RuntimeException('Maintenance already active; do not remove another task marker');
				fwrite($handle,strval(time()));fclose($handle);$marker=$path;
				try{
					$result=$service->create();
					break;
				}catch(RuntimeException $e){
					if($attempt>=$maxAttempts||strpos($e->getMessage(),'Database changed during backup')===false)throw $e;
					// 先清维护标记再睡：等待期间 queue-worker 照常干活，不白停 5 分钟
					if($marker&&is_file($marker))unlink($marker);
					$marker='';
					fwrite(STDERR,'backup attempt '.$attempt.' interrupted ('.$e->getMessage().'); retrying in 300s'."\n");
					sleep(300);
				}finally{
					if($marker&&is_file($marker))unlink($marker);
					$marker='';
				}
			}
			break;
		case 'verify':$manifest=$service->verify($argv[4]);$result=array('verified'=>true,'files'=>count($manifest['files']),'scope'=>$manifest['scope']);break;
		case 'stage-restore':$result=$service->stageRestore($argv[4],$argv[5]);break;
		default:throw new RuntimeException('Unknown backup operation');
	}
	echo json_encode($result,JSON_UNESCAPED_SLASHES)."\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");$failed=true;}finally{if($marker&&is_file($marker))unlink($marker);}
if(isset($failed))exit(1);
