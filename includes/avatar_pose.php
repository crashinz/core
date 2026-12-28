<?php
declare(strict_types=1);

function aa_default(): array {
    return ['version'=>0,'enabled'=>false,'turn'=>0,'lift'=>14,'float'=>18,'depth'=>32,'roll'=>0,'idle'=>false,'idleStrength'=>25,'idleSpeed'=>35,'shadow'=>false,'weather'=>false,'unit'=>'fahrenheit','location'=>null,'motion'=>0,'updated'=>0];
}
function aa_dir(): string { return security_private_storage_directory('avatar-appearance'); }
function aa_read(string $key): array {
    if (!preg_match('/^[a-z0-9-]{1,100}$/D',$key)) throw new InvalidArgumentException('Invalid storage key');
    $path=aa_dir().'/'.$key.'.json';
    if(!is_file($path)) return [];
    if(is_link($path)||filesize($path)>65536) throw new RuntimeException('Appearance storage unavailable');
    $data=json_decode((string)file_get_contents($path),true);
    if(!is_array($data)) throw new RuntimeException('Appearance storage unavailable');
    return $data;
}
function aa_change(string $key, callable $change): array {
    if (!preg_match('/^[a-z0-9-]{1,100}$/D',$key)) throw new InvalidArgumentException('Invalid storage key');
    $path=aa_dir().'/'.$key.'.json';$lock=aa_dir().'/'.$key.'.lock';
    if(is_link($lock)||is_link($path))throw new RuntimeException('Unsafe appearance storage');
    $handle=fopen($lock,'c');if(!$handle||!flock($handle,LOCK_EX))throw new RuntimeException('Appearance storage busy');
    try {
        $data=$change(aa_read($key));
        $encoded=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $temp=$path.'.'.bin2hex(random_bytes(5)).'.tmp';
        if(file_put_contents($temp,$encoded,LOCK_EX)!==strlen($encoded))throw new RuntimeException('Appearance write failed');
        @chmod($temp,0600);
        if(!rename($temp,$path)){@unlink($temp);throw new RuntimeException('Appearance write failed');}
        return $data;
    } finally {flock($handle,LOCK_UN);fclose($handle);}
}
function aa_site(): bool {return (aa_read('site')['enabled']??true)===true;}
function aa_profile(int $uid): array {return array_merge(aa_default(),aa_read('user-'.$uid));}
function aa_normalize(array $input): array {
    $fields=['enabled','turn','lift','float','depth','roll','idle','idleStrength','idleSpeed','shadow','weather','unit'];
    foreach(array_keys($input)as $key)if(!in_array($key,$fields,true))throw new InvalidArgumentException('Unknown appearance field');
    foreach(['enabled','weather']as $key)if(!isset($input[$key])||!is_bool($input[$key]))throw new InvalidArgumentException('Invalid appearance toggle');
    foreach(['turn'=>[-40,40],'lift'=>[-65,65],'float'=>[0,34],'depth'=>[0,100]]as $key=>$range){
        if(!isset($input[$key])||!is_int($input[$key])||$input[$key]<$range[0]||$input[$key]>$range[1])throw new InvalidArgumentException('Appearance value is out of range');
    }
    // Optional fields preserve saved values when an older open client saves its controls.
    foreach(['idle','shadow'] as $key)if(array_key_exists($key,$input)&&!is_bool($input[$key]))throw new InvalidArgumentException('Invalid appearance toggle');
    foreach(['roll'=>[-30,30],'idleStrength'=>[1,100],'idleSpeed'=>[1,100]] as $key=>$range)if(array_key_exists($key,$input)&&(!is_int($input[$key])||$input[$key]<$range[0]||$input[$key]>$range[1]))throw new InvalidArgumentException('Appearance value is out of range');
    if(!in_array($input['unit']??null,['fahrenheit','celsius'],true))throw new InvalidArgumentException('Invalid temperature unit');
    return $input;
}
function aa_save(int $uid,int $expected,array $input):array {
    $normalized=aa_normalize($input);
    return aa_change('user-'.$uid,function($old)use($expected,$normalized){
        $old=array_merge(aa_default(),$old);
        if($old['version']!==$expected)throw new DomainException('Your appearance changed in another window. Reload the settings.');
        return array_merge($old,$normalized,['version'=>$expected+1,'updated'=>time()]);
    });
}
function aa_public(array $profile):array {
    $out=array_intersect_key($profile,array_flip(['enabled','turn','lift','float','depth','roll','idle','idleStrength','idleSpeed','shadow','weather','unit','motion','version']));
    $out['city']=$profile['weather']?($profile['location']['label']??''):'';
    return $out;
}
function aa_remote(string $kind,array $query):array {
    $base=match($kind){'search'=>'https://geocoding-api.open-meteo.com/v1/search','location'=>'https://geocoding-api.open-meteo.com/v1/get','weather'=>'https://api.open-meteo.com/v1/forecast','reverse'=>getenv('CHATSPACE_CITY_LOOKUP_URL')?:'https://nominatim.openstreetmap.org/reverse',default=>throw new InvalidArgumentException('Unknown provider')};
    if(parse_url($base,PHP_URL_SCHEME)!=='https')throw new RuntimeException('Location provider requires HTTPS');
    if(!function_exists('curl_init'))throw new RuntimeException('Weather requires PHP cURL');
    $curl=curl_init($base.'?'.http_build_query($query));$body='';
    // Use the operating system trust store on Windows; certificate verification stays on.
    if(PHP_OS_FAMILY==='Windows'&&defined('CURLSSLOPT_NATIVE_CA'))curl_setopt($curl,CURLOPT_SSL_OPTIONS,CURLSSLOPT_NATIVE_CA);
    curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>4,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_USERAGENT=>'ChatSpace-Avatar-Weather/1.0 (+https://github.com/crashinz/core)',CURLOPT_WRITEFUNCTION=>function($c,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>131072)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
    if(!$ok||$status!==200)throw new RuntimeException('Weather provider is temporarily unavailable');
    $data=json_decode($body,true,32,JSON_THROW_ON_ERROR);if(!is_array($data)||!empty($data['error']))throw new RuntimeException('Weather provider returned an invalid response');return $data;
}
function aa_location(array $r):array {
    if(!isset($r['id'],$r['name'],$r['latitude'],$r['longitude'])||!is_numeric($r['latitude'])||!is_numeric($r['longitude']))throw new RuntimeException('Location unavailable');
    if(abs((float)$r['latitude'])>90||abs((float)$r['longitude'])>180)throw new RuntimeException('Location unavailable');
    $label=implode(', ',array_unique(array_filter([(string)$r['name'],(string)($r['admin1']??''),(string)($r['country']??'')])));
    return ['id'=>(int)$r['id'],'label'=>mb_substr($label,0,160),'lat'=>round((float)$r['latitude'],2),'lon'=>round((float)$r['longitude'],2)];
}
function aa_search(string $query):array {
    $query=trim($query);if(mb_strlen($query)<2||mb_strlen($query)>80)throw new InvalidArgumentException('Enter a city or region (2–80 characters)');
    $key='search-'.hash('sha256',mb_strtolower($query));$cache=aa_read($key);
    if(($cache['expires']??0)>time())return $cache['results'];
    $items=[];foreach(aa_remote('search',['name'=>$query,'count'=>5,'language'=>'en','format'=>'json'])['results']??[]as $r){$p=aa_location($r);$items[]=['id'=>$p['id'],'label'=>$p['label']];}
    aa_change($key,fn($old)=>['expires'=>time()+86400,'results'=>$items]);return $items;
}
function aa_select_location(int $uid,int $expected,int $id):array {
    if($id<1)throw new InvalidArgumentException('Choose a city from the results');
    $key='location-'.$id;$cached=aa_read($key);
    $location=($cached['expires']??0)>time()?$cached['location']:aa_location(aa_remote('location',['id'=>$id]));
    if(($cached['expires']??0)<=time())aa_change($key,fn($old)=>['expires'=>time()+2592000,'location'=>$location]);
    return aa_change('user-'.$uid,function($old)use($expected,$location){$old=array_merge(aa_default(),$old);if($old['version']!==$expected)throw new DomainException('Appearance changed. Reload the settings.');return array_merge($old,['location'=>$location,'version'=>$expected+1]);});
}
function aa_clear_location(int $uid,int $expected):array {
    return aa_change('user-'.$uid,function($old)use($expected){
        $old=array_merge(aa_default(),$old);
        if($old['version']!==$expected)throw new DomainException('Appearance changed. Reload the settings.');
        return array_merge($old,['location'=>null,'weather'=>false,'version'=>$expected+1,'updated'=>time()]);
    });
}
function aa_detect_cities(mixed $latitude,mixed $longitude):array {
    if(!is_numeric($latitude)||!is_numeric($longitude)||!is_finite((float)$latitude)||!is_finite((float)$longitude)||abs((float)$latitude)>90||abs((float)$longitude)>180)throw new InvalidArgumentException('Location unavailable. Choose a city manually.');
    // Coarse city lookup only. Never persist device coordinates in a user profile.
    $lat=round((float)$latitude,2);$lon=round((float)$longitude,2);
    $key='reverse-'.hash('sha256',$lat.','.$lon);$cache=aa_read($key);
    if(($cache['expires']??0)>time())return $cache['results'];
    aa_change('reverse-rate',static function($old){$now=microtime(true);if($now-(float)($old['last']??0)<1.1)throw new InvalidArgumentException('City lookup is busy. Please try again in a moment.');return ['last'=>$now];});
    $data=aa_remote('reverse',['lat'=>$lat,'lon'=>$lon,'zoom'=>10,'format'=>'jsonv2','addressdetails'=>1,'accept-language'=>'en']);
    $address=$data['address']??[];$city=$address['city']??$address['town']??$address['village']??$address['municipality']??'';
    if(!is_string($city)||$city==='')throw new InvalidArgumentException('No city was found. Choose any city manually.');
    $results=aa_search(mb_substr($city,0,80));
    aa_change($key,static fn($old)=>['expires'=>time()+86400,'results'=>$results]);
    return $results;
}
function aa_weather(int $uid,bool $refresh=false):array {
    $p=aa_profile($uid);if(!$p['weather']||!$p['location'])return ['status'=>'off'];
    $loc=$p['location'];$key='weather-'.$loc['id'];$cached=aa_read($key);$age=time()-(int)($cached['at']??0);
    if($refresh&&$age>600){
        $data=aa_remote('weather',['latitude'=>$loc['lat'],'longitude'=>$loc['lon'],'current'=>'temperature_2m,weather_code','timezone'=>'GMT','forecast_days'=>1]);
        $temp=$data['current']['temperature_2m']??null;$code=$data['current']['weather_code']??null;
        if(!is_numeric($temp)||!is_numeric($code))throw new RuntimeException('Weather data unavailable');
        $cached=aa_change($key,fn($old)=>['at'=>time(),'temperature'=>(float)$temp,'code'=>(int)$code]);$age=0;
    }
    if(!$cached||$age>3600)return ['status'=>'unavailable'];
    return ['status'=>$age>900?'stale':'current','at'=>$cached['at'],'temperature'=>round($p['unit']==='fahrenheit'?$cached['temperature']*9/5+32:$cached['temperature']),'unit'=>$p['unit']==='fahrenheit'?'°F':'°C','code'=>$cached['code']];
}
