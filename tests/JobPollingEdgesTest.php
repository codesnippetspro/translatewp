<?php

declare(strict_types=1);
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\ReadinessBudget;
use TranslateWP\Functionality\Indexer;
require dirname(__DIR__).'/vendor/autoload.php';
require_once __DIR__.'/wp-test-stubs.php';

// The job status poll under load and against an older service: a pass reads each job once, stops at its
// deadline, carries the rest to the next pass, and applies a job's outcome once, to rows still waiting on that
// job, even when passes overlap.

final class PollingEdgesQueue extends IndexQueue {
    public ?array $fixtureJobs = null;
    public int $holds = 0;
    public int $effectiveFinishes = 0;
    public int $scans = 0;
    public float $clock = 100.0;
    public float $finishSeconds = 0.0;
    public int $rowLookups = 0;
    public $afterRowLookup = null;
    public function rows_of_jobs(array $job_ids): array {
        $this->rowLookups++;
        $rows=parent::rows_of_jobs($job_ids);
        if($this->afterRowLookup){
            $callback=$this->afterRowLookup;
            $this->afterRowLookup=null;
            $callback();
        }
        return $rows;
    }
    public function remembered_jobs(): array {
        $this->scans++;
        return $this->fixtureJobs ?? parent::remembered_jobs();
    }
    public function finish_job(string $job_id, string $outcome, ?array $rows = null): array {
        $finished = parent::finish_job($job_id, $outcome, $rows);
        if ($finished) $this->effectiveFinishes++;
        $this->clock += $this->finishSeconds;
        return $finished;
    }
    public function hold_background(int $until): void {
        $this->holds++;
        parent::hold_background($until);
    }
}
function fixture(): array {
    wp_test_reset(['site'=>['id'=>'site','token'=>'fixture-token']]);
    $q=new PollingEdgesQueue();
    return [$q,new Indexer('', '', $q, null, false)];
}
function demand(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function fallback(): void {
    $GLOBALS['wp_test_job_status_response']=['response'=>['code'=>404],'body'=>'{}'];
}
function seed(PollingEdgesQueue $q, int $count): array {
    $q->enqueue(array_map(static fn($n)=>['object_type'=>'page','object_id'=>$n,'language'=>'de','url'=>"https://example.com/p$n",'priority'=>1],range(1,$count)));
    $ids=[];
    foreach($q->list_rows() as $row){
        $id=(int)$row['id']; $job='job-'.$row['object_id'];
        update_post_meta($id,'_twp_status',IndexQueue::STATUS_DONE);
        $q->remember_job($id,$job); $ids[$job]=$id;
    }
    return $ids;
}
$cases=[];
$cases['bulk 600 and resume']=static function(){
    [$q,$indexer]=fixture(); $q->fixtureJobs=[];
    for($i=1;$i<=601;$i++) $q->fixtureJobs['job-'.$i]=[$i];
    $first=$indexer->poll_remembered_jobs(new ReadinessBudget());
    $second=$indexer->poll_remembered_jobs(new ReadinessBudget());
    $calls=$GLOBALS['wp_test_job_status_calls'];
    echo json_encode(['firstCount'=>count($first),'firstBatchSizes'=>array_map('count',array_slice($calls,0,3)),'nextFirst'=>array_key_first($second)]).PHP_EOL;
    demand(count($first)===600 && array_map('count',array_slice($calls,0,3))===[200,200,200] && array_key_first($second)==='job-601','bulk path does not observe 600 unique jobs then continue');
};
$cases['fallback deadline']=static function(){
    [$q,$indexer]=fixture(); $q->fixtureJobs=['first'=>[1]]; fallback();
    $starts=[];
    wp_test_set_filter('translatewp_site_request_headers',static function($headers) use($q,&$starts){
        $starts[]=$q->clock; $q->clock+=1.1; return $headers;
    });
    $budget=new ReadinessBudget(1.0,static fn()=>$q->clock);
    $indexer->poll_remembered_jobs($budget);
    echo json_encode(['dispatchTimes'=>$starts,'deadline'=>101.0]).PHP_EOL;
    demand(count($starts)===1,'404 fallback dispatches a GET after the shared deadline');
};
$cases['fallback rotation']=static function(){
    [$q,$indexer]=fixture(); $q->fixtureJobs=[];
    for($i=1;$i<=600;$i++) $q->fixtureJobs['job-'.$i]=[$i];
    fallback();
    $indexer->poll_remembered_jobs(new ReadinessBudget());
    $indexer->poll_remembered_jobs(new ReadinessBudget());
    $gets=$GLOBALS['wp_test_job_status_requests'];
    echo json_encode(['singleReads'=>$gets]).PHP_EOL;
    demand(count(array_unique($gets))===6,'fallback revisits the same three open jobs instead of reaching later jobs');
};
$cases['overlap and no attempt']=static function(){
    [$q,$outer]=fixture(); $id=seed($q,1)['job-1'];
    $inner=new Indexer('', '', $q, null, false);
    $GLOBALS['wp_test_job_states']['job-1']='done';
    $GLOBALS['wp_test_job_failures']['job-1']=['code'=>'background_deferred','reason'=>'service_restarted','retryAfterSeconds'=>60];
    $overlap=false;
    wp_test_set_filter('translatewp_site_request_headers',static function($headers) use($inner,&$overlap){
        if(!$overlap){ $overlap=true; $inner->poll_remembered_jobs(new ReadinessBudget()); }
        return $headers;
    });
    $outer->poll_remembered_jobs(new ReadinessBudget());
    $row=$q->list_rows()[0];
    echo json_encode(['state'=>$row['status'],'attempts'=>get_post_meta($id,'_twp_attempts',true),'outcome'=>$q->job_outcome($id),'effectiveFinishes'=>$q->effectiveFinishes,'backgroundHolds'=>$q->holds]).PHP_EOL;
    demand($row['status']===IndexQueue::STATUS_PENDING && (int)get_post_meta($id,'_twp_attempts',true)===0,'restart hand-back did not requeue without an attempt');
    demand($q->effectiveFinishes===1 && $q->holds===1,'a stale second answer repeats the background hold after the job was already applied');
};
$cases['terminal work deadline']=static function(){
    [$q,$indexer]=fixture(); $jobs=seed($q,60);
    foreach(array_keys($jobs) as $job) $GLOBALS['wp_test_job_states'][$job]='done';
    $q->finishSeconds=0.005;
    // Leave less than a tenth of a second when the first response arrives.
    wp_test_set_filter('translatewp_site_request_headers',static function($headers) use($q){ $q->clock+=0.92; return $headers; });
    $budget=new ReadinessBudget(1.0,static fn()=>$q->clock);
    $indexer->poll_remembered_jobs($budget);
    echo json_encode(['finished'=>$q->effectiveFinishes,'queueScans'=>$q->scans,'elapsed'=>$q->clock-100.0,'remainingJobs'=>count($q->remembered_jobs())]).PHP_EOL;
    demand($q->clock<=101.0051,'terminal outcomes continue applying after the shared deadline');
};
$cases['overlap after lookup']=static function(){
    [$q,$outer]=fixture(); $id=seed($q,1)['job-1'];
    $inner=new Indexer('', '', $q, null, false);
    $GLOBALS['wp_test_job_states']['job-1']='done';
    $GLOBALS['wp_test_job_failures']['job-1']=['code'=>'background_deferred','reason'=>'service_restarted','retryAfterSeconds'=>60];
    $q->afterRowLookup=static function()use($inner,$q,$id){
        $inner->poll_remembered_jobs(new ReadinessBudget());
        update_post_meta($id,'_twp_status',IndexQueue::STATUS_DONE);
        $q->remember_job($id,'replacement');
    };
    $outer->poll_remembered_jobs(new ReadinessBudget());
    $row=$q->list_rows()[0];
    echo json_encode(['status'=>$row['status'],'job'=>$q->job_id($id),'holds'=>$q->holds]).PHP_EOL;
    demand($row['status']===IndexQueue::STATUS_DONE && $q->job_id($id)==='replacement' && $q->holds===1,'old snapshot reapplies the hand-back to a row now waiting on a replacement job');
};
$cases['terminal batch uses one row lookup']=static function(){
    [$q,$indexer]=fixture(); $jobs=seed($q,10);
    foreach(array_keys($jobs) as $job) $GLOBALS['wp_test_job_states'][$job]='done';
    $indexer->poll_remembered_jobs(new ReadinessBudget());
    echo json_encode(['jobs'=>count($jobs),'jobRowLookups'=>$q->rowLookups]).PHP_EOL;
    demand($q->rowLookups===1,'finish_job repeats the meta query for each terminal outcome');
};
$cases['rebound while released']=static function(){
    [$q,$indexer]=fixture(); $id=seed($q,1)['job-1'];
    // The row is given to a replacement job between the release's lookup and its write, at either moment a release can have one.
    $rebind=static function() use($q,$id){ $q->remember_job($id,'replacement'); };
    $GLOBALS['wp_test_before_meta_write']=static function($kind,$post) use($rebind,$id){ if($post===$id) $rebind(); };
    add_action('delete_post_meta',static function($meta_ids,$post,$key) use($rebind,$id){ if($post===$id && '_twp_job_id'===$key){ remove_filter('delete_post_meta'); $rebind(); } },10,3);
    $finished=$q->finish_job('job-1','deferred',[$id]);
    echo json_encode(['finished'=>$finished,'job'=>$q->job_id($id)]).PHP_EOL;
    demand([]===$finished && 'replacement'===$q->job_id($id),'the release erased the replacement binding');
    $finished=$q->finish_job('replacement','done',[$id]);
    demand([$id]===$finished && ''===$q->job_id($id) && 'done'===$q->job_outcome($id),'the replacement job then releases its row as usual');
};
$failed=0;
foreach($cases as $name=>$case){
    if(isset($argv[1]) && $name!==$argv[1]) continue;
    try{$case(); echo "PASS $name\n";}catch(Throwable $e){$failed++;echo "FAIL $name: {$e->getMessage()}\n";}
}
if ($failed) { fwrite(STDERR, "JobPollingEdgesTest failed with {$failed} case(s)\n"); exit(1); }
echo "JobPollingEdgesTest passed\n";
