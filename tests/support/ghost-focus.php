<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/ManagerGhostWatch.php';
require_once dirname(__DIR__,2).'/services/DiagnosticLogger.php';

function preparedReplyGhostFocus(): void
{
    $dir=sys_get_temp_dir().'/ghost-focus-'.bin2hex(random_bytes(8));
    if(!mkdir($dir,0700))throw new RuntimeException('fixture_focus_dir');
    $previous=(new ReflectionProperty(DiagnosticLogger::class,'file'))->getValue();
    DiagnosticLogger::setFile($dir.'/structured.log');
    $path=$dir.'/manager_ghost_focus_1.json';
    $other=$dir.'/manager_ghost_focus_2.json';
    try{
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            INSERT INTO conversations SELECT 102,customer_id,project_key,source_id,channel,entry_channel,attribution_region,attribution_campaign,status,lead_stage_key,manager_id,started_at,last_message_at,closed_at,'SECOND SYNTHETIC',is_test FROM conversations WHERE id=101");
        ProjectAccessService::initializeReadOnly();
        $before=preparedReplySourceState($pdo);
        $unchanged=['changed'=>false,'ready'=>false];
        $sqlStart=count($pdo->executed);
        $passive=ManagerGhostWatch::read(101,1,2,'manager2');
        $passiveSql=array_slice($pdo->executed,$sqlStart);
        preparedReplyCheck('passive watch and other viewers never set owner focus',
            $passive===$unchanged
            &&ManagerGhostWatch::read(101,1,2,'manager3')===$unchanged
            &&ManagerGhostWatch::read(101,2,2,'manager3',true)===$unchanged
            &&ManagerGhostWatch::read(101,3,2,'manager3',true)===null
            &&glob($dir.'/*')===[]);
        $server=$_SERVER;
        try{
            $_SERVER['REQUEST_METHOD']='POST';
            $_SERVER['REQUEST_TIME_FLOAT']=microtime(true)-2;
            preparedReplyCheck('a delayed POST cannot renew focus using the response time',
                ManagerGhostWatch::read(101,1,2,'manager2',true)===$unchanged&&!is_file($path));
            $_SERVER['REQUEST_TIME_FLOAT']=microtime(true)-0.25;
            $receiptMs=(int)floor($_SERVER['REQUEST_TIME_FLOAT']*1000);
            $sqlStart=count($pdo->executed);
            preparedReplyCheck('foreground watch records the owner and keeps the response and SQL unchanged',
                ManagerGhostWatch::read(101,1,2,'manager2',true)===$unchanged&&is_file($path)
                &&array_slice($pdo->executed,$sqlStart)===$passiveSql);
        }finally{$_SERVER=$server;}
        $record=json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
        $start=$receiptMs;
        preparedReplyCheck('focus is private, bounded to one chat and valid for exactly 1800 ms',
            ($record===['cid'=>101,'cabinet'=>'manager2','at_ms'=>$start])
            &&(fileperms($path)&0777)===0600
            &&ManagerGhostFocus::cabinet(101,1,$start-1)===null
            &&ManagerGhostFocus::cabinet(101,1,$start+1799)==='manager2'
            &&ManagerGhostFocus::cabinet(101,1,$start+1800)===null
            &&ManagerGhostFocus::cabinet(102,1,$start)===null
            &&ManagerGhostFocus::cabinet(101,2,$start)===null);
        preparedReplyCheck('Manager3 changes focus even when the displayed message is behind, with no business writes',
            ManagerGhostWatch::read(102,1,2,'manager3',true)===['changed'=>true,'ready'=>false]
            &&ManagerGhostFocus::cabinet(102,1)==='manager3'&&ManagerGhostFocus::cabinet(101,1)===null
            &&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0&&$pdo->cacheWrites===0);
        $pdo->mutate("UPDATE conversations SET status='waiting_manager', manager_id=NULL WHERE id=101");
        ManagerGhostWatch::read(101,2,2,'manager3',true);
        preparedReplyCheck('waiting chats do not qualify for foreground acceleration',!is_file($other));
        $pdo->mutate("UPDATE conversations SET status='manager', manager_id=2 WHERE id=101");
        preparedReplyCheck('assigned admins qualify only as owners',
            ManagerGhostWatch::read(101,2,2,'manager3',true)===$unchanged
            &&ManagerGhostFocus::cabinet(101,2)==='manager3'&&ManagerGhostFocus::cabinet(102,1)==='manager3');

        unlink($path);
        $now=(int)floor(microtime(true)*1000);
        ManagerGhostFocus::observe(101,1,'manager2',$now-1900);
        ManagerGhostFocus::observe(101,1,'manager2',$now+10000);
        ManagerGhostFocus::observe(101,1,'unknown',$now);
        preparedReplyCheck('delayed, future and invalid requests cannot acquire focus',!is_file($path));
        $start=$now-1000;
        ManagerGhostFocus::observe(101,1,'manager2',$start);
        $initial=file_get_contents($path);
        ManagerGhostFocus::observe(101,1,'manager2',$start+160);
        preparedReplyCheck('frequent probes do not slide the focus window on every tick',
            file_get_contents($path)===$initial&&ManagerGhostFocus::cabinet(101,1,$start+1800)===null);
        ManagerGhostFocus::observe(101,1,'manager2',$start+600);
        preparedReplyCheck('a sustained foreground watch renews the window',
            ManagerGhostFocus::cabinet(101,1,$start+1800)==='manager2');
        ManagerGhostFocus::observe(101,1,'manager3',$start+650);
        ManagerGhostFocus::observe(102,1,'manager3',$start+700);
        ManagerGhostFocus::observe(101,1,'manager2',$start+660);
        preparedReplyCheck('switches bypass throttling and late requests cannot undo a switch',
            ManagerGhostFocus::cabinet(101,1,$now)===null&&ManagerGhostFocus::cabinet(102,1,$now)==='manager3');

        $locked=fopen($path,'rb');
        if(!flock($locked,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_focus_lock');
        try{
            ManagerGhostFocus::observe(101,1,'manager2');
            preparedReplyCheck('contended focus files fail closed and never block watch',
                ManagerGhostFocus::cabinet(102,1)===null&&ManagerGhostWatch::read(102,1,0,'manager3',true)===$unchanged);
        }finally{fclose($locked);}
        preparedReplyCheck('failed lock does not replace the record',ManagerGhostFocus::cabinet(102,1,$now)==='manager3');
        file_put_contents($path,'{');
        preparedReplyCheck('corrupt focus records are ignored',ManagerGhostFocus::cabinet(102,1)===null);
        unlink($path);
        symlink($other,$path);
        $preserved=file_get_contents($other);
        ManagerGhostFocus::observe(102,1,'manager2');
        preparedReplyCheck('focus never follows links',ManagerGhostFocus::cabinet(101,1)===null&&file_get_contents($other)===$preserved);
    }finally{
        DiagnosticLogger::setFile((string)$previous);
        foreach(glob($dir.'/*') as $file)unlink($file);
        rmdir($dir);
    }
}
