<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/api_exception_handler.php';
api_install_exception_handler('avatar-pose','AVATAR_APPEARANCE_UNAVAILABLE','Avatar appearance is temporarily unavailable. Normal chat still works.');
require_once dirname(__DIR__).'/includes/base.php';
require_once dirname(__DIR__).'/includes/avatar_pose.php';
header('Cache-Control: no-store');
$user=require_user();$pdo=db();
$input=($_SERVER['REQUEST_METHOD']??'GET')==='POST'?json_decode(request_raw_body(),true):$_GET;
if(!is_array($input))json_out(['error'=>'Invalid request'],400);
$sid=resolve_session_id($pdo,$input['session_id']??'');$member=auth_participant($pdo,$sid,(string)($input['join_token']??''));
if((int)$member['user_id']!==(int)$user['id'])json_out(['error'=>'Unauthorized'],403);
$uid=(int)$user['id'];$admin=in_array($user['role']??'',['admin','developer'],true);
if(isset($input['user_id'])||isset($input['participant_id']))json_out(['error'=>'You can only change your own appearance'],403);
$action=(string)($input['action']??'state');
if($action!=='state'&&($_SERVER['REQUEST_METHOD']??'')!=='POST')json_out(['error'=>'POST required'],405);
if($action!=='state'&&!csrf_verify($input))json_out(['error'=>'Refresh the page and try again'],419);
if($action!=='state'){
    $now=microtime(true);$cooldown=in_array($action,['search','location','weather'],true)?1.0:0.15;
    if($now-(float)($_SESSION['avatar_appearance_rate_'.$action]??0)<$cooldown)json_out(['error'=>'Please wait a moment and try again'],429);
    $_SESSION['avatar_appearance_rate_'.$action]=$now;
}
session_write_close();
try{
 if($action==='site'){
    if(!$admin)json_out(['error'=>'Administrator required'],403);
    if(!is_bool($input['enabled']??null))throw new InvalidArgumentException('Invalid switch');
    aa_change('site',fn($old)=>['enabled'=>$input['enabled']]);json_out(['enabled'=>aa_site()]);
 }
 $enabled=aa_site();
 if(!$enabled&&$action!=='state')json_out(['error'=>'Avatar appearance is disabled'],409);
 $version=$input['version']??0;if(!is_int($version)||$version<0)throw new InvalidArgumentException('Invalid version');
 switch($action){
 case 'save':json_out(['profile'=>aa_save($uid,$version,is_array($input['profile']??null)?$input['profile']:[])]);
 case 'search':json_out(['results'=>aa_search((string)($input['query']??''))]);
 case 'detect-city':json_out(['results'=>aa_detect_cities($input['latitude']??null,$input['longitude']??null)]);
 case 'location':json_out(['profile'=>aa_select_location($uid,$version,(int)($input['location_id']??0))]);
 case 'clear-location':json_out(['profile'=>aa_clear_location($uid,$version)]);
 case 'weather':json_out(['weather'=>aa_weather($uid,true)]);
 case 'sway':
   $p=aa_change('user-'.$uid,function($old){$p=array_merge(aa_default(),$old);if(!$p['enabled'])throw new InvalidArgumentException('Enable your 3D appearance first');if(microtime(true)*1000-$p['motion']<3000)throw new InvalidArgumentException('Wait until your motion finishes');$p['motion']=(int)round(microtime(true)*1000);return $p;});json_out(['motion'=>$p['motion']]);
 case 'state':
   $people=[];
   if($enabled){
    $sql='SELECT p.id,p.user_id FROM participants p WHERE p.session_id=? AND p.last_seen_at>=? AND NOT EXISTS(SELECT 1 FROM user_blocks b WHERE (b.blocker_user_id=? AND b.blocked_user_id=p.user_id) OR (b.blocked_user_id=? AND b.blocker_user_id=p.user_id))';
    $stmt=$pdo->prepare($sql);$stmt->execute([$sid,gmdate('Y-m-d H:i:s',time()-180),$uid,$uid]);
    foreach($stmt->fetchAll(PDO::FETCH_ASSOC)as $r){$p=aa_profile((int)$r['user_id']);$people[]=['id'=>(int)$r['id'],'user_id'=>(int)$r['user_id'],'pose'=>aa_public($p),'weather'=>$p['weather']?aa_weather((int)$r['user_id']):['status'=>'off']];}
   }
   json_out(['enabled'=>$enabled,'admin'=>$admin,'mine'=>aa_profile($uid),'people'=>$people,'now'=>(int)round(microtime(true)*1000)]);
 default:json_out(['error'=>'Unknown action'],400);
 }
}catch(InvalidArgumentException $e){json_out(['error'=>$e->getMessage()],400);}catch(DomainException $e){json_out(['error'=>$e->getMessage()],409);}catch(Throwable $e){error_log('Optional avatar appearance request failed: '.get_class($e));json_out(['error'=>'Avatar appearance or weather is temporarily unavailable. Normal chat still works.'],503);}
