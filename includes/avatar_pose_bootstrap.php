<?php
declare(strict_types=1);
// Optional hook: emit nothing if missing, incomplete, disabled for this member, or broken.
if (!isset($pdo,$participant,$session,$user)) return;
foreach(['includes/avatar_pose.php', 'api/avatar_pose.php', 'assets/js/avatar-pose/client.js', 'assets/js/avatar-pose/weather-labels.js', 'assets/css/avatar-pose.css'] as $aaFile)if(!is_readable(dirname(__DIR__).'/'.$aaFile))return;
require_once __DIR__.'/avatar_pose.php';
$aaAdmin=in_array($user['role']??'',['admin','developer'],true);
if(!aa_site()&&!$aaAdmin)return;
$aaConfig=['endpoint'=>app_url('/api/avatar_pose.php'),'session_id'=>$session['public_id'],'join_token'=>$participant['join_token'],'own'=>(int)$participant['id'],'user'=>(int)$user['id'],'room'=>$room['public_id'],'csrf'=>csrf_token(),'admin'=>$aaAdmin];
?>
<script id="avatar-pose-config" type="application/json"><?= json_encode($aaConfig,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
<link id="avatar-pose-style" rel="stylesheet" href="<?= e(app_url('/assets/css/avatar-pose.css?v='.(string)filemtime(dirname(__DIR__).'/assets/css/avatar-pose.css'))) ?>">
<script type="module" src="<?= e(app_url('/assets/js/avatar-pose/client.js?v='.(string)filemtime(dirname(__DIR__).'/assets/js/avatar-pose/client.js'))) ?>"></script>
