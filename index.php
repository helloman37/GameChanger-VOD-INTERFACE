<?php

declare(strict_types=1);

const GV_VERSION = '1.0.115';
const GV_ADDON_BATCH_SIZE = 8;
const GV_STREAM_TIMEOUT = 30;
const GV_STREAM_BUDGET = 65;
const GV_TMDB = 'https://api.themoviedb.org/3';
const GV_IMAGE = 'https://image.tmdb.org/t/p/';
final class GvError extends RuntimeException {}

function gv_e(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
// HTTP routes are not filesystem paths. Windows dirname() can produce
// backslashes which browsers interpret as a network-path (//admin/) URL.
function gv_route_base(string $path,bool $admin): ?string {
    $path=str_replace('\\','/',$path);
    $path=explode('?',$path,2)[0];
    if(defined('GV_STREAM_ENTRY'))$path=preg_replace('~(/stream\.php)/.*$~i','$1',$path)??$path;
    if(!str_starts_with($path,'/'))return null;
    $segments=[];
    foreach(explode('/',$path) as $segment){
        if($segment==='')continue;
        $decoded=rawurldecode($segment);
        if($decoded==='.'||$decoded==='..'||str_contains($decoded,'/')||str_contains($decoded,'\\')||str_contains($decoded,'%')||preg_match('/[\x00-\x1f\x7f]/',$decoded))return null;
        $segments[]=$decoded;
    }
    if($segments&&in_array(strtolower((string)end($segments)),['index.php','stream.php'],true))array_pop($segments);
    if($admin){
        if(!$segments||strcasecmp((string)end($segments),'admin')!==0)return null;
        array_pop($segments);
    }
    return $segments?'/'.implode('/',array_map('rawurlencode',$segments)).'/':'/';
}
function gv_player_only(): bool {
    return !defined('GV_ADMIN_ENTRY')&&($_GET['view']??'')==='watch'&&($_GET['player_only']??'')==='1';
}
function gv_base(): string {
    $admin=defined('GV_ADMIN_ENTRY');
    // Apache may expose the original pretty URL instead of index.php.
    if(gv_player_only()){
        $uri=explode('?',(string)($_SERVER['REQUEST_URI']??''),2)[0];
        if(preg_match('~^(.*)/(?:movie/[0-9]+|tv/[0-9]+/(?:s[0-9]+/e[0-9]+|[0-9]+/[0-9]+))/?$~D',$uri,$match)){
            $base=gv_route_base(rtrim($match[1],'/').'/index.php',false);
            if($base!==null)return $base;
        }
    }
    // SCRIPT_NAME preserves virtual hosts and installations in subdirectories.
    $base=gv_route_base((string)($_SERVER['SCRIPT_NAME']??''),$admin);
    if($base!==null)return $base;
    return gv_route_base((string)($_SERVER['REQUEST_URI']??''),$admin)??'/';
}
function gv_url(array $q=[]): string {
    if(($q['type']??'')==='movie'){unset($q['season'],$q['episode']);}
    $admin=($q['view']??'')==='admin';
    if($admin)unset($q['view']);
    return gv_base().($admin?'admin/':'index.php').($q?'?'.http_build_query($q,'','&',PHP_QUERY_RFC3986):'');
}
function gv_link(array $q=[]): string { return gv_e(gv_url($q)); }
// Single canonical standalone player route for both direct and embedded playback.
function gv_player_url(string $type,int $id,int $season=1,int $episode=1): string {
    // Android templates and the public route use the conventional order:
    // /tv/{tmdb_id}/{season}/{episode}/
    return gv_base().($type==='tv'?'tv/'.$id.'/'.$season.'/'.$episode.'/':'movie/'.$id.'/');
}
function gv_player_link(string $type,int $id,int $season=1,int $episode=1): string {
    return gv_e(gv_player_url($type,$id,$season,$episode));
}

function gv_scalar(mixed $v, ?int $max=300): string {
    if (!is_string($v) || ($max!==null&&strlen($v)>$max) || !preg_match('//u',$v) || preg_match('/[\x00-\x1f\x7f]/',$v)) return '';
    return trim($v);
}
function gv_text(mixed $v, int $max=300): string {
    if (!is_scalar($v)) return '';
    return trim(substr((string)$v,0,$max));
}
function gv_int(mixed $v,int $min,int $max,int $fallback): int {
    $n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
    return $n===false?$fallback:$n;
}
function gv_https(): bool {
    return (!empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off')||(string)($_SERVER['SERVER_PORT']??'')==='443';
}
function gv_local(): bool { return in_array((string)($_SERVER['REMOTE_ADDR']??''),['127.0.0.1','::1'],true); }
function gv_secure_admin(): void { if(!gv_https()&&!gv_local())throw new GvError('Use HTTPS for administrator setup and sign-in.'); }
function gv_redirect(array $q=[]): never { header('Location: '.gv_url($q),true,303);exit; }
function gv_flash(string $s,bool $error=false): void { $_SESSION['gv_flash']=['text'=>$s,'error'=>$error]; }
function gv_csrf(): string { return gv_e((string)$_SESSION['gv_csrf']); }
function gv_check_csrf(): void {
    if(!is_string($_POST['csrf']??null)||!hash_equals((string)$_SESSION['gv_csrf'],$_POST['csrf']))throw new GvError('Session expired. Reload the page and try again.');
}
function gv_path_absolute(string $path): bool {
    if(PHP_OS_FAMILY==='Windows'){
        $path=str_replace('\\','/',$path);
        return preg_match('~^(?:[A-Za-z]:/|//[^/]+/[^/]+(?:/|$))~',$path)===1;
    }
    return str_starts_with($path,'/');
}
function gv_path_key(string $path): string {
    if(PHP_OS_FAMILY==='Windows')$path=strtolower(str_replace('\\','/',$path));
    return rtrim($path,'/');
}
function gv_path_join(string $dir,string $name): string {
    return rtrim($dir,PHP_OS_FAMILY==='Windows'?"/\\":'/').DIRECTORY_SEPARATOR.$name;
}
function gv_storage(): array {
    static $result=null;
    if($result!==null)return $result;
    $dir=__DIR__;
    $lock=fopen(__FILE__,'rb');
    if(!$lock||!flock($lock,LOCK_EX))throw new GvError('Cannot lock storage initialization.');
    try {
        $files=glob($dir.'/vod-*.sqlite');
        $keys=glob($dir.'/secret-*.key');
        if($files===false||$keys===false)throw new GvError('Cannot enumerate local storage.');
        if(count($files)>1||count($keys)>1)throw new GvError('Multiple local storage files found. Restore one matching pair.');
        if($files||$keys){
            if(count($files)!==1||count($keys)!==1||!preg_match('/^vod-([a-f0-9]{64})\.sqlite$/D',basename($files[0]),$m)||basename($keys[0])!=='secret-'.$m[1].'.key'||is_link($files[0])||is_link($keys[0]))throw new GvError('Local database and key do not match. Restore the original pair.');
            return $result=[$dir,$files[0],$keys[0]];
        }
        if(!is_writable($dir))throw new GvError('The VOD installation folder must be writable.');
        $folder='gamechanger-vod-'.substr(hash('sha256',__FILE__),0,12);
        $root=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
        $webroot=$root;
        if($root)for($cursor=$root;;){
            if(in_array(strtolower(basename($cursor)),['htdocs','public_html','wwwroot'],true))$webroot=$cursor;
            $up=dirname($cursor);if($up===$cursor)break;$cursor=$up;
        }
        $candidates=[$dir];
        $override=getenv('GC_VOD_DATA_DIR');
        if(is_string($override)&&trim($override)!==''&&gv_path_absolute(trim($override)))$candidates[]=trim($override);
        if($root)foreach(array_unique([dirname($root),dirname($webroot)]) as $parent)foreach([$folder,'.'.$folder] as $name)$candidates[]=gv_path_join($parent,$name);
        $previous=[];
        foreach($candidates as $candidate){
            $oldDb=gv_path_join($candidate,'vod.sqlite');$oldKey=gv_path_join($candidate,'secret.key');
            if(!@file_exists($oldDb)&&!@file_exists($oldKey))continue;
            if(is_link($oldDb)||is_link($oldKey)||!is_file($oldDb)||!is_file($oldKey)||!is_readable($oldDb)||!is_readable($oldKey))throw new GvError('Existing storage is incomplete or inaccessible. Restore both original files.');
            $previous[realpath($oldDb)]=realpath($oldKey);
        }
        if(count($previous)>1)throw new GvError('Multiple legacy databases found. Resolve the conflict before migration.');
        $suffix=bin2hex(random_bytes(32));
        $dbPath=$dir.'/vod-'.$suffix.'.sqlite';$keyPath=$dir.'/secret-'.$suffix.'.key';
        $oldUmask=umask(0077);
        try{
            if($previous){
                $oldDb=array_key_first($previous);$oldKey=$previous[$oldDb];
                $keyText=trim((string)file_get_contents($oldKey));
                $decoded=base64_decode($keyText,true);
                if($decoded===false||strlen($decoded)!==32)throw new GvError('Original secret key is invalid.');
                $source=new PDO('sqlite:'.$oldDb,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                $source->exec('PRAGMA busy_timeout=5000');
                $source->exec('VACUUM INTO '.$source->quote($dbPath));
                $source=null;
                if(file_put_contents($keyPath,$keyText."\n",LOCK_EX)===false)throw new GvError('Cannot migrate secret key.');
            }else{
                gv_private_file($keyPath,static fn()=>base64_encode(random_bytes(32)));
                $new=new PDO('sqlite:'.$dbPath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                $new->exec('PRAGMA user_version=0');$new=null;
            }
            @chmod($dbPath,0600);@chmod($keyPath,0600);
        }catch(Throwable $e){@unlink($dbPath);@unlink($keyPath);throw $e;}finally{umask($oldUmask);}
        return $result=[$dir,$dbPath,$keyPath];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function gv_private_file(string $path,callable $generate): string {
    $h=fopen($path,'c+b');if(!$h)throw new GvError('Unable to open private configuration.');
    try{
        if(!flock($h,LOCK_EX))throw new GvError('Unable to lock private configuration.');
        rewind($h);$v=trim((string)stream_get_contents($h,4096));
        if($v===''){
            $v=$generate();
            if(fwrite($h,$v."\n")!==strlen($v)+1||!fflush($h))throw new GvError('Unable to write private configuration.');
        }
        @chmod($path,0600);return $v;
    }finally{flock($h,LOCK_UN);fclose($h);}
}
function gv_db(string $dbPath): PDO {
    $db=new PDO('sqlite:'.$dbPath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    @chmod($dbPath,0600);
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec('PRAGMA foreign_keys=ON');
    $db->exec("CREATE TABLE IF NOT EXISTS source_cache(
        scope TEXT NOT NULL,finger TEXT NOT NULL,token TEXT NOT NULL UNIQUE,session TEXT NOT NULL,aid INTEGER REFERENCES addons(id) ON DELETE CASCADE,
        kind TEXT NOT NULL,body TEXT NOT NULL,created INTEGER NOT NULL,expires INTEGER NOT NULL,priority INTEGER NOT NULL,played INTEGER DEFAULT 0,PRIMARY KEY(scope,finger));
        CREATE INDEX IF NOT EXISTS source_expiry ON source_cache(expires);
        CREATE TABLE IF NOT EXISTS source_stats(aid INTEGER REFERENCES addons(id) ON DELETE CASCADE,kind TEXT NOT NULL,latency INTEGER DEFAULT 0,wins INTEGER DEFAULT 0,misses INTEGER DEFAULT 0,updated INTEGER NOT NULL,PRIMARY KEY(aid,kind))");
    $db->exec('CREATE TABLE IF NOT EXISTS catalog_diagnostics (ref TEXT PRIMARY KEY, created INTEGER NOT NULL, addon_id INTEGER NOT NULL, catalog TEXT NOT NULL, kind TEXT NOT NULL, detail TEXT NOT NULL, location TEXT NOT NULL)');
    $db->exec("CREATE TABLE IF NOT EXISTS customers (
        id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE COLLATE NOCASE,display TEXT NOT NULL,pass TEXT NOT NULL,
        status TEXT NOT NULL,devices INTEGER NOT NULL,adfree INTEGER NOT NULL,download TEXT NOT NULL,cast TEXT NOT NULL,last_login INTEGER DEFAULT 0);
        CREATE TABLE IF NOT EXISTS customer_sessions(sid TEXT PRIMARY KEY,uid INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,seen INTEGER NOT NULL,agent TEXT NOT NULL);
        CREATE INDEX IF NOT EXISTS customer_seen ON customer_sessions(uid,seen);
        CREATE TABLE IF NOT EXISTS customer_items(uid INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,kind TEXT NOT NULL,item TEXT NOT NULL,body TEXT NOT NULL,stamp INTEGER NOT NULL,PRIMARY KEY(uid,kind,item))");
    $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS addons (
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, manifest_enc TEXT NOT NULL,
        types TEXT NOT NULL, hosts TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS vod_export_index (identity TEXT PRIMARY KEY, target TEXT NOT NULL, title TEXT NOT NULL, category TEXT NOT NULL, poster TEXT NOT NULL, addon_id INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $db->exec("CREATE TABLE IF NOT EXISTS vod_sync_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, identity TEXT NOT NULL UNIQUE, addon_id INTEGER NOT NULL, kind TEXT NOT NULL, payload TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, ready_at INTEGER NOT NULL DEFAULT 0, detail TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS vod_sync_jobs_state ON vod_sync_jobs(state,ready_at,id)');
    $db->exec('CREATE TABLE IF NOT EXISTS cache (k TEXT PRIMARY KEY, body TEXT NOT NULL, expires INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS limits (k TEXT PRIMARY KEY, n INTEGER NOT NULL, expires INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS addon_catalog_info (addon_id INTEGER PRIMARY KEY REFERENCES addons(id) ON DELETE CASCADE, body TEXT NOT NULL, updated_at INTEGER NOT NULL)');
    if(!in_array('menu_name',array_column($db->query('PRAGMA table_info(addons)')->fetchAll(),'name'),true)){
        try{$db->exec("ALTER TABLE addons ADD COLUMN menu_name TEXT NOT NULL DEFAULT ''");}catch(PDOException $e){if(!in_array('menu_name',array_column($db->query('PRAGMA table_info(addons)')->fetchAll(),'name'),true))throw $e;}
    }
    return $db;
}
function gv_catalog_diagnostic(PDO $db, Throwable $e, int $addonId, string $catalog): string {
    $ref=bin2hex(random_bytes(6));
    $kind=get_class($e);
    $message=$e->getMessage();
    // Only retain known safe diagnostics; never persist raw provider responses or URLs.
    $detail='Unexpected exception; inspect the indicated source line.';
    if(preg_match('/^Provider (?:returned HTTP [0-9]{3}|connection failed \(cURL [0-9]+\)|timed out after [0-9.]+s while [a-z ]+ \(cURL 28; request limit [0-9]+s\)|did not return valid JSON|response exceeded the size limit)\./',$message,$m))$detail=$m[0];
    elseif($e instanceof PDOException){$detail='SQLSTATE '.preg_replace('/[^A-Za-z0-9]/','',(string)$e->getCode());if(preg_match('/database is locked|no such table|no such column|disk I\/O error|readonly database|database or disk is full/i',$message,$m))$detail.=': '.$m[0];}
    elseif(preg_match('/^(?:Call to undefined function|Call to undefined method|Undefined constant) [A-Za-z0-9_\\\\:]+(?:\(\))?/',$message,$m))$detail=$m[0];
    elseif($e instanceof TypeError && preg_match('/^[A-Za-z0-9_:\\\\]+\(\): Argument #[0-9]+ \(\$[A-Za-z0-9_]+\) must be of type [A-Za-z0-9_|?]+, [A-Za-z0-9_]+ given/',$message,$m))$detail=$m[0];
    elseif(in_array($message,['Unexpected provider response.','Add-on unavailable.','This catalog is not available or its add-on is disabled.','Too many requests. Please try again shortly.'],true))$detail=$message;
    try{$db->prepare('INSERT INTO catalog_diagnostics VALUES(?,?,?,?,?,?,?)')->execute([$ref,time(),$addonId,substr(hash('sha256',$catalog),0,12),$kind,$detail,basename($e->getFile()).':'.$e->getLine()]);$db->exec('DELETE FROM catalog_diagnostics WHERE ref NOT IN (SELECT ref FROM catalog_diagnostics ORDER BY created DESC,rowid DESC LIMIT 100)');}catch(Throwable $ignored){error_log('[GameChanger catalog] SQLite diagnostic write failed');}
    error_log('[GameChanger catalog '.$ref.'] '.$kind.' '.$detail);
    return $ref;
}
function gv_get(PDO $db,string $k,string $default=''): string {
    $s=$db->prepare('SELECT v FROM settings WHERE k=?');$s->execute([$k]);$v=$s->fetchColumn();return $v===false?$default:(string)$v;
}
function gv_set(PDO $db,string $k,string $v): void {
    $db->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k,$v]);
}
function gv_seal(string $s,string $key): string {
    $iv=random_bytes(12);$tag='';
    $cipher=openssl_encrypt($s,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'gc-vod-v1',16);
    if($cipher===false)throw new GvError('Credential encryption failed.');
    return base64_encode($iv.$tag.$cipher);
}
function gv_open(string $s,string $key): string {
    if($s==='')return '';
    $raw=base64_decode($s,true);
    if($raw===false||strlen($raw)<28)throw new GvError('Stored credential could not be read.');
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'gc-vod-v1');
    if($plain===false)throw new GvError('Stored credential could not be decrypted.');
    return $plain;
}
function gv_admin(PDO $db): bool {
    $hash=gv_get($db,'admin_hash');
    $valid=$hash!==''&&isset($_SESSION['gv_auth'],$_SESSION['gv_seen'])
        &&is_string($_SESSION['gv_auth'])&&hash_equals(hash('sha256',$hash),$_SESSION['gv_auth'])
        &&time()-(int)$_SESSION['gv_seen']<7200;
    if($valid)$_SESSION['gv_seen']=time();else unset($_SESSION['gv_auth'],$_SESSION['gv_seen']);
    return $valid;
}
function gv_signin(string $hash): void {
    session_regenerate_id(true);$_SESSION['gv_auth']=hash('sha256',$hash);$_SESSION['gv_seen']=time();$_SESSION['gv_csrf']=bin2hex(random_bytes(32));
}
function gv_rate(PDO $db,string $scope,int $cap,int $period): void {
    $bucket=intdiv(time(),$period);$k=hash('sha256',$scope.'|'.$bucket.'|'.(string)($_SERVER['REMOTE_ADDR']??'unknown'));
    $db->prepare('INSERT INTO limits(k,n,expires) VALUES(?,1,?) ON CONFLICT(k) DO UPDATE SET n=n+1')->execute([$k,($bucket+1)*$period]);
    $s=$db->prepare('SELECT n FROM limits WHERE k=?');$s->execute([$k]);
    if((int)$s->fetchColumn()>$cap)throw new GvError('Too many requests. Please try again shortly.');
    if(random_int(1,100)===1){$db->prepare('DELETE FROM limits WHERE expires<?')->execute([time()]);$db->prepare('DELETE FROM cache WHERE expires<?')->execute([time()]);}
}
function gv_password(mixed $v): string {
    if(!is_string($v)||strlen($v)<12||strlen($v)>72||str_contains($v,"\0"))throw new GvError('Choose an administrator password of 12–72 bytes.');
    return $v;
}
function gv_setup_token(): ?string {
    $env=getenv('GC_VOD_SETUP_TOKEN');
    if(is_string($env)&&$env!==''){
        if(strlen($env)<24)throw new GvError('GC_VOD_SETUP_TOKEN must be at least 24 characters.');
        return $env;
    }
    return null; // Direct first-run setup unless the operator explicitly configures a token.
}

// Network safety: exact HTTPS hostname, public IPv4 only, no proxy or redirect,
// DNS pinning, TLS verification, time and response-size limits.
function gv_host(string $host): bool {
    return strlen($host)<=253&&preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$host)===1;
}
function gv_url_parts(string $url,?int $maxLength=8192): array {
    if(($maxLength!==null&&strlen($url)>$maxLength)||preg_match('/[\x00-\x20\x7f\\\\]/',$url))throw new GvError('Enter a valid HTTPS URL.');
    $p=parse_url($url);$host=strtolower((string)($p['host']??''));
    if(!$p||strtolower((string)($p['scheme']??''))!=='https'||!gv_host($host)||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||(int)($p['port']??443)!==443)throw new GvError('Use an HTTPS hostname on port 443 without embedded credentials or a fragment.');
    return [$p,$host];
}
function gv_public_ips(string $host): array {
    static $memo=[];if(isset($memo[$host]))return $memo[$host];
    $ips=gethostbynamel($host)?:[];
    if(!$ips)throw new GvError('The configured host could not be resolved.');
    $flags=defined('FILTER_FLAG_GLOBAL_RANGE')?FILTER_FLAG_GLOBAL_RANGE:(FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
    foreach($ips as $ip)if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|$flags)||preg_match('/^(?:0\.|100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|198\.(?:18|19)\.|22[4-9]\.|23[0-9]\.|24[0-9]\.|25[0-5]\.)/',$ip))throw new GvError('Local, private and reserved network destinations are not allowed.');
    return $memo[$host]=array_values(array_unique($ips));
}
function gv_public_ip(string $host): string {
    return gv_public_ips($host)[0];
}
// Share the same HTTPS restrictions and bounded response handling for both
// ordinary requests and concurrent searches across configured add-ons.
function gv_http_open(string $url,array $headers,int $timeout,?int $maxUrlLength,mixed $cookieSession=null): array {
    [, $host]=gv_url_parts($url,$maxUrlLength);$ip=gv_public_ip($host);
    $ch=curl_init($url);if(!$ch)throw new GvError('Unable to initialize the HTTP connection.');
    $state=(object)['body'=>'','tooLarge'=>false];$limit=4*1024*1024;
    try{
        $ok=curl_setopt_array($ch,[CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,CURLOPT_RESOLVE=>[$host.':443:'.$ip],
            CURLOPT_CONNECTTIMEOUT=>min(10,$timeout),CURLOPT_TIMEOUT=>$timeout,CURLOPT_NOSIGNAL=>true,
            CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json'],$headers),CURLOPT_USERAGENT=>'GameChanger-VOD-Studio/'.GV_VERSION,
            CURLOPT_ENCODING=>'',CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use($state,$limit){
                if(strlen($state->body)+strlen($chunk)>$limit){$state->tooLarge=true;return 0;}
                $state->body.=$chunk;return strlen($chunk);
            }]);
        if(!$ok)throw new GvError('Unable to configure the HTTPS request.');
        // Match ordinary native HTTP session behavior for a configured add-on.
        // The cookie jar is memory-only and isolated to this provider lookup.
        if($cookieSession!==null&&!curl_setopt_array($ch,[CURLOPT_COOKIEFILE=>'',CURLOPT_SHARE=>$cookieSession]))
            throw new GvError('Unable to initialize the add-on HTTP session.');
        return [$ch,$state];
    }catch(Throwable $e){curl_close($ch);throw $e;}
}
// Never print provider URLs, tokens or arbitrary response objects. Extract only
// short human-readable error fields for the authenticated watch diagnostics.
function gv_provider_error_text(string $message,string $requestUrl): string {
    if($message===''||strlen($message)>8192)return '';
    $message=html_entity_decode(strip_tags($message),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $path=(string)(parse_url($requestUrl,PHP_URL_PATH)??'');
    $prefix=preg_replace('~/(?:stream/[^/]+/[^/]+\.json|manifest\.json)$~D','',$path)??'';
    $secrets=[$requestUrl,rawurldecode($requestUrl),$prefix,rawurldecode($prefix)];
    foreach(explode('/',trim($prefix,'/')) as $part){
        if(strlen($part)>=4){$secrets[]=$part;$secrets[]=rawurldecode($part);$secrets[]=rawurlencode(rawurldecode($part));}
    }
    $secrets=array_values(array_unique(array_filter($secrets,static fn($v)=>is_string($v)&&strlen($v)>=4)));
    usort($secrets,static fn($a,$b)=>strlen($b)<=>strlen($a));
    $message=str_replace($secrets,'[redacted]',$message);
    $patterns=[
        '~(?:https?|stremio)://[^\s<>"\']+~i',
        '~\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b~i',
        '~\bBearer\s+[^\s,;]+~i',
        '~\b(?:authorization|cookie|password|passwd|secret|token|api[_ -]?key|access[_ -]?key|credentials?|session(?:[_ -]?id)?|config(?:uration)?)\s*["\']?\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)~i',
        '~(?<![A-Za-z0-9])[A-Za-z0-9_+/=.%\~-]{30,}(?![A-Za-z0-9])~',
        '~[\x00-\x1f\x7f]+~'
    ];
    $message=preg_replace($patterns,['[URL redacted]','[email redacted]','[authorization redacted]','[credential redacted]','[value redacted]',' '],$message)??'';
    $message=preg_replace('/\s+/u',' ',trim($message))??'';
    return gv_text($message,320);
}
function gv_provider_error_summary(string $body,string $contentType,string $requestUrl): string {
    $size=strlen($body);
    $mime=strtolower(trim(explode(';',$contentType,2)[0]));
    if(!preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~D',$mime))$mime='unknown content type';
    $format=$mime.'; '.$size.' bytes';
    if($size===0)return $format.'; empty response.';
    $messages=[];$decoded=json_decode($body,true,16);
    if(json_last_error()===JSON_ERROR_NONE){
        if(is_string($decoded))$messages[]=$decoded;
        elseif(is_array($decoded)){
            if(isset($decoded['streams'])&&is_array($decoded['streams']))$messages[]='JSON streams array contains '.count($decoded['streams']).' entries.';
            $nodes=[$decoded];
            foreach(['error','errors','details','data'] as $key)if(is_array($decoded[$key]??null)){
                $nodes[]=$decoded[$key];
                foreach(array_slice($decoded[$key],0,5) as $value)if(is_array($value))$nodes[]=$value;
            }
            foreach($nodes as $node){
                foreach(['message','error','error_description','detail','description','reason','title','code','error_code'] as $key){
                    if(isset($node[$key])&&is_scalar($node[$key]))$messages[]=(string)$node[$key];
                }
            }
        }
    }elseif($size<=2048&&($mime==='text/plain'||$mime==='unknown content type')&&!str_contains($body,'<')){
        $messages[]=$body;
    }elseif($mime==='text/html'&&preg_match('~<title[^>]*>(.*?)</title>~is',$body,$match)){
        $messages[]=$match[1];
    }
    $safe=[];
    foreach($messages as $message){
        $message=gv_provider_error_text($message,$requestUrl);
        if($message!=='')$safe[$message]=true;
        if(count($safe)>=3)break;
    }
    return $format.($safe?'; provider message: '.implode(' | ',array_keys($safe)):'; no readable error message.');
}
function gv_http_result($ch,object $state,int $errno,int $timeout,bool $diagnose=false): array {
    $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if($state->tooLarge)throw new GvError('Provider response exceeded the size limit.');
    if($errno!==0){
        if($errno===28){
            $elapsed=number_format((float)curl_getinfo($ch,CURLINFO_TOTAL_TIME),1,'.','');
            $connected=(float)curl_getinfo($ch,CURLINFO_CONNECT_TIME)>0;
            $tlsReady=defined('CURLINFO_APPCONNECT_TIME')?(float)curl_getinfo($ch,CURLINFO_APPCONNECT_TIME)>0:$connected;
            $started=(float)curl_getinfo($ch,CURLINFO_STARTTRANSFER_TIME)>0;
            $phase=$started?'reading the provider response':($tlsReady?'waiting for the provider response':($connected?'establishing TLS':'connecting to the provider'));
            throw new GvError('Provider timed out after '.$elapsed.'s while '.$phase.' (cURL 28; request limit '.$timeout.'s).');
        }
        throw new GvError('Provider connection failed (cURL '.$errno.').');
    }
    if($code<200||$code>=300){
        $message='Provider returned HTTP '.$code.'.';
        if($diagnose){
            $details=gv_provider_error_summary($state->body,(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE),(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL));
            $message.=' '.$details;
        }else $message.=' Check its authorization and configuration.';
        throw new GvError($message);
    }
    $body=$state->body;
    if(str_starts_with($body,"\xEF\xBB\xBF"))$body=substr($body,3);
    try{$data=json_decode($body,true,48,JSON_THROW_ON_ERROR);}catch(JsonException $e){
        $message='Provider did not return valid JSON.';
        if($diagnose){
            $mime=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
            $kind=trim($body)===''?'empty':(preg_match('~^\s*<(?:!doctype|html|head|body)~i',$body)?'HTML':(str_starts_with($body,"\x1f\x8b")?'gzip bytes':'non-JSON'));
            $message.=' HTTP '.$code.'; '.$kind.' response; JSON error: '.$e->getMessage().'. '.gv_provider_error_summary($body,$mime,(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL));
        }
        throw new GvError($message);
    }
    if(!is_array($data))throw new GvError('Unexpected provider response.');
    return $data;
}
function gv_http_json(string $url,array $headers=[],int $timeout=8,?int $maxUrlLength=8192): array {
    [$ch,$state]=gv_http_open($url,$headers,$timeout,$maxUrlLength);
    try{
        $result=curl_exec($ch);
        $errno=$result===false?((int)curl_errno($ch)?:1):0;
        return gv_http_result($ch,$state,$errno,$timeout);
    }finally{curl_close($ch);}
}
// Each enabled, type-compatible manifest receives its own concurrent stream
// request. A timeout or HTTP error from one provider never blocks the others.
function gv_stream_batch(array $requests,int $timeout=GV_STREAM_TIMEOUT,bool $diagnose=false,array $sessions=[],?SplQueue $jobs=null,?callable $stop=null): Generator {
    if(!$requests&&!$jobs)return;
    $browserJobs=$jobs!==null&&$stop!==null;
    $parallel=$browserJobs?($GLOBALS['speed']['parallel']??8):GV_ADDON_BATCH_SIZE;
    if(!empty($GLOBALS['warming']))$parallel=min(4,$parallel);
    $mh=curl_multi_init();$active=[];$running=0;
    try{
        $queue=$jobs??new SplQueue();
        foreach($requests as $index=>$url)$queue->enqueue([$index,$url,$timeout]);
        $deadline=microtime(true)+GV_STREAM_BUDGET;
        while((!$queue->isEmpty()||$active)&&microtime(true)<$deadline&&(!$stop||!$stop())){
            while(!$queue->isEmpty()&&(!$jobs||count($active)<$parallel)&&(!$stop||!$stop())){
                [$index,$url,$limit]=$queue->dequeue();
                try{
                    if($browserJobs){$maxWait=$GLOBALS['speed']['timeout']??GV_STREAM_TIMEOUT;$limit=$limit===GV_STREAM_TIMEOUT?$maxWait:min($limit,$maxWait);}
                    if(!empty($GLOBALS['warming']))$limit=min($limit,7);
                    [$ch,$state]=gv_http_open($url,[],$limit,null,$sessions[$index]??null);
                    if(curl_multi_add_handle($mh,$ch)!==CURLM_OK){curl_close($ch);throw new GvError('Unable to queue provider request.');}
                    $active[spl_object_id($ch)]=[$index,$ch,$state,$limit];
                    // Let earlier connections progress while PHP resolves the next host.
                    if($browserJobs)curl_multi_exec($mh,$running);
                    // Give later providers their own request window.
                    if($jobs&&!$browserJobs)$deadline=microtime(true)+GV_STREAM_BUDGET;
                }catch(Throwable $e){yield [$index,null,$e instanceof GvError?$e->getMessage():'Unable to initialize provider request.'];}
            }
            if(!$active)break;
            do{$status=curl_multi_exec($mh,$running);}while($status===CURLM_CALL_MULTI_PERFORM);
            if($status!==CURLM_OK)break;
            while($message=curl_multi_info_read($mh)){
                if(($message['msg']??null)!==CURLMSG_DONE)continue;
                $ch=$message['handle'];$key=spl_object_id($ch);
                if(!isset($active[$key]))continue;
                [$index,,$state,$limit]=$active[$key];$data=null;$error=null;
                try{$data=gv_http_result($ch,$state,(int)$message['result'],$limit,$diagnose);}
                catch(Throwable $e){$error=$e instanceof GvError?$e->getMessage():'Provider response unavailable.';}
                $cookieCount=0;
                if(isset($sessions[$index])&&defined('CURLINFO_COOKIELIST')){
                    $cookies=curl_getinfo($ch,CURLINFO_COOKIELIST);
                    if(is_array($cookies))$cookieCount=count($cookies);
                    unset($cookies);
                }
                $elapsed=(int)round(1000*curl_getinfo($ch,CURLINFO_TOTAL_TIME));
                curl_multi_remove_handle($mh,$ch);curl_close($ch);unset($active[$key]);
                yield [$index,$data,$error,$cookieCount,$elapsed];
                unset($data,$state);
            }
            if(!$queue->isEmpty()&&count($active)<$parallel)continue;
            if(!$active||!$running)break;
            if(curl_multi_select($mh,0.5)===-1)usleep(10000);
        }
        if(!$stop||!$stop())foreach($active as [$index,$ch,$state])yield [$index,null,'Provider search did not complete within the request time limit.'];
    }finally{
        foreach($active as [$index,$ch,$state]){curl_multi_remove_handle($mh,$ch);curl_close($ch);}
        curl_multi_close($mh);
    }
}
function gv_tmdb_auth(string $credential,array &$query): array {
    if(preg_match('/^[a-f0-9]{32}$/iD',$credential)){$query['api_key']=$credential;return [];}
    if(!preg_match('#^[A-Za-z0-9._+/=~\-]{20,2048}$#D',$credential))throw new GvError('Enter a valid TMDB API key or Read Access Token.');
    return ['Authorization: Bearer '.$credential];
}
function gv_tmdb(PDO $db,string $key,string $path,array $params=[],int $ttl=1200,bool $cacheOnly=false): array {
    $credential=gv_open(gv_get($db,'tmdb_key'),$key);
    if($credential==='')throw new GvError('Configure your TMDB API credential in Admin first.');
    $params=['language'=>gv_get($db,'language','en-US')]+$params;
    $paramsKey=$params;$cache=hash('sha256',$path.'?'.http_build_query($paramsKey).'|'.hash('sha256',$credential));
    $s=$db->prepare('SELECT body FROM cache WHERE k=? AND expires>?');$s->execute([$cache,time()]);$body=$s->fetchColumn();
    if($body!==false){$v=json_decode((string)$body,true);if(is_array($v)){if(!$cacheOnly)gv_index_tmdb_safe($db,$path,$v);return $v;}}
    if($cacheOnly)return [];
    $headers=gv_tmdb_auth($credential,$params);
    $data=gv_http_json(GV_TMDB.$path.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),$headers,8);
    $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    $db->prepare('INSERT INTO cache(k,body,expires) VALUES(?,?,?) ON CONFLICT(k) DO UPDATE SET body=excluded.body,expires=excluded.expires')->execute([$cache,$json,time()+$ttl]);
    gv_index_tmdb_safe($db,$path,$data);
    return $data;
}
function gv_image(mixed $path,string $size='w500'): string {
    return is_string($path)&&preg_match('~^/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$~iD',$path)?GV_IMAGE.$size.$path:'';
}
function gv_title(array $item): string { return gv_text($item['title']??$item['name']??'Untitled',220); }
function gv_year(array $item): string { return substr(gv_text($item['release_date']??$item['first_air_date']??'',20),0,4); }
function gv_imdb(PDO $db,string $key,string $type,int $id,array $details): string {
    $raw=(string)($details['imdb_id']??$details['external_ids']['imdb_id']??'');
    if(!preg_match('/^tt[0-9]{5,15}$/D',$raw)){
        $ext=gv_tmdb($db,$key,'/'.$type.'/'.$id.'/external_ids',[],86400);
        $raw=(string)($ext['imdb_id']??'');
    }
    return preg_match('/^tt[0-9]{5,15}$/D',$raw)?$raw:'';
}
function gv_manifest_url(string $url): string {
    [$p]=gv_url_parts($url,null);
    if(isset($p['query'])||!str_ends_with((string)($p['path']??''),'/manifest.json'))throw new GvError('Use the full configured add-on HTTPS URL ending in /manifest.json, without a query string.');
    return $url;
}
// Only native provider types use this classification. TMDB tv remains episodic.
function gv_live_type(string $type): bool {
    return in_array(strtolower($type),['tv','live','livetv','live_tv','live-tv'],true);
}
function gv_manifest_types(array $m): array {
    $types=is_array($m['types']??null)?$m['types']:[];
    foreach(is_array($m['resources']??null)?$m['resources']:[] as $resource){
        if(is_array($resource)&&($resource['name']??'')==='stream'&&is_array($resource['types']??null))$types=array_merge($types,$resource['types']);
    }
    $out=[];
    foreach($types as $t)if(is_string($t)){
        if($t==='movie')$out['movie']=true;
        elseif($t==='anime'||gv_live_type($t))$out[$t]=true;
        elseif($t==='series')$out['series']=true;
    }
    // Incomplete declarations, custom ID prefixes and omitted type lists must
    // not prevent an authorized add-on from being saved or queried.
    return $out?array_keys($out):['movie','series'];
}
function gv_bulk_addons(PDO $db,array $post): string {
    $op=$post['bulk_op']??'';
    if(!in_array($op,['enable','disable','delete','delete_all'],true))throw new GvError('Choose a bulk action.');
    $remove=in_array($op,['delete','delete_all'],true);
    if($remove&&($post['bulk_confirm']??'')!=='1')throw new GvError('Confirm deletion first.');
    $ids=json_decode(gv_scalar($post['bulk_ids']??'',1000000),true,4);
    if(!is_array($ids)||!$ids||!array_is_list($ids))throw new GvError('Select at least one add-on.');
    foreach($ids as $id)if(!is_int($id)||$id<1)throw new GvError('Invalid selection.');
    $ids=array_unique($ids,SORT_NUMERIC);sort($ids,SORT_NUMERIC);
    $db->beginTransaction();
    try{
        $saved=array_map('intval',$db->query('SELECT id FROM addons ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        if(array_diff($ids,$saved)||($op==='delete_all'&&$ids!==$saved))
            throw new GvError('The saved list changed. Review your selection and try again.');
        foreach(array_chunk($ids,400) as $batch){
            $marks=implode(',',array_fill(0,count($batch),'?'));
            $sql=$remove?'DELETE FROM addons':'UPDATE addons SET enabled='.($op==='enable'?'1':'0');
            $db->prepare($sql.' WHERE id IN ('.$marks.')')->execute($batch);
        }
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    return count($ids).(count($ids)===1?' add-on ':' add-ons ').($remove?'deleted.':($op==='enable'?'enabled.':'disabled.'));
}
function gv_addons(PDO $db): array { return $db->query('SELECT * FROM addons ORDER BY sort_order,id')->fetchAll(); }
// Catalog descriptors are stored separately from credentials, so existing
// installations can discover catalogs without replacing the add-on records.
// Record stream-prefix information separately from the optional catalog resources.
function gv_manifest_stream_ids(array $manifest): array {
    $out=['movie'=>[],'series'=>[]];$declared=['movie'=>false,'series'=>false];
    $global=is_array($manifest['idPrefixes']??null)?$manifest['idPrefixes']:[];
    $global=array_values(array_unique(array_filter($global,static fn($p)=>is_string($p)&&$p!==''&&strlen($p)<=128)));
    foreach(is_array($manifest['resources']??null)?$manifest['resources']:[] as $entry){
        if($entry!=='stream'&&(!is_array($entry)||($entry['name']??'')!=='stream'))continue;
        $types=is_array($entry)&&is_array($entry['types']??null)?$entry['types']:($manifest['types']??[]);
        if(!is_array($types))$types=[];
        $prefixes=is_array($entry)&&array_key_exists('idPrefixes',$entry)&&is_array($entry['idPrefixes'])?$entry['idPrefixes']:$global;
        $prefixes=array_values(array_unique(array_filter($prefixes,static fn($p)=>is_string($p)&&$p!==''&&strlen($p)<=128)));
        foreach(array_unique(array_merge(['movie','series'],array_filter($types,static fn($t)=>is_string($t)&&($t==="anime"||gv_live_type($t))))) as $type){
            $out[$type]??=[];
            if($types&&!in_array($type,$types,true))continue;
            $declared[$type]=true;
            // The protocol treats an omitted/empty idPrefixes list as
            // unrestricted, not as an implicit IMDb-only declaration.
            $out[$type]=array_values(array_unique(array_merge($out[$type],$prefixes?:['*'])));
        }
    }
    $supported=gv_manifest_types($manifest);
    if((array_filter($supported,'gv_live_type')||in_array('anime',$supported,true))){
        foreach(['movie','series'] as $vod)if(!in_array($vod,$supported,true))$declared[$vod]=true;
    }
    // Declarations are advisory when incomplete. A wildcard lets the resolver
    // try the available canonical IDs and remember which one actually works.
    foreach(['movie','series'] as $type)if(!$declared[$type]){
        $out[$type]=$global?:['*'];
    }
    return $out;
}
function gv_deeplink_ids(array $prefixes,string $imdb,int $tmdb): array {
    $ids=[];
    $variants=['tmdb'=>'tmdb:'.$tmdb,'tmdb_'=>'tmdb_'.$tmdb];
    foreach($prefixes as $prefix){
        if(!is_string($prefix)||$prefix==='')continue;
        if($imdb!==''&&($prefix==='*'||str_starts_with($imdb,$prefix)))$ids['imdb']=$imdb;
        if($tmdb>0)foreach($variants as $kind=>$value){
            if($prefix==='*'||str_starts_with($value,$prefix))$ids[$kind]=$value;
        }
    }
    return array_intersect_key(['imdb'=>$imdb]+$variants,$ids);
}
function gv_manifest_catalog_info(array $manifest): array {
    $catalogs=[];$seen=[];
    foreach(is_array($manifest['catalogs']??null)?$manifest['catalogs']:[] as $item){
        if(!is_array($item)||!is_string($item['type']??null)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$item['type']))continue;
        $id=gv_scalar($item['id']??'',512);if($id===''||$id==='.'||$id==='..')continue;
        $key=substr(hash('sha256',$item['type']."\0".$id),0,32);if(isset($seen[$key]))continue;$seen[$key]=true;
        $extras=[];
        foreach(is_array($item['extra']??null)?$item['extra']:[] as $extra){
            if(!is_array($extra))continue;
            $name=gv_scalar($extra['name']??'',48);if(!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,47}$/D',$name))continue;
            $opts=[];
            foreach(is_array($extra['options']??null)?$extra['options']:[] as $opt){
                $value=gv_scalar($opt,250);if($value!=='')$opts[$value]=true;if(count($opts)>=250)break;
            }
            $extras[$name]=['name'=>$name,'required'=>!empty($extra['isRequired']),'options'=>array_map('strval',array_keys($opts))];
        }
        foreach(is_array($item['extraSupported']??null)?$item['extraSupported']:[] as $name){
            if(is_string($name)&&preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,47}$/D',$name)&&!isset($extras[$name]))$extras[$name]=['name'=>$name,'required'=>false,'options'=>[]];
        }
        foreach(is_array($item['extraRequired']??null)?$item['extraRequired']:[] as $name){
            if(is_string($name)&&preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,47}$/D',$name)){
                if(!isset($extras[$name]))$extras[$name]=['name'=>$name,'required'=>true,'options'=>[]];
                else $extras[$name]['required']=true;
            }
        }
        $catalogs[]=['key'=>$key,'id'=>$id,'type'=>$item['type'],'name'=>gv_text($item['name']??$id,180)?:$id,'extras'=>array_values($extras)];
        if(count($catalogs)>=1000)break;
    }
    $subs=[];$hasStream=false;$streamTypes=[];
    foreach(is_array($manifest['resources']??null)?$manifest['resources']:[] as $resource){
        $name=is_array($resource)?($resource['name']??''):$resource;
        if($name==='stream'){
            $hasStream=true;
            $declared=$resource['types']??$manifest['types']??[];
            foreach(is_array($declared)&&$declared?$declared:['*'] as $t)if(is_string($t))$streamTypes[$t]=true;
        }
        if($name!=='subtitles')continue;
        $types=$resource['types']??gv_manifest_types($manifest);
        $prefix=$resource['idPrefixes']??$manifest['idPrefixes']??[];
        foreach((array)$types as $type)if(is_string($type))$subs[$type]=array_merge($subs[$type]??[],array_filter((array)$prefix,'is_string')?:['*']);
    }
    return ['streamTypes'=>array_keys($streamTypes),'subtitleIds'=>$subs,'hasStream'=>$hasStream,'catalogs'=>$catalogs,'mediaTypes'=>gv_manifest_types($manifest),'hasMeta'=>in_array('meta',array_map(static fn($r)=>is_array($r)?($r['name']??''):$r,is_array($manifest['resources']??null)?$manifest['resources']:[]),true),'streamIds'=>gv_manifest_stream_ids($manifest),'configurable'=>!empty($manifest['behaviorHints']['configurable']),'configurationRequired'=>!empty($manifest['behaviorHints']['configurationRequired']),'error'=>''];
}
function gv_store_catalog_info(PDO $db,int $id,array $info): void {
    $db->prepare('INSERT INTO addon_catalog_info(addon_id,body,updated_at) VALUES(?,?,?) ON CONFLICT(addon_id) DO UPDATE SET body=excluded.body,updated_at=excluded.updated_at')->execute([$id,json_encode($info,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),time()]);
}
function gv_catalog_groups(PDO $db,string $key,bool $refresh=false): array {
    $rows=$db->query('SELECT a.id,a.name,a.menu_name,a.manifest_enc,a.sort_order,m.body AS catalog_body,m.updated_at AS catalog_updated FROM addons a LEFT JOIN addon_catalog_info m ON m.addon_id=a.id WHERE a.enabled=1 ORDER BY a.sort_order,a.id')->fetchAll();
    $groups=[];$requests=[];
    foreach($rows as $row){
        $id=(int)$row['id'];
        $info=is_string($row['catalog_body'])?json_decode($row['catalog_body'],true):null;
        if(!is_array($info))$info=['catalogs'=>[],'configurationRequired'=>false,'error'=>''];
        $groups[$id]=['addon'=>$row,'info'=>$info];
        $ttl=!empty($info['error'])?300:21600;
        if(!$refresh||((isset($info['subtitleIds'])||!empty($info['error']))&&(int)$row['catalog_updated']>time()-$ttl))continue;
        try{$requests[$id]=gv_manifest_url(gv_open($row['manifest_enc'],$key));}
        catch(Throwable $e){$info['error']=$e instanceof GvError?$e->getMessage():'Manifest unavailable.';$groups[$id]['info']=$info;gv_store_catalog_info($db,$id,$info);}
    }
    foreach(gv_stream_batch($requests) as [$id,$manifest,$error]){
        if($error!==null){$info=$groups[$id]['info'];$info['error']=$error;}
        else $info=gv_manifest_catalog_info($manifest);
        $groups[$id]['info']=$info;gv_store_catalog_info($db,(int)$id,$info);
    }
    return $groups;
}
function gv_catalog_selected(array $groups,int $addonId,string $catalogKey): ?array {
    if(!isset($groups[$addonId]))return null;
    foreach($groups[$addonId]['info']['catalogs']??[] as $catalog)
        if(is_array($catalog)&&($catalog['key']??'')===$catalogKey)return [$groups[$addonId]['addon'],$catalog];
    return null;
}
function gv_catalog_extras(array $descriptor,array $input,int $skip): array {
    $values=[];$missing=false;$canSkip=false;
    foreach($descriptor['extras']??[] as $extra){
        $name=$extra['name'];
        if($name==='skip'){$canSkip=true;if($skip>0||$extra['required'])$values['skip']=(string)$skip;continue;}
        $value=gv_scalar($input[$name]??'',250);
        if($value!==''&&$extra['options']&&!in_array($value,$extra['options'],true))$value='';
        if($value!=='')$values[$name]=$value;
        elseif($extra['required'])$missing=true;
    }
    return [$values,$missing,$canSkip];
}
function gv_catalog_meta_ids(array $meta,string $type): array {
    $tmdb=0;$imdb='';
    foreach([$meta['tmdb_id']??null,$meta['tmdbId']??null] as $v){
        if(is_scalar($v)&&preg_match('/^[1-9][0-9]{0,9}$/D',(string)$v)&&(float)$v<=2147483647){$tmdb=(int)$v;break;}
    }
    foreach([$meta['imdb_id']??null,$meta['imdbId']??null,$meta['imdb']??null,$meta['id']??null] as $v){
        if(is_string($v)&&preg_match('/^tt[0-9]{5,15}$/D',$v)){$imdb=$v;break;}
    }
    $id=is_string($meta['id']??null)?$meta['id']:'';
    if(!$tmdb&&preg_match('/^tmdb[:_](?:(movie|series|tv):)?([1-9][0-9]{0,9})$/D',$id,$m)){
        $declared=$m[1]??'';
        if(($declared===''||($type==='tv'&&in_array($declared,['series','tv'],true))||($type==='movie'&&$declared==='movie'))&&(float)$m[2]<=2147483647)$tmdb=(int)$m[2];
    }
    return [$tmdb,$imdb];
}
function gv_collection_card(string $id): bool {
    return str_starts_with($id,'top-streaming-random:')||str_starts_with($id,'ranker-annual:');
}
function gv_catalog_only(array $info): bool {
    return ($info['hasStream']??null)===false&&(!empty($info['catalogs'])||!empty($info['hasMeta']));
}
function gv_catalog_profile(PDO $db,int $aid): array {
    $q=$db->prepare('SELECT m.body FROM addon_catalog_info m JOIN addons a ON a.id=m.addon_id WHERE a.id=? AND a.enabled=1');
    $q->execute([$aid]);$profile=json_decode((string)$q->fetchColumn(),true);
    return is_array($profile)?$profile:[];
}
// Match only an exact external ID in the requested media type.
function gv_catalog_identity(PDO $db,string $key,string $kind,string $id,array $meta=[]): array {
    $type=$kind==='series'?'tv':'movie';
    [$tmdb,$imdb]=gv_catalog_meta_ids(['id'=>$id]+$meta,$type);
    if(!$tmdb&&$imdb!=='')try{
        $found=gv_tmdb($db,$key,'/find/'.$imdb,['external_source'=>'imdb_id'],86400);
        $matches=$found[$type.'_results']??[];
        if(is_array($matches)&&count($matches)===1&&empty($matches[0]['adult']))$tmdb=gv_int($matches[0]['id']??0,1,2147483647,0);
    }catch(Throwable $ignored){}
    return [$type,$tmdb,$imdb];
}
function gv_catalog_poster(mixed $url): string {
    if(!is_string($url)||$url==='')return '';
    if(str_starts_with($url,'/'))return gv_image($url);
    try{[, $host]=gv_url_parts($url);gv_public_ip($host);return $url;}catch(Throwable $e){return '';}
}
function gv_catalog_items(PDO $db,string $key,array $addon,array $descriptor,array $extra,bool $cacheOnly=false): array {
    $manifest=gv_manifest_url(gv_open($addon['manifest_enc'],$key));
    $base=substr($manifest,0,-strlen('/manifest.json'));
    $suffix=$extra?'/'.http_build_query($extra,'','&',PHP_QUERY_RFC3986):'';
    $url=$base.'/catalog/'.rawurlencode($descriptor['type']).'/'.rawurlencode($descriptor['id']).$suffix.'.json';
    $live=gv_live_type($descriptor['type']);
    $rotation=str_starts_with($descriptor['id'],'top-streaming-random')?'daily-'.gmdate('Ymd').'|':'';
    $cacheKey=hash('sha256',$rotation.($live?'live-catalog-v1|':'stremio-catalog-v3|').$addon['id'].'|'.$url);
    if($cacheOnly){
        $st=$db->prepare('SELECT body FROM cache WHERE k=?'.($live?' AND expires>?':''));$st->execute($live?[$cacheKey,time()]:[$cacheKey]);$raw=$st->fetchColumn();$st->closeCursor();
        $cached=is_string($raw)?json_decode($raw,true):null;
        return is_array($cached)?$cached:['tiles'=>[],'count'=>0];
    }
    $st=$db->prepare('SELECT body FROM cache WHERE k=? AND expires>?');$st->execute([$cacheKey,time()]);
    $raw=$st->fetchColumn();
    if(is_string($raw)){$cached=json_decode($raw,true);if(is_array($cached)){foreach($cached['tiles']??[] as $tile)gv_index_native($db,(int)$addon['id'],$descriptor['type'],$tile['id'],[],$tile['title'],$addon['name'].' - '.$descriptor['name'],$tile['poster']);return $cached;}}
    try{$data=gv_http_json($url,[],30,null);}catch(Throwable $e){$st=$db->prepare('SELECT body FROM cache WHERE k=?');$st->execute([$cacheKey]);$old=json_decode((string)$st->fetchColumn(),true);if(!$live&&is_array($old))return $old;throw $e;} $metas=is_array($data['metas']??null)?$data['metas']:[];
    $tiles=[];$seen=[];$type=$descriptor['type']==='series'?'tv':$descriptor['type'];
    foreach(array_slice($metas,0,150) as $item){
        if(!is_array($item)||!empty($item['adult'])||!empty($item['isAdult']))continue;
        if(is_string($item['type']??null)&&$item['type']!==$descriptor['type']&&!($descriptor['type']==='series'&&$item['type']==='tv'))continue;
        $id=gv_scalar($item['id']??'',512);if($id===''||isset($seen[$id]))continue;$seen[$id]=true;
        [$tmdb,$imdb]=!$live&&!gv_anime_id($id)&&in_array($type,['movie','tv'],true)?gv_catalog_meta_ids($item,$type):[0,''];
        $catalogMetaKey=hash('sha256',($live?'live-item-v1|':'native-catalog-meta-v1|').$addon['id'].'|'.$manifest.'|'.$descriptor['type'].'|'.$id);
        $db->prepare('INSERT INTO cache(k,body,expires) VALUES(?,?,?) ON CONFLICT(k) DO UPDATE SET body=excluded.body,expires=excluded.expires')->execute([$catalogMetaKey,json_encode($item,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),time()+($live?90:86400)]);
        $tiles[]=['id'=>$id,'tmdb'=>$tmdb,'imdb'=>$imdb,'type'=>$type,'native_type'=>$descriptor['type'],'title'=>gv_text($item['name']??$item['title']??'Untitled',220),'year'=>gv_text($item['releaseInfo']??$item['year']??'',24),'poster'=>gv_catalog_poster($item['poster']??($live?($item['logo']??$item['background']??''):''))];
    }
    $result=['tiles'=>$tiles,'count'=>count($metas)];
    $db->prepare('INSERT INTO cache(k,body,expires) VALUES(?,?,?) ON CONFLICT(k) DO UPDATE SET body=excluded.body,expires=excluded.expires')->execute([$cacheKey,json_encode($result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),time()+($live?60:600)]);
    foreach($tiles as $tile)gv_index_native($db,(int)$addon['id'],$descriptor['type'],$tile['id'],[],$tile['title'],$addon['name'].' - '.$descriptor['name'],$tile['poster']);
    return $result;
}
function gv_prefix_match(array $prefixes,string $id,bool $wild=true): bool {
    foreach($prefixes as $prefix)if($prefix==='*'?$wild:($prefix!==''&&str_starts_with($id,$prefix)))return true;
    return false;
}
function gv_anime_id(string $id): bool {return (bool)preg_match('/^(kitsu|aniways|kisskh)[:_-].+/iD',$id);}
function gv_extra_anime(array $info,string $type,string $id): bool {
    return in_array($type,['anime','series'],true)&&gv_anime_id($id)&&empty($info['catalogs'])&&!empty($info['hasStream'])
        &&in_array($type,$info['mediaTypes']??[],true)&&gv_prefix_match($info['streamIds'][$type]??[],$id,false);
}
function gv_native_meta(PDO $db,string $key,int $addonId,string $type,string $metaId,bool $cacheOnly=false,bool $alternate=true): array {
    $st=$db->prepare('SELECT * FROM addons WHERE id=? AND enabled=1');$st->execute([$addonId]);$addon=$st->fetch();
    if(!$addon)throw new GvError('This add-on is no longer enabled.');
    $manifest=gv_manifest_url(gv_open($addon['manifest_enc'],$key));
    $base=substr($manifest,0,-strlen('/manifest.json'));
    $live=gv_live_type($type);$meta=[];$cacheKey=hash('sha256',($live?'live-meta-v1|':'native-meta-v1|').$addonId.'|'.$manifest.'|'.$type.'|'.$metaId);
    $q=$db->prepare('SELECT body FROM cache WHERE k=? AND expires>?');$q->execute([$cacheKey,time()]);$raw=$q->fetchColumn();$q->closeCursor();
    if(is_string($raw)){$cached=json_decode($raw,true);if(is_array($cached)&&$cached)$meta=$cached;}
    $profile=$db->prepare('SELECT body FROM addon_catalog_info WHERE addon_id=?');$profile->execute([$addonId]);$info=json_decode((string)$profile->fetchColumn(),true);$profile->closeCursor();
    if(!$meta&&!$cacheOnly&&($info['hasMeta']??true))try{
        $response=gv_http_json($base.'/meta/'.rawurlencode($type).'/'.(gv_anime_id($metaId)?str_replace('%3A',':',rawurlencode($metaId)):rawurlencode($metaId)).'.json',[],20,null);$meta=is_array($response['meta']??null)?$response['meta']:[];
        if(gv_anime_id($metaId)&&isset($meta['id'])&&$meta['id']!==$metaId)$meta=[];
        if($meta){try{$db->prepare('INSERT INTO cache(k,body,expires) VALUES(?,?,?) ON CONFLICT(k) DO UPDATE SET body=excluded.body,expires=excluded.expires')->execute([$cacheKey,json_encode($meta,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),time()+($live?60:300)]);}catch(Throwable $ignored){}}
    }catch(Throwable $e){}
    $catalogMetaKey=hash('sha256',($live?'live-item-v1|':'native-catalog-meta-v1|').$addonId.'|'.$manifest.'|'.$type.'|'.$metaId);
    $q=$db->prepare('SELECT body FROM cache WHERE k=? AND expires>?');$q->execute([$catalogMetaKey,time()]);$catalogMeta=json_decode((string)$q->fetchColumn(),true);$q->closeCursor();
    if(is_array($catalogMeta))$meta=$meta+$catalogMeta;
    if($alternate&&gv_anime_id($metaId)&&(!$meta||(empty($meta['videos'])&&empty($info['hasMeta'])))){
        foreach(gv_catalog_groups($db,$key,false) as $other=>$group){
            if($other===$addonId||empty($group['info']['hasMeta'])||!gv_extra_anime($group['info'],$type,$metaId))continue;
            try{$meta=gv_native_meta($db,$key,$other,$type,$metaId,$cacheOnly,false)+$meta;}catch(Throwable $ignored){}
            break;
        }
    }
    // Exact canonical identity only; never infer a title from its name.
    if(!$live&&!gv_anime_id($metaId)&&in_array($type,['movie','series'],true)&&(!$meta||($type!=='movie'&&empty($meta['videos'])))){
        $canonicalType=$type==='movie'?'movie':'tv';
        [$tmdb,$imdb]=gv_catalog_meta_ids(['id'=>$metaId]+$meta,$canonicalType);
        if(!$tmdb&&$imdb!=='')try{
            $found=gv_tmdb($db,$key,'/find/'.$imdb,['external_source'=>'imdb_id'],86400,$cacheOnly);
            $matches=$found[$canonicalType.'_results']??[];
            if(count($matches)===1)$tmdb=(int)($matches[0]['id']??0);
        }catch(Throwable $ignored){}
        if($tmdb>0)try{
            $detail=gv_tmdb($db,$key,'/'.$canonicalType.'/'.$tmdb,[],86400,$cacheOnly);
            if((int)($detail['id']??0)===$tmdb){
                $meta+=['id'=>$metaId,'name'=>gv_title($detail),'description'=>$detail['overview']??'','poster'=>gv_image($detail['poster_path']??'')];
                if($canonicalType==='tv'&&empty($meta['videos'])&&preg_match('/^(?:tt[0-9]{5,15}|tmdb[:_][1-9][0-9]{0,9})$/D',$metaId)){
                    $videos=[];
                    foreach(array_slice($detail['seasons']??[],0,100) as $seasonInfo){
                        $sn=(int)($seasonInfo['season_number']??-1);$count=min(500,(int)($seasonInfo['episode_count']??0));
                        if($sn<0)continue;
                        for($en=1;$en<=$count;$en++)$videos[]=['id'=>$metaId.':'.$sn.':'.$en,'title'=>'S'.$sn.' E'.$en];
                    }
                    if($videos)$meta['videos']=$videos;
                }
            }
        }catch(Throwable $ignored){}
    }
    if(!empty($meta['adult'])||!empty($meta['isAdult']))throw new GvError('This catalog does not support adult-only titles.');
    if($alternate&&$meta&&!$cacheOnly)gv_index_native($db,$addonId,$type,$metaId,$meta,gv_text($meta['name']??$meta['title']??$metaId,220),$addon['name'],gv_catalog_poster($meta['poster']??''));
    return $meta;
}
function gv_native_target(int $addon,string $type,string $id,string $catalog='',array $extra=[]): array {
    if(gv_collection_card($id))return ['view'=>'addon_catalog','addon'=>$addon,'catalog'=>$catalog,'extra'=>$extra];
    return ['view'=>'addon_title','addon'=>$addon,'native_type'=>$type,'meta'=>$id,'catalog'=>$catalog,'extra'=>$extra];
}
function gv_size_bytes(array $stream,array $hints): ?int {
    foreach([$hints['videoSize']??null,$hints['fileSize']??null,$hints['size']??null,$stream['videoSize']??null,$stream['fileSize']??null,$stream['size']??null] as $v){
        if(is_numeric($v)&&is_finite((float)$v)&&(float)$v>0&&(float)$v<=1e15)return (int)round((float)$v);
    }
    $text=implode(' ',array_map(static fn($v)=>gv_text($v,4096),[$hints['videoSize']??'',$hints['fileSize']??'',$hints['size']??'',$stream['videoSize']??'',$stream['fileSize']??'',$stream['size']??'',$stream['name']??'',$stream['title']??'',$stream['description']??'']));
    if(!preg_match('/(?<![\d.,])(\d+(?:[.,]\d+)?)\s*(TiB|TB|GiB|GB|MiB|MB|KiB|KB|bytes?)\b(?!\s*\/)/iu',$text,$m))return null;
    $multipliers=['tib'=>1099511627776,'tb'=>1000000000000,'gib'=>1073741824,'gb'=>1000000000,'mib'=>1048576,'mb'=>1000000,'kib'=>1024,'kb'=>1000,'byte'=>1,'bytes'=>1];
    $bytes=(float)str_replace(',','.',$m[1])*$multipliers[strtolower($m[2])];
    return is_finite($bytes)&&$bytes>0&&$bytes<=1e15?(int)round($bytes):null;
}
function gv_size_label(?int $size): string {
    if($size===null)return 'Size unknown';
    return $size>=1000000000?number_format($size/1000000000,2,'.','').' GB':($size>=1000000?number_format($size/1000000,1,'.','').' MB':number_format($size/1000,1,'.','').' KB');
}
function gv_stream_language(array $stream,array $hints): string {
    $languageMap=[
        'English'=>['english','eng'],'Spanish'=>['spanish','espanol','spa'],'Hindi'=>['hindi','hin'],
        'French'=>['french','francais','fre','fra'],'German'=>['german','deutsch','ger','deu'],
        'Italian'=>['italian','ita'],'Portuguese'=>['portuguese','por'],'Japanese'=>['japanese','jpn'],
        'Korean'=>['korean','kor'],'Chinese'=>['chinese','mandarin','cantonese','chi','zho'],
        'Arabic'=>['arabic','ara'],'Russian'=>['russian','rus'],'Turkish'=>['turkish','tur'],
        'Dutch'=>['dutch','nld'],'Polish'=>['polish','pol'],'Ukrainian'=>['ukrainian','ukr'],
        'Bengali'=>['bengali','bangla','ben'],'Tamil'=>['tamil','tam'],'Telugu'=>['telugu','tel'],
        'Malayalam'=>['malayalam','mal'],'Kannada'=>['kannada','kan'],'Marathi'=>['marathi','mar'],
        'Punjabi'=>['punjabi','pan'],'Urdu'=>['urdu','urd'],'Indonesian'=>['indonesian','ind'],
        'Vietnamese'=>['vietnamese','vie'],'Thai'=>['thai','tha'],'Swedish'=>['swedish','swe'],
        'Danish'=>['danish','dan'],'Norwegian'=>['norwegian','nor'],'Finnish'=>['finnish','fin'],
        'Czech'=>['czech','ces'],'Hungarian'=>['hungarian','hun'],'Romanian'=>['romanian','ron'],
        'Greek'=>['greek','ell'],'Hebrew'=>['hebrew','heb'],'Persian'=>['persian','farsi','fas'],
        'Filipino'=>['filipino','tagalog','fil'],'Malay'=>['malay','msa'],'Nepali'=>['nepali','nep'],
        'Gujarati'=>['gujarati','guj']
    ];
    $explicit=[];
    foreach(['language','languages','lang','audio','audioLanguage','audioLanguages'] as $field){
        foreach([$stream[$field]??null,$hints[$field]??null] as $value){
            if(is_scalar($value))$explicit[]=(string)$value;
            elseif(is_array($value))foreach($value as $entry)if(is_scalar($entry))$explicit[]=(string)$entry;
        }
    }
    $explicitText=strtolower(implode(' ',$explicit));
    $visibleText=strtolower(implode(' ',array_map(static fn($v)=>is_scalar($v)?(string)$v:'',[
        $stream['name']??'',$stream['title']??'',$stream['description']??'',$stream['filename']??'',$hints['filename']??'',$explicitText
    ])));
    $found=[];
    foreach($languageMap as $language=>$aliases){
        foreach($aliases as $alias){
            if(preg_match('~(?<![a-z])'.preg_quote($alias,'~').'(?![a-z])~i',$visibleText)){
                $found[]=$language;break;
            }
        }
    }
    {
        $codeMap=['en'=>'English','es'=>'Spanish','hi'=>'Hindi','fr'=>'French','de'=>'German','it'=>'Italian','pt'=>'Portuguese','ja'=>'Japanese','ko'=>'Korean','zh'=>'Chinese','ar'=>'Arabic','ru'=>'Russian','tr'=>'Turkish','nl'=>'Dutch','pl'=>'Polish','uk'=>'Ukrainian','bn'=>'Bengali','ta'=>'Tamil','te'=>'Telugu','ml'=>'Malayalam','kn'=>'Kannada','mr'=>'Marathi','pa'=>'Punjabi','ur'=>'Urdu','id'=>'Indonesian','vi'=>'Vietnamese','th'=>'Thai','sv'=>'Swedish','da'=>'Danish','no'=>'Norwegian','fi'=>'Finnish','cs'=>'Czech','hu'=>'Hungarian','ro'=>'Romanian','el'=>'Greek','he'=>'Hebrew','fa'=>'Persian','tl'=>'Filipino','ms'=>'Malay','ne'=>'Nepali','gu'=>'Gujarati'];
        foreach(preg_split('/[^a-z]+/',$explicitText,-1,PREG_SPLIT_NO_EMPTY) as $code)if(isset($codeMap[$code])&&!in_array($codeMap[$code],$found,true))$found[]=$codeMap[$code];
    }
    return $found?implode(' / ',$found):'Unknown';
}
function gv_stream_order(array $a,array $b,string $quality): int {
    // Content agreement comes first; the existing language, size and quality
    // priorities still apply within each confidence group.
    $matchOrder=(int)(($a['matchStatus']??'native')==='unverified')<=>(int)(($b['matchStatus']??'native')==='unverified');
    if($matchOrder!==0)return $matchOrder;
    $rank=static function($v){$lang=$v['language']??'Unknown';return $lang==='English'?0:(str_contains($lang,'English')?1:($lang==='Unknown'?2:3));};
    $languageOrder=$rank($a)<=>$rank($b);
    if($languageOrder!==0)return $languageOrder;
    // Never guess a size from resolution. Reported sizes first, unknown sizes
    // after those, then the optional quality preference as a tiebreaker.
    $order=($a['size']??PHP_INT_MAX)<=>($b['size']??PHP_INT_MAX);
    if($order!==0)return $order;
    if($quality!=='auto'){
        $pref=(int)str_contains($b['label'].' '.$b['detail'],$quality)<=>(int)str_contains($a['label'].' '.$a['detail'],$quality);
        if($pref!==0)return $pref;
    }
    return [$a['providerOrder'],$a['streamOrder']]<=>[$b['providerOrder'],$b['streamOrder']];
}
function gv_media_header_value(mixed $value,int $max=4096): ?string {
    if(!is_scalar($value))return null;
    $value=(string)$value;
    return $value!==''&&strlen($value)<=$max&&!preg_match('/[\x00\r\n]/',$value)?$value:null;
}
function gv_media_proxy_headers(array $stream,array $hints): ?array {
    $request=[];$response=[];$present=false;$total=0;
    $blocked=['host'=>true,'content-length'=>true,'transfer-encoding'=>true,'connection'=>true,'proxy-connection'=>true,'upgrade'=>true,'te'=>true,'trailer'=>true,'range'=>true,'if-range'=>true,'accept-encoding'=>true];
    $responseAllowed=['content-type'=>true,'content-disposition'=>true,'cache-control'=>true,'accept-ranges'=>true];
    foreach([$stream['proxyHeaders']??null,$hints['proxyHeaders']??null] as $proxy){
        if($proxy===null||$proxy===[])continue;
        $present=true;if(!is_array($proxy))return null;
        foreach(['request','response'] as $direction){
            $map=$proxy[$direction]??[];if($map===null)$map=[];if(!is_array($map))return null;
            foreach($map as $name=>$value){
                if(!is_string($name)||!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,64}$/D',$name))return null;
                $lower=strtolower($name);$value=gv_media_header_value($value);if($value===null)return null;
                $total+=strlen($name)+strlen($value);if($total>8192)return null;
                if($direction==='request'){
                    if(isset($blocked[$lower]))continue; // Transport headers are managed by the gateway.
                    $request[$lower]=['name'=>$name,'value'=>$value];
                }elseif(isset($responseAllowed[$lower]))$response[$lower]=$value;
            }
        }
    }
    return ['request'=>$request,'response'=>$response,'present'=>$present];
}
function gv_b64url_encode(string $raw): string { return rtrim(strtr(base64_encode($raw),'+/','-_'),'='); }
function gv_b64url_decode(string $encoded): string|false {
    if($encoded===''||!preg_match('/^[A-Za-z0-9_-]+$/D',$encoded))return false;
    $padding=(4-strlen($encoded)%4)%4;
    return base64_decode(strtr($encoded,'-_','+/').str_repeat('=',$padding),true);
}
function gv_media_cookie_lines(mixed $lines): array {
    if(!is_array($lines))return [];
    $out=[];$total=0;
    foreach($lines as $line){
        if(!is_string($line)||$line===''||strlen($line)>2048||preg_match('/[\x00\r\n]/',$line))continue;
        // libcurl's cookie list uses the seven-column Netscape format.
        if(substr_count($line,"\t")<6)continue;
        $total+=strlen($line);if($total>8192||count($out)>=16)break;
        $out[]=$line;
    }
    return $out;
}
function gv_media_shared_cookies(mixed $share): array {
    if(!defined('CURLINFO_COOKIELIST')||(!is_object($share)&&!is_resource($share)))return [];
    $ch=curl_init();if(!$ch)return [];
    try{
        if(!curl_setopt_array($ch,[CURLOPT_COOKIEFILE=>'',CURLOPT_SHARE=>$share]))return [];
        return gv_media_cookie_lines(curl_getinfo($ch,CURLINFO_COOKIELIST));
    }finally{curl_close($ch);}
}
function gv_media_ticket(string $url,string $mime,array $proxyHeaders,array $cookies,int $expires,string $key,bool $external=false,string $mediaTitle=''): string {
    gv_url_parts($url,null);
    $payload=['member'=>$GLOBALS['memberSid']??'','v'=>1,'u'=>$url,'m'=>gv_text($mime,100),'h'=>$proxyHeaders['request']??[],'r'=>$proxyHeaders['response']??[],'c'=>gv_media_cookie_lines($cookies),'e'=>$expires,'s'=>hash('sha256',session_id()),'x'=>$external,'t'=>gv_text($mediaTitle,240)];
    $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    $sealed=base64_decode(gv_seal($json,$key),true);if($sealed===false)throw new GvError('Unable to protect the media route.');
    $ticket=gv_b64url_encode($sealed);if(strlen($ticket)>7600)throw new GvError('The protected media route is too large.');
    return $ticket;
}
function gv_media_ticket_open(string $ticket,string $key): array {
    if(strlen($ticket)<40||strlen($ticket)>7600)throw new GvError('Invalid media route.');
    $raw=gv_b64url_decode($ticket);if($raw===false)throw new GvError('Invalid media route.');
    $json=gv_open(base64_encode($raw),$key);
    try{$payload=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(JsonException $e){throw new GvError('Invalid media route.');}
    if(!is_array($payload)||($payload['v']??null)!==1||!is_string($payload['u']??null)||!is_int($payload['e']??null)||!is_string($payload['s']??null))throw new GvError('Invalid media route.');
    if($payload['e']<time()-30||$payload['e']>time()+86400||(($payload['x']??false)!==true&&!hash_equals(hash('sha256',session_id()),$payload['s'])))throw new GvError('This media route has expired. Reload the player.');
    gv_url_parts($payload['u'],null);
    $request=is_array($payload['h']??null)?$payload['h']:[];$response=is_array($payload['r']??null)?$payload['r']:[];
    foreach($request as $lower=>$entry){
        if(!is_string($lower)||!is_array($entry)||!is_string($entry['name']??null)||gv_media_header_value($entry['value']??null)===null)throw new GvError('Invalid media headers.');
    }
    foreach($response as $name=>$value)if(!is_string($name)||gv_media_header_value($value)===null)throw new GvError('Invalid media headers.');
    $payload['h']=$request;$payload['r']=$response;$payload['c']=gv_media_cookie_lines($payload['c']??[]);
    $payload['m']=gv_text($payload['m']??'',100);
    return $payload;
}
function gv_media_url(string $ticket,bool $absolute=false,string $title='',string $parameter='ticket'): string {
    $name=trim(preg_replace('~[^\p{L}\p{N} ._-]+~u',' ',gv_text($title,150))??'');
    $name=trim($name,'. ');
    $suffix=$name!==''?'/'.rawurlencode($name):'';
    $route=$absolute?gv_base().'stream.php'.$suffix.'?'.http_build_query([$parameter=>$ticket],'','&',PHP_QUERY_RFC3986):gv_url(['view'=>'media','ticket'=>$ticket]);
    if(!$absolute)return $route;
    $host=(string)($_SERVER['HTTP_HOST']??'');
    if(!preg_match('~^(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::[0-9]{1,5})?$~iD',$host))throw new GvError('Invalid hosting domain.');
    return (gv_https()?'https':'http').'://'.$host.$route;
}
function gv_media_gateway_needed(array $candidate): bool {
    $mime=strtolower((string)($candidate['mime']??''));
    if(str_contains($mime,'dash+xml'))return false;
    if(!empty($candidate['proxyHeaders']['present']))return true;
    if(str_contains($mime,'mpegurl')||str_contains($mime,'mp2t')||str_contains($mime,'x-flv'))return true;
    $path=strtolower((string)(parse_url((string)$candidate['url'],PHP_URL_PATH)??''));
    if(preg_match('/\.(?:m3u8?|ts|m2ts|mts|flv)(?:\/|$)/D',$path))return true;
    // Unknown extensionless links commonly redirect to HLS. Known direct files
    // remain direct so PHP does not relay an entire ordinary MP4 unnecessarily.
    return !preg_match('/\.(?:mp4|m4v|webm|ogv|ogg|mov|mkv|avi|mp3|m4a|wav|flac)(?:\/|$)/D',$path);
}
function gv_media_normalize_path(string $path): string {
    $trailing=str_ends_with($path,'/');$parts=[];
    foreach(explode('/',$path) as $part){
        if($part===''||$part==='.')continue;
        if($part==='..'){array_pop($parts);continue;}
        $parts[]=$part;
    }
    return '/'.implode('/',$parts).($trailing&&$parts?'/':'');
}
function gv_media_resolve_url(string $base,string $reference): string {
    $reference=trim(html_entity_decode($reference,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if($reference===''||strlen($reference)>8192||preg_match('/[\x00-\x1f\x7f]/',$reference))throw new GvError('Invalid playlist media URL.');
    if(str_starts_with(strtolower($reference),'data:'))return $reference;
    $reference=preg_replace('/#.*$/D','',$reference)??$reference;
    $reference=str_replace(' ','%20',$reference);
    if(str_starts_with($reference,'//'))$resolved='https:'.$reference;
    elseif(preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/D',$reference))$resolved=$reference;
    else{
        [$bp,$host]=gv_url_parts($base,null);$basePath=(string)($bp['path']??'/');
        if(str_starts_with($reference,'?'))$resolved='https://'.$host.$basePath.$reference;
        else{
            $query='';$refPath=$reference;
            if(($at=strpos($reference,'?'))!==false){$refPath=substr($reference,0,$at);$query=substr($reference,$at);}
            $path=str_starts_with($refPath,'/')?$refPath:rtrim(str_replace('\\','/',dirname($basePath)),'/').'/'.$refPath;
            $resolved='https://'.$host.gv_media_normalize_path($path).$query;
        }
    }
    gv_url_parts($resolved,null);return $resolved;
}
function gv_media_child_mime(string $url): string {
    $path=strtolower((string)(parse_url($url,PHP_URL_PATH)??''));
    return preg_match('/\.m3u8?(?:\/|$)/D',$path)?'application/vnd.apple.mpegurl':'';
}
function gv_media_rewrite_hls(string $body,string $base,array $payload,array $cookies,string $key): string {
    $memo=[];
    $route=static function(string $reference)use(&$memo,$base,$payload,$cookies,$key):string{
        if(str_starts_with(strtolower(trim($reference)),'data:'))return $reference;
        try{
            $target=gv_media_resolve_url($base,$reference);
            if(isset($memo[$target]))return $memo[$target];
            // Request authorization carries into every HLS child. A response
            // content-type override belongs only to the parent URL; copying it
            // to binary segments could misclassify them as playlists.
            $ticket=gv_media_ticket($target,gv_media_child_mime($target),['request'=>$payload['h'],'response'=>[]],$cookies,(int)$payload['e'],$key,($payload['x']??false)===true);
            $child=gv_media_url($ticket,($payload['x']??false)===true);
            if(defined('GV_STREAM_ENTRY')&&($payload['x']??false)===true&&($_GET['cast']??'')==='1')$child.='&cast=1';
            return $memo[$target]=$child;
        }catch(Throwable $e){if(($payload['x']??false)===true)throw new GvError('Unable to protect playlist media URL.');return $reference;}
    };
    $body=str_replace(["\r\n","\r"],"\n",$body);$lines=explode("\n",$body);
    foreach($lines as &$line){
        if(str_starts_with($line,'#')){
            $line=preg_replace_callback('/\bURI="([^"]+)"/i',static fn($m)=>'URI="'.$route($m[1]).'"',$line)??$line;
        }elseif(trim($line)!=='')$line=$route(trim($line));
    }
    unset($line);return implode("\n",$lines);
}
function gv_download_extension(string $type,string $declared='',string $url=''): string {
    $types=['video/mp4'=>'mp4','video/webm'=>'webm','video/ogg'=>'ogv','video/quicktime'=>'mov','video/x-matroska'=>'mkv','video/x-msvideo'=>'avi','audio/mp4'=>'m4a','audio/mpeg'=>'mp3','audio/ogg'=>'ogg','audio/wav'=>'wav','audio/flac'=>'flac','video/mp2t'=>'ts','video/x-flv'=>'flv','application/dash+xml'=>'mpd'];
    $mime=strtolower(trim(explode(';',$type,2)[0]));
    if(isset($types[$mime]))return $types[$mime];
    if(!in_array($mime,['','application/octet-stream','binary/octet-stream'],true))return '';
    $hint=strtolower(trim(explode(';',$declared,2)[0]));
    if(isset($types[$hint]))return $types[$hint];
    $path=strtolower(rawurldecode((string)parse_url($url,PHP_URL_PATH)));
    if(preg_match('/\.(mp4|m4v|webm|ogv|mov|mkv|avi|m4a|mp3|ogg|wav|flac|ts|m2ts|mts|flv|mpd)(?:\/|$)/D',$path,$m))return $m[1]==='m4v'?'mp4':$m[1];
    return '';
}
function gv_download_filename(string $title,string $ext): string {
    $title=trim(preg_replace('~[\x00-\x1f\x7f<>:"/\x5c|?*]~u','_',$title)??'',' .');
    if(strlen($title)>180){$title=substr($title,0,180);while($title!==''&&!preg_match('//u',$title))$title=substr($title,0,-1);$title=rtrim($title,' .');}
    if($title==='')$title='Video';
    if(preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i',$title))$title='_'.$title;
    return str_ends_with(strtolower($title),'.'.$ext)?$title:$title.'.'.$ext;
}
function gv_media_output_headers(int $status,array $upstream,bool $playlist,array $overrides,int $length=0,string $mediaTitle='',string $mediaMime='',string $mediaUrl=''): void {
    foreach(['Content-Type','Content-Length','Content-Range','Accept-Ranges','Content-Encoding','Location','Set-Cookie'] as $name)header_remove($name);
    http_response_code($status);
    $type=$overrides['content-type']??($upstream['content-type']??'');
    if(defined('GV_STREAM_ENTRY')&&!$playlist&&isset($upstream['content-encoding'])&&strtolower($upstream['content-encoding'])!=='identity')header('Content-Encoding: '.$upstream['content-encoding']);
    if($playlist)$type='application/vnd.apple.mpegurl';
    if(!is_string($type)||$type===''||preg_match('/[\r\n]/',$type))$type='application/octet-stream';
    header('Content-Type: '.$type);
    if(defined('GV_STREAM_ENTRY')){header_remove('Content-Disposition');$name=trim(preg_replace('~[\x00-\x1f\x7f"/\x5c]~u','_',$mediaTitle)??'');
        if($name!==''){
            $fallback=preg_replace('/[^a-zA-Z0-9 ._-]/','_',$name)?:'Video';
            header('Content-Disposition: inline; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name));
        }else header('Content-Disposition: inline');}
    if(!$playlist&&($_GET['download']??'')==='1'&&in_array($status,[200,206],true)){
        $ext=gv_download_extension($type,$mediaMime,$mediaUrl);
        if($ext!==''){
            $name=gv_download_filename($mediaTitle,$ext);
            $fallback=preg_replace('/[^a-zA-Z0-9 ._-]/','_',$name)?:'Video.'.$ext;
            header('Content-Disposition: attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name));
        }
    }
    if($playlist)header('Content-Length: '.$length);
    else{
        foreach(['content-length'=>'Content-Length','content-range'=>'Content-Range','accept-ranges'=>'Accept-Ranges','last-modified'=>'Last-Modified','etag'=>'ETag'] as $key=>$name){
            $value=$upstream[$key]??null;if(is_string($value)&&$value!==''&&!preg_match('/[\r\n]/',$value))header($name.': '.$value);
        }
    }
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
}
function gv_media_fail(int $status,string $message): never {
    if(!headers_sent()){
        foreach(['Content-Length','Content-Range','Accept-Ranges','Content-Encoding','Location','Set-Cookie'] as $name)header_remove($name);
        http_response_code($status);header('Content-Type: text/plain; charset=utf-8');header('Cache-Control: no-store');
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo $message;
    }
    exit;
}
function gv_media_serve(string $key): never {
    $method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
    if(!in_array($method,['GET','HEAD','OPTIONS'],true))gv_media_fail(405,'Method not allowed.');
    try{$payload=gv_media_ticket_open(gv_scalar($_GET['ticket']??'',8000),$key);}
    catch(Throwable $e){gv_media_fail(403,$e instanceof GvError?$e->getMessage():'Invalid media route.');}
    global $db,$policy,$memberSid;
    $issued=$payload['member']??'';
    $owner=gc_member($db,$issued);
    if(($issued!==''&&!$owner)||(!$owner&&$policy['access']!=='open'))gv_media_fail(403,'Sign in again.');
    if(!defined('GV_STREAM_ENTRY')&&$issued!==$memberSid)gv_media_fail(403,'Playback session changed.');
    if(($_GET['cast']??'')==='1'&&!gc_right($policy,$owner,'cast'))gv_media_fail(403,'Casting disabled.');
    if(($_GET['download']??'')==='1'&&!gc_right($policy,$owner,'download'))gv_media_fail(403,'Downloads disabled.');
    $memberSid=$issued;
    // Receivers have no PHP session. Permit credential-free cross-origin media
    // requests only for an already validated, independently authorized ticket.
    $castRequest=defined('GV_STREAM_ENTRY')&&($payload['x']??false)===true&&($_GET['cast']??'')==='1';
    if($castRequest){
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
        header('Access-Control-Allow-Headers: Range, If-Range, Content-Type, Accept');
        header('Access-Control-Expose-Headers: Accept-Ranges, Content-Range, Content-Length, Content-Type');
        if($method==='OPTIONS'){http_response_code(204);header('Content-Length: 0');exit;}
    }elseif($method==='OPTIONS')gv_media_fail(405,'Method not allowed.');
    $range=(string)($_SERVER['HTTP_RANGE']??'');
    if($range!==''&&!preg_match('/^bytes=(?:[0-9]+-[0-9]*|-[0-9]+)$/D',$range))gv_media_fail(416,'Invalid byte range.');
    $ifRange=gv_media_header_value($_SERVER['HTTP_IF_RANGE']??'',512)??'';
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(($payload['x']??false)===true){
        @ini_set('zlib.output_compression','0');
        while(ob_get_level()>0){if(!@ob_end_clean())break;}
        header('X-Accel-Buffering: no');
    }
    if(function_exists('set_time_limit'))@set_time_limit(0);
    $current=$payload['u'];$cookies=$payload['c'];$redirects=0;$addressAttempt=0;
    while(true){
        try{[$parts,$host]=gv_url_parts($current,null);$ips=gv_public_ips($host);$ip=$ips[$addressAttempt]??$ips[0];}catch(Throwable $e){gv_media_fail(502,'The media destination is unavailable: '.($e instanceof GvError?$e->getMessage():'DNS validation failed.'));}
        $state=(object)['status'=>0,'headers'=>[],'playlist'=>null,'sniff'=>'','body'=>'','tooLarge'=>false,'sent'=>false];
        $ch=curl_init($current);if(!$ch)gv_media_fail(502,'Unable to initialize the media connection.');
        $requestHeaders=['Accept: */*','Accept-Encoding: identity'];
        foreach($payload['h'] as $entry)$requestHeaders[]=$entry['name'].': '.$entry['value'];
        if($range!=='')$requestHeaders[]='Range: '.$range;if($ifRange!=='')$requestHeaders[]='If-Range: '.$ifRange;
        $ok=curl_setopt_array($ch,[CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,CURLOPT_RESOLVE=>[$host.':443:'.$ip],
            CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>0,CURLOPT_LOW_SPEED_LIMIT=>1,CURLOPT_LOW_SPEED_TIME=>45,CURLOPT_NOSIGNAL=>true,CURLOPT_HTTPHEADER=>$requestHeaders,
            CURLOPT_USERAGENT=>'GameChanger-VOD-Gateway/'.GV_VERSION,CURLOPT_ENCODING=>'identity',CURLOPT_COOKIEFILE=>'',CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_HTTP_VERSION=>($payload['x']??false)===true?CURL_HTTP_VERSION_1_1:CURL_HTTP_VERSION_NONE,
            CURLOPT_HTTP_CONTENT_DECODING=>($payload['x']??false)!==true,
            CURLOPT_NOBODY=>$method==='HEAD',CURLOPT_HEADERFUNCTION=>static function($ch,$line)use($state){
                $length=strlen($line);$trim=trim($line);
                if(preg_match('/^HTTP\/\S+\s+([0-9]{3})/i',$trim,$match)){$state->status=(int)$match[1];$state->headers=[];return $length;}
                if($trim!==''&&($at=strpos($line,':'))!==false){
                    $name=strtolower(trim(substr($line,0,$at)));$value=trim(substr($line,$at+1));
                    if($name!==''&&!isset($state->headers[$name]))$state->headers[$name]=$value;
                }
                return $length;
            },CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use($state,$current,$payload){
                $received=strlen($chunk);$length=$received;$status=$state->status;
                if(($status>=300&&$status<400)||$status<200||$status>=300)return $length;
                if(($payload['x']??false)===true && preg_match('~^(?:text/html|application/xhtml\+xml)\b~i',(string)($state->headers['content-type']??'')))gv_media_fail(502,'The media provider returned a web page instead of video.');
                if($state->playlist===null){
                    $type=strtolower((string)($payload['r']['content-type']??($state->headers['content-type']??$payload['m'])));
                    $path=strtolower((string)(parse_url($current,PHP_URL_PATH)??''));
                    if(str_contains($type,'mpegurl')||preg_match('/\.m3u8?(?:\/|$)/D',$path))$state->playlist=true;
                    else{
                        $state->sniff.=$chunk;$probe=ltrim($state->sniff,"\xEF\xBB\xBF \t\r\n");
                        if(str_starts_with($probe,'#EXTM3U')){
                            $state->playlist=true;$chunk=$state->sniff;$state->sniff='';$length=strlen($chunk);
                        }
                        elseif(strlen($state->sniff)<16)return $length;
                        else{
                            $state->playlist=false;$chunk=$state->sniff;$state->sniff='';$length=strlen($chunk);
                        }
                    }
                }
                if($state->playlist){
                    if(strlen($state->body)+$length>8*1024*1024){$state->tooLarge=true;return 0;}
                    $state->body.=$chunk;return $received;
                }
                if(!$state->sent){gv_media_output_headers($status,$state->headers,false,$payload['r'],0,(string)($payload['t']??''),(string)($payload['m']??''),$current);$state->sent=true;}
                echo $chunk;if(function_exists('flush'))@flush();
                return connection_aborted()?0:$received;
            }]);
        if(!$ok){curl_close($ch);gv_media_fail(502,'Unable to configure the media connection.');}
        foreach($cookies as $cookie)@curl_setopt($ch,CURLOPT_COOKIELIST,$cookie);
        $result=curl_exec($ch);$errno=$result===false?(int)curl_errno($ch):0;
        $status=$state->status?:((int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE));
        $timing=curl_getinfo($ch);
        $phase=($timing['connect_time']??0)<=0?'TCP connection':((($timing['appconnect_time']??0)<=0)?'TLS handshake':((($timing['starttransfer_time']??0)<=0)?'Waiting for response':'Media transfer'));
        $timingText=sprintf('stage: %s; DNS %.2fs; TCP %.2fs; TLS %.2fs; first byte %.2fs; total %.2fs',$phase,$timing['namelookup_time']??0,$timing['connect_time']??0,$timing['appconnect_time']??0,$timing['starttransfer_time']??0,$timing['total_time']??0);
        $newCookies=defined('CURLINFO_COOKIELIST')?curl_getinfo($ch,CURLINFO_COOKIELIST):[];
        if(is_array($newCookies))$cookies=gv_media_cookie_lines($newCookies);
        curl_close($ch);
        if($state->tooLarge)gv_media_fail(502,'The HLS playlist exceeded the safety limit.');
        if($errno!==0){
            if(connection_aborted()||$state->sent||headers_sent())exit;
            // Retry only pre-response connection failures on another validated address.
            if($status===0&&in_array($errno,[7,28],true)&&$addressAttempt+1<min(count($ips),3)){++$addressAttempt;continue;}
            $reason=match($errno){6=>'DNS resolution failed',7=>'TCP connection failed',18=>'Incomplete upstream response',23=>'Media relay write failed',28=>'Connection or transfer timed out',35=>'TLS handshake failed',52=>'Provider returned an empty response',55=>'Upstream send failed',56=>'Upstream receive failed',60=>'TLS certificate verification failed',default=>'Upstream transport error'};
            gv_media_fail(502,'The media provider connection failed: '.$reason.' (cURL '.$errno.', upstream HTTP '.$status.'; '.$timingText.').');
        }
        if($status>=300&&$status<400){
            $location=$state->headers['location']??'';if(!is_string($location)||$location===''||++$redirects>5)gv_media_fail(502,'The media redirect could not be followed.');
            try{$current=gv_media_resolve_url($current,$location);$addressAttempt=0;}catch(Throwable $e){gv_media_fail(502,'The media redirect is invalid.');}
            continue;
        }
        if($status<200||$status>=300)gv_media_fail($status===404?404:502,'The media provider rejected this request (upstream HTTP '.$status.').');
        if($method==='HEAD'){if(($payload['x']??false)===true && preg_match('~^(?:text/html|application/xhtml\+xml)\b~i',(string)($state->headers['content-type']??'')))gv_media_fail(502,'The media provider returned a web page instead of video.');gv_media_output_headers($status,$state->headers,false,$payload['r'],0,(string)($payload['t']??''),(string)($payload['m']??''),$current);exit;}
        if($state->playlist===null){
            $probe=ltrim($state->sniff,"\xEF\xBB\xBF \t\r\n");$state->playlist=str_starts_with($probe,'#EXTM3U');
            if($state->playlist)$state->body=$state->sniff;
            elseif(!$state->sent){gv_media_output_headers($status,$state->headers,false,$payload['r'],0,(string)($payload['t']??''),(string)($payload['m']??''),$current);$state->sent=true;echo $state->sniff;}
        }
        if($state->playlist){
            try{$rewritten=gv_media_rewrite_hls($state->body,$current,$payload,$cookies,$key);}catch(Throwable $e){gv_media_fail(502,'Unable to protect playlist media URL.');}
            gv_media_output_headers($status,$state->headers,true,$payload['r'],strlen($rewritten),(string)($payload['t']??''),(string)($payload['m']??''),$current);
            echo $rewritten;
        }elseif(!$state->sent)gv_media_output_headers($status,$state->headers,false,$payload['r'],0,(string)($payload['t']??''),(string)($payload['m']??''),$current);
        exit;
    }
}
// Identity verification uses the canonical metadata already fetched for this
// title. It never resolves another media URL, probes a signed video, or guesses
// an identity from a provider's display name.
function gv_content_norm(mixed $value): string {
    if(!is_string($value)||$value===''||strlen($value)>600||!preg_match('//u',$value))return '';
    $value=html_entity_decode($value,ENT_QUOTES|ENT_HTML5,'UTF-8');
    if(class_exists('Normalizer')){
        $normalized=Normalizer::normalize($value,Normalizer::FORM_D);if(is_string($normalized))$value=$normalized;
    }
    $value=preg_replace('/\p{Mn}+/u','',$value)??$value;
    $value=function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
    return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$value)??'');
}
function gv_content_title_matches(string $value,array $aliases): bool {
    $value=gv_content_norm($value);if($value==='')return false;
    $edition=preg_replace('/ (?:extended(?: cut| edition)?|directors cut|director s cut|theatrical cut|unrated(?: cut)?|remastered(?: edition)?)$/D','',$value)??$value;
    $compact=str_replace(' ','',$value);
    $articleless=static fn($name)=>preg_replace('/^(?:the|a|an) /D','',$name)??$name;
    foreach($aliases as $alias)if($value===$alias||$compact===str_replace(' ','',$alias)||($edition!==$value&&$edition===$alias)||$articleless($edition)===$articleless($alias))return true;
    return false;
}
function gv_content_year(mixed $value): int {
    return is_scalar($value)&&preg_match('/^((?:19|20)[0-9]{2})(?:$|-[0-9]{2}(?:-[0-9]{2}(?:T[0-9:.+Z-]+)?)?$)/D',trim((string)$value),$m)?(int)$m[1]:0;
}
function gv_content_runtime(mixed $value,string $unit='minutes'): ?float {
    if(is_numeric($value)){
        $n=(float)$value;if($unit==='seconds')$n/=60;elseif($unit==='milliseconds')$n/=60000;
        return is_finite($n)&&$n>0&&$n<=720?$n:null;
    }
    if(!is_string($value)||strlen($value)>40)return null;
    $s=trim($value);
    if(preg_match('/^(\d{1,2})\s*h(?:ours?)?\s*(?:(\d{1,2})\s*m(?:in(?:utes?)?)?)?$/iD',$s,$m))return min(720,(int)$m[1]*60+(int)($m[2]??0));
    if(preg_match('/^(\d{1,3})\s*(?:m|min|minutes)$/iD',$s,$m))return (float)$m[1];
    return null;
}
function gv_content_expected(array $details,string $type,int $id,string $imdb,int $season,int $episode,array $selectedEpisode=[]): array {
    $aliases=[];
    foreach(['title','original_title','name','original_name'] as $field){
        $title=gv_content_norm($details[$field]??null);if($title!=='')$aliases[]=$title;
    }
    $alternatives=$details['alternative_titles']['titles']??$details['alternative_titles']['results']??[];
    foreach(is_array($alternatives)?array_slice($alternatives,0,100):[] as $item){
        if(!is_array($item))continue;$title=gv_content_norm($item['title']??null);if($title!=='')$aliases[]=$title;
    }
    if($type==='tv'&&is_array($details['origin_country']??null)){
        // Common release filenames append a market to otherwise identical show
        // names. Add only the country actually present in the canonical record.
        $suffixes=[];foreach($details['origin_country'] as $country){
            if($country==='US')$suffixes=array_merge($suffixes,['us','usa']);
            elseif($country==='GB')$suffixes=array_merge($suffixes,['uk','gb']);
            elseif($country==='CA')$suffixes[]='ca';
            elseif($country==='AU')$suffixes[]='au';
        }
        $baseAliases=$aliases;foreach($baseAliases as $alias)foreach($suffixes as $suffix)$aliases[]=$alias.' '.$suffix;
    }
    $year=gv_content_year($type==='tv'?($details['first_air_date']??null):($details['release_date']??null));
    $episodeYear=$type==='tv'?gv_content_year($selectedEpisode['air_date']??null):0;
    return ['type'=>$type,'tmdb'=>$id,'imdb'=>$imdb,'aliases'=>array_values(array_unique($aliases)),
        'year'=>$year,'episodeYear'=>$episodeYear,'season'=>$season,'episode'=>$episode,
        'runtime'=>gv_content_runtime($type==='tv'?($selectedEpisode['runtime']??null):($details['runtime']??null))];
}
function gv_content_number(mixed $v,int $max): ?int {
    if(!(is_int($v)||is_string($v))||!preg_match('/^[0-9]{1,10}$/D',(string)$v))return null;
    $n=(int)$v;return $n>=0&&$n<=$max?$n:null;
}
function gv_content_filename(mixed $input,bool $explicit=false): array {
    if(!is_string($input)||$input===''||strlen($input)>700||!preg_match('//u',$input))return [];
    $s=trim($input);if($s===''||preg_match('~https?://~i',$s))return [];
    // Free-form source labels are not titles unless they resemble a named
    // release/episode. In particular, "1080p / 2025 / English" isn't evidence.
    $fileLike=$explicit||preg_match('~\.(?:mkv|mp4|m4v|avi|mov|webm|m2ts|ts|m3u8|mpd)$~iD',$s)||preg_match('~[\[(](?:19|20)\d{2}[\])]|\bS\d{1,3}[ ._-]*E\d{1,4}\b|(?:[ ._\-])(?:19|20)\d{2}(?:$|[ ._\-]+(?:[0-9]{3,4}p|WEB[ ._-]?DL|WEBRip|BluRay|HDTV)\b)~i',$s);
    if(!$fileLike)return [];
    if($explicit)$s=basename(str_replace('\\','/',$s));
    $s=preg_replace('~\.(?:mkv|mp4|m4v|avi|mov|webm|m2ts|ts|m3u8|mpd)$~iD','',$s)??$s;
    $s=preg_replace('~^\s*(?:\[[^\]\r\n]{1,80}\]\s*)+~','',$s)??$s;
    $s=preg_replace('~^\s*(?:title|movie|film|filename|file)\s*:\s*~i','',$s)??$s;
    $result=[];
    if(preg_match('~(?<![a-z0-9])S(\d{1,3})[ ._-]*E(\d{1,4})(?!\d)|(?<![a-z0-9])(\d{1,3})x(\d{1,3})(?!\d)~i',$s,$m,PREG_OFFSET_CAPTURE)){
        $result['season']=(int)($m[1][0]!==''?$m[1][0]:($m[3][0]??0));
        $result['episode']=(int)($m[2][0]!==''?$m[2][0]:($m[4][0]??0));
        $s=substr($s,0,$m[0][1]);
    }
    // Strip technical suffixes first, then choose the last year so titles like
    // "Class of 1984 (1982)" retain their title's own numbers.
    $parts=preg_split('~[ ._\-\[|•]+(?:\d{3,4}p|4K|8K|WEB[ ._-]?DL|WEBRip|BluRay|BDRip|HDRip|HDTV|x26[45]|HEVC|H264|H265)(?=$|[ ._\-\]|•])~iu',$s,2);
    $stem=trim($parts[0]??$s," \t._-|");
    // Parenthesized/bracketed years remain meaningful with provider suffixes
    // such as "(1994) | English", unlike a bare technical number.
    if(preg_match('~^(.+?)[ ._\s-]*[\[(]((?:19|20)\d{2})[\])](?=$|[ ._\s|•,;:\-])~u',$stem,$m)
        ||preg_match('~^(.+)[ ._\s(•|\-]+((?:19|20)\d{2})[) ._\s|•\-]*$~uD',$stem,$m)){
        $result['title']=trim($m[1],' ._-()[]|');$result['year']=(int)$m[2];
    }elseif(isset($result['season']))$result['title']=trim($stem,' ._-()');
    if(isset($result['title'])){
        $title=gv_content_norm($result['title']);
        $meaningful=trim(preg_replace('/(?:^| )(?:movie|video|stream|file|episode|series|show|season|unknown|direct|english|dual|multi|audio|download|play|[0-9]{3,4}p|[48]k|hdr|hevc|web|dl|webrip|bluray|h264|h265)(?= |$)/i',' ',$title)??'');
        if($title===''||!preg_match('/\p{L}/u',$meaningful)){
            // "1917", "2012", "24" etc. are real titles. A numeric stem only
            // counts as identity evidence if it exactly matches a known title.
            if(preg_match('/^[0-9]{1,4}$/D',$title))$result['numericTitle']=true;
            else unset($result['title']);
        }
    }
    return $result;
}
function gv_content_match(array $stream,array $hints,array $expected): string {
    if(!$expected)return 'native'; // Add-on-native IDs are not TMDB identities.
    $tv=$expected['type']==='tv';$idsMatch=false;$titleMatch=false;$yearMatch=false;$seasonMatch=false;$episodeMatch=false;
    $titleConflict=false;$explicitTitleConflict=false;
    $records=[[$stream,false],[$hints,false]];
    foreach([$stream,$hints] as $source)foreach(['meta','metadata','video','videoMetadata','external_ids','externalIds'] as $key){
        if(is_array($source[$key]??null))$records[]=[$source[$key],in_array($key,['meta','metadata'],true)];
    }
    foreach($records as [$record,$metadata]){
        $declared=strtolower(is_string($record['mediaType']??$record['media_type']??$record['type']??null)?($record['mediaType']??$record['media_type']??$record['type']):'');
        $kind=in_array($declared,['series','tv','tvshow','show'],true)?'tv':($declared==='movie'?'movie':'');
        if($kind!==''&&$kind!==$expected['type'])return 'mismatch';
        $episodeRecord=$tv&&in_array($declared,['episode','video'],true);
        $seriesScope=$tv&&$kind==='tv';
        foreach(['id','videoId','video_id','imdb','imdbId','imdb_id','tmdb','tmdbId','tmdb_id','seriesImdbId','seriesTmdbId','showImdbId','showTmdbId'] as $field){
            $v=$record[$field]??null;if(!is_string($v)&&!is_int($v))continue;$v=trim((string)$v);
            $kindId='';$id='';$s=null;$e=null;
            if(preg_match('/^(tt[0-9]{5,15})(?::([0-9]{1,3}):([0-9]{1,4}))?$/iD',$v,$m)){
                $kindId='imdb';$id=strtolower($m[1]);if(isset($m[2],$m[3])){$s=(int)$m[2];$e=(int)$m[3];}
            }elseif(preg_match('/^tmdb[:_](?:(movie|series|tv):)?([1-9][0-9]{0,9})(?::([0-9]{1,3}):([0-9]{1,4}))?$/iD',$v,$m)){
                if($m[1]!==''&&(strtolower($m[1])==='movie')===$tv)return 'mismatch';
                $kindId='tmdb';$id=(string)(int)$m[2];if(isset($m[3],$m[4])){$s=(int)$m[3];$e=(int)$m[4];}
            }elseif(stripos($field,'tmdb')!==false&&preg_match('/^[1-9][0-9]{0,9}$/D',$v)){
                $kindId='tmdb';$id=(string)(int)$v;
            }
            if($kindId==='')continue;
            if($s!==null){if(!$tv||$s!==$expected['season']||$e!==$expected['episode'])return 'mismatch';$seasonMatch=$episodeMatch=true;}
            $canonical=(string)$expected[$kindId];if($canonical==='')continue;
            if($id===$canonical){$idsMatch=true;continue;}
            // A bare ID on TV streams can name the episode rather than its
            // parent series; only reject it if it explicitly denotes the show.
            if(!$tv||$seriesScope||$s!==null||preg_match('/^(?:series|show)/i',$field))return 'mismatch';
        }
        $titleFields=$tv?['seriesTitle','series_title','showTitle','show_title']:['movieTitle','movie_title','mediaTitle','media_title','originalTitle','original_title'];
        if($metadata&&(!$tv||$seriesScope))$titleFields=array_merge($titleFields,['title','name']);
        foreach($titleFields as $field){
            $value=$record[$field]??null;if(!is_string($value)||gv_content_norm($value)===''||!$expected['aliases'])continue;
            if(gv_content_title_matches($value,$expected['aliases']))$titleMatch=true;
            else{$titleConflict=true;if(!in_array($field,['title','name','originalTitle','original_title'],true))$explicitTitleConflict=true;}
        }
        $yearFields=$tv?['seriesYear','series_year','first_air_date','firstAirDate','year','releaseYear','release_year']:['year','releaseYear','release_year','release_date','releaseDate','releaseInfo','release_info','released'];
        foreach($yearFields as $field){
            $y=gv_content_year($record[$field]??null);if(!$y||!$expected['year'])continue;
            $explicitSeriesYear=$tv&&in_array($field,['seriesYear','series_year','first_air_date','firstAirDate'],true);
            if($explicitSeriesYear&&$y!==$expected['year'])return 'mismatch';
            if($y===$expected['year']||($tv&&$expected['episodeYear']&&$y===$expected['episodeYear']))$yearMatch=true;
            elseif(!$tv||($seriesScope&&!$episodeRecord))return 'mismatch';
            // An unscoped TV year may be the episode's air year; don't guess.
        }
        if($tv){
            foreach(['season','seasonNumber','season_number'] as $field){$n=gv_content_number($record[$field]??null,999);if($n!==null){if($n!==$expected['season'])return 'mismatch';$seasonMatch=true;}}
            foreach(['episode','episodeNumber','episode_number'] as $field){$n=gv_content_number($record[$field]??null,9999);if($n!==null){if($n!==$expected['episode'])return 'mismatch';$episodeMatch=true;}}
        }
        if($expected['runtime']!==null){
            $fields=$tv?['episodeRuntime'=>'minutes','episodeRuntimeMinutes'=>'minutes','episodeDurationSeconds'=>'seconds']:['runtime'=>'minutes','runtimeMinutes'=>'minutes','durationMinutes'=>'minutes','durationSeconds'=>'seconds','durationMs'=>'milliseconds'];
            if($episodeRecord)$fields+=['runtime'=>'minutes','runtimeMinutes'=>'minutes','durationSeconds'=>'seconds'];
            foreach($fields as $field=>$unit){
                $runtime=gv_content_runtime($record[$field]??null,$unit);
                if($runtime!==null&&abs($runtime-$expected['runtime'])>max($tv?10:15,$expected['runtime']*($tv ? .35 : .25)))return 'mismatch';
            }
        }
    }
    $names=[];
    if(is_string($stream['name']??null)&&gv_content_title_matches($stream['name'],$expected['aliases']))$titleMatch=true;
    foreach([$stream,$hints] as $source)foreach(['filename','fileName','videoFilename'] as $field)if(is_string($source[$field]??null))$names[]=[$source[$field],true];
    foreach(['title','description'] as $field)if(is_string($stream[$field]??null)&&strlen($stream[$field])<=3000)foreach(array_slice(preg_split('/\R/u',$stream[$field])?:[],0,6) as $line){
        $plain=preg_replace('~^\s*(?:movie|title|film)\s*:\s*~i','',$line)??$line;
        if(gv_content_title_matches(trim($plain),$expected['aliases']))$titleMatch=true;
        if(!$tv&&preg_match('~^\s*(?:release[ _-]?year|year|released)\s*[:=]\s*((?:19|20)\d{2})\s*$~iD',$line,$m)&&$expected['year']){
            if((int)$m[1]!==$expected['year'])return 'mismatch';$yearMatch=true;
        }
        $names[]=[$line,false];
    }
    // Some providers advertise a requested ID but link to a differently named
    // release. Read a recognizable media filename from the URL path only;
    // no query parameters, remote file requests, or token/opaque-ID guessing.
    if(!$tv&&is_string($stream['url']??null)&&strlen($stream['url'])<=8192){
        $path=parse_url($stream['url'],PHP_URL_PATH);
        if(is_string($path)){
            $filename=rawurldecode(basename($path));
            if(preg_match('~\.(?:mkv|mp4|m4v|avi|mov|webm|m2ts|ts|m3u8|mpd)$~iD',$filename)
                &&preg_match('~[ ._\[(\-](?:19|20)\d{2}(?=$|[ ._\])\-])~',$filename)){
                $names[]=[$filename,true];
            }
            // Only consider a parent folder when it is a fully named release;
            // never treat random IDs, CDN folders or signed tokens as identities.
            $folder=rawurldecode(basename(dirname($path)));
            if(strlen($folder)<=250){
                $folderRelease=gv_content_filename($folder,true);
                $namedFolder=isset($folderRelease['title'],$folderRelease['year'])&&gv_content_title_matches($folderRelease['title'],$expected['aliases']);
                if($namedFolder||preg_match('~(?:\((?:19|20)\d{2}\)|[ ._\-](?:19|20)\d{2}(?:[ ._\-]+(?:[0-9]{3,4}p|WEB[ ._-]?DL|WEBRip|BluRay)\b))~i',$folder))$names[]=[$folder,true];
            }
        }
    }
    foreach($names as [$name,$explicit]){
        $file=gv_content_filename($name,$explicit);if(!$file)continue;
        if(isset($file['season'],$file['episode'])){
            if(!$tv||$file['season']!==$expected['season']||$file['episode']!==$expected['episode'])return 'mismatch';
            $seasonMatch=$episodeMatch=true;
        }
        $same=isset($file['title'])&&gv_content_title_matches($file['title'],$expected['aliases']);
        if(!empty($file['numericTitle'])&&!$same)unset($file['title']);
        if($same)$titleMatch=true;
        // A movie release header carrying both a name and a year is strong
        // evidence. Do not infer a title from opaque URLs or technical labels.
        if(!$tv&&isset($file['title'],$file['year'])&&$expected['year']){
            if($file['year']!==$expected['year'])return 'mismatch';
            if($same)$yearMatch=true;
            elseif($expected['aliases']){
                if($explicit)return 'mismatch';
                $titleConflict=true;
            }
        }
        if($tv&&$same&&isset($file['year'])&&$expected['year']){
            // A filename year can denote the first season or the episode.
            // Reject years outside the plausible series/episode air window.
            if($file['year']<$expected['year']-1||($expected['episodeYear']&&$file['year']>$expected['episodeYear']+1))return 'mismatch';
        }
        if($tv&&isset($file['title'],$file['season'])&&!$same&&$expected['aliases']){
            if($explicit)return 'mismatch';
            $titleConflict=true;
        }
    }
    // Explicit different titles are not made trustworthy merely by an echoed ID.
    // A translated/alternate label accompanied by the canonical ID is ambiguous,
    // so leave it unverified unless another title signal matches.
    if($explicitTitleConflict&&(!$tv||!$titleMatch))return 'mismatch';
    if($titleConflict&&!$titleMatch)return $idsMatch?'unverified':'mismatch';
    if(!$tv&&$titleConflict)return 'unverified';
    if($tv)return ($idsMatch||$titleMatch)&&$seasonMatch&&$episodeMatch?'matched':'unverified';
    // An echoed IMDb/TMDB ID is NOT independent release evidence. A movie
    // must have the requested name AND release year, not merely its lookup ID.
    return $titleMatch&&$yearMatch?'matched':'unverified';
}

function gv_candidates_from_stream_response(array $data,string $name,string $diagnostic,int $providerOrder,string $quality,array $expected=[]): array {
    $list=is_array($data['streams']??null)?$data['streams']:[];$local=[];$n=0;$headerRequired=0;$drmRequired=0;$noDirect=0;$invalidMedia=0;$formatHints=0;$wrongContent=0;$unverified=0;
    foreach($list as $stream){
        ++$n;
        if(!is_array($stream)||!is_string($stream['url']??null)||!empty($stream['infoHash'])){++$noDirect;continue;}
        $hints=is_array($stream['behaviorHints']??null)?$stream['behaviorHints']:[];
        if(!empty($stream['drm'])||!empty($hints['drm'])){++$drmRequired;continue;}
        $match=gv_content_match($stream,$hints,$expected);
        if($match==='mismatch'){++$wrongContent;continue;}
        if($match==='unverified'){
            ++$unverified;
            // Accuracy over a wrong movie: no automatic/direct/export fallback
            // to an unidentified TMDB movie. TV/native behavior is unchanged.
            if(($expected['type']??'')==='movie')continue;
        }
        $proxyHeaders=gv_media_proxy_headers($stream,$hints);
        if($proxyHeaders===null){++$headerRequired;continue;}
        // notWebReady by itself is a format/transport hint, not a DRM
        // or authorization flag. HTTPS HLS/DASH and other media can be
        // attempted by the existing format engines without a proxy.
        $url=trim($stream['url']);
        if(str_starts_with($url,'//'))$url='https:'.$url;
        try{[$parts,$host]=gv_url_parts($url,null);}catch(GvError $e){++$invalidMedia;continue;}
        $path=(string)($parts['path']??'');
        if(preg_match('/\.(?:torrent|zip|rar|7z|exe|pdf|html?)(?:\/|$)/i',$path)){++$invalidMedia;continue;}
        $mime=gv_text($stream['mimeType']??$stream['contentType']??'',100);
        if(preg_match('~^(?:text/html|application/(?:zip|x-bittorrent|pdf))\b~i',$mime)){++$invalidMedia;continue;}
        if(!empty($hints['notWebReady']))++$formatHints;
        $label=gv_text($stream['name']??$stream['title']??'Direct video',200);
        $detail=gv_text($stream['description']??$stream['title']??'',250);
        // Android uses the source label/description to recognize extensionless
        // HLS and DASH endpoints without a preliminary media request.
        $formatHint=gv_text($stream['title']??'',200).' '.$label.' '.$detail;
        if($mime===''||strtolower($mime)==='application/octet-stream'){
            $declared=$proxyHeaders['response']['content-type']??'';
            if(is_string($declared)&&$declared!=='')$mime=gv_text($declared,100);
            if(preg_match('/\b(?:hls|m3u8)\b/i',$formatHint))$mime='application/vnd.apple.mpegurl';
            elseif(preg_match('/\b(?:dash|mpd)\b/i',$formatHint))$mime='application/dash+xml';
        }
        // Header-bearing DASH needs manifest and segment rewriting that this
        // PHP gateway intentionally does not guess. HLS and direct URL streams
        // are routed safely below; plain DASH remains available to dash.js.
        if(!empty($proxyHeaders['present'])&&str_contains(strtolower($mime),'dash+xml')){++$headerRequired;continue;}
        $local[]=['inlineSubs'=>$stream['subtitles']??[],'provider'=>$name,'label'=>$label!==''?$label:'Direct video','detail'=>$detail,'language'=>gv_stream_language($stream,$hints),'url'=>$url,'host'=>$host,'mime'=>$mime,'proxyHeaders'=>$proxyHeaders,'size'=>gv_size_bytes($stream,$hints),'providerOrder'=>$providerOrder,'streamOrder'=>$n,'matchStatus'=>$match];
    }
    // Rank the provider's whole response before bounding retained candidates.
    usort($local,static fn($a,$b)=>gv_stream_order($a,$b,$quality));
    $summary=$diagnostic.': '.count($local).' browser HTTPS candidate(s) from '.count($list).' returned entries.'
        .($formatHints?' '.$formatHints.' carry a non-MP4/web-readiness hint and will be attempted.':'')
        .($headerRequired?' '.$headerRequired.' contain unsupported or unsafe proxy headers.':'')
        .($drmRequired?' '.$drmRequired.' require DRM.':'')
        .($noDirect?' '.$noDirect.' have no direct HTTPS media URL.':'')
        .($invalidMedia?' '.$invalidMedia.' failed HTTPS or media validation.':'')
        .($wrongContent?' '.$wrongContent.' rejected for conflicting media identity, release year, episode, or runtime.':'')
        .($unverified?' '.$unverified.(($expected['type']??'')==='movie'?' excluded: matching movie title and release year could not be confirmed.':' lack enough identity evidence and remain unverified fallbacks.'):'');
    return [$local,$summary];
}
// Routing hint only. It never grants permission or bypasses provider validation.
function gv_android_bot(): bool {
    if(defined('GV_ADMIN_ENTRY')||defined('GV_STREAM_ENTRY')||($_GET['view']??'')!=='watch')return false;
    if(($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='com.gamechanger.iptv')return true;
    if(!gv_player_only())return false;
    $ua=$_SERVER['HTTP_USER_AGENT']??'';
    return str_contains($ua,'(Linux; Android 12; Android TV) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36')
        ||(str_contains($ua,'Android')&&preg_match('/\bAFT[A-Z0-9]+\b/i',$ua)&&str_contains($ua,'wv)'));
}
function gv_bot_supported(array $c): bool {
    $path=strtolower(rawurldecode((string)parse_url($c['url'],PHP_URL_PATH)));
    $mime=strtolower(trim(explode(';',$c['mime'])[0]));
    if(preg_match('~\.(mpd|flv)(?:/|$)~',$path)||str_contains($mime,'dash+xml')||str_contains($mime,'x-flv'))return false;
    return preg_match('~\.(?:m3u8?|ts|m2ts|mts)(?:/|$)|\.(?:mp4|m4v)$~',$path)
        ||str_contains($mime,'mpegurl')||in_array($mime,['video/mp4','video/mp2t'],true)
        ||preg_match('~[?&](format|type)=(hls|m3u8|ts|mpegts|m2ts)(&|$)~i',$c['url']);
}
// Convert candidates with the same validation and protected media tickets as
// the existing player. Progressive discovery and the final list share this.
function gv_browser_candidate(array $candidate,array $cookies,string $key,string $mediaTitle,array &$warnings): ?array {
    try{gv_public_ip($candidate['host']);}catch(GvError $e){$warnings[]=$candidate['provider'].': Media host validation failed: '.$e->getMessage();return null;}
    $candidate['playbackUrl']=$candidate['url'];$candidate['directAllowed']=empty($candidate['proxyHeaders']['present'])&&empty($cookies);
    if(gv_media_gateway_needed($candidate)){
        try{
            $ticket=gv_media_ticket($candidate['url'],$candidate['mime']??'',$candidate['proxyHeaders']??['request'=>[],'response'=>[]],$cookies,time()+28800,$key,false,$mediaTitle);
            $candidate['playbackUrl']=gv_media_url($ticket);
            $candidate['downloadUrl']=gv_media_url($ticket).'&download=1';
        }catch(Throwable $e){/* Keep the existing direct fallback. */}
    }
    $candidate['externalUrl']='';$candidate['externalError']='';
    try{
        $externalTicket=gv_media_ticket($candidate['url'],$candidate['mime']??'',$candidate['proxyHeaders']??[],$cookies,time()+14400,$key,true,$mediaTitle);
        $candidate['downloadUrl']=gv_media_url($externalTicket).'&download=1';
        $candidate['externalUrl']=gv_media_url($externalTicket,true,$mediaTitle);
    }catch(Throwable $e){$candidate['externalError']=$e instanceof GvError?$e->getMessage():'Unable to create protected playback ticket.';}
    unset($candidate['host'],$candidate['proxyHeaders']);
    return $candidate;
}
function gv_caption_link(array $addon,string $key,string $kind,array $data): string {
    $payload=['purpose'=>'subtitle','session'=>hash('sha256',session_id()),'exp'=>time()+14400,
        'addon'=>(int)$addon['id'],'version'=>hash('sha256',$addon['manifest_enc']),'kind'=>$kind,'data'=>$data];
    $ticket=gv_b64url_encode(base64_decode(gv_seal(json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$key)));
    return gv_url(['view'=>'captions','ticket'=>$ticket]);
}
function gv_caption_files(mixed $entries,array $addon,string $key): array {
    $files=[];
    if(!is_array($entries))return [];
    foreach(array_slice($entries,0,80) as $entry){
        if(!is_array($entry)||!is_string($url=$entry['url']??null)||strlen($url)>4800)continue;
        try{gv_url_parts($url);}catch(Throwable $e){continue;}
        $id=hash('sha256',$url);if(isset($files[$id]))continue;
        $label=gv_scalar($entry['lang']??$entry['language']??$entry['label']??'',50)?:'Subtitle';
        $files[$id]=['id'=>$id,'label'=>$label,'url'=>gv_caption_link($addon,$key,'file',[$url])];
        if(count($files)>=40)break;
    }
    return array_values($files);
}
function gv_caption_sources(array &$local,array $addon,array $info,string $type,string $encoded,string $key): void {
    if(!$local)return;
    $list='';
    try{
        if(gv_prefix_match($info['subtitleIds'][$type]??[],rawurldecode($encoded)))
            $list=gv_caption_link($addon,$key,'list',[$type,$encoded]);
    }catch(Throwable $ignored){}
    foreach($local as $n=>&$source){
        $source['identity']=$addon['id'].'|'.$type.'|'.$encoded;
        try{if($n<80&&($list||!empty($source['inlineSubs'])))$source['captions']=['list'=>$list,'files'=>gv_caption_files($source['inlineSubs']??[],$addon,$key)];}catch(Throwable $ignored){}
        unset($source['inlineSubs']);
    }
}
function gv_caption_request(PDO $db,string $key,string $ticket): array {
    $raw=gv_b64url_decode($ticket);
    if(!$raw)throw new GvError('Invalid ticket.');
    $p=json_decode(gv_open(base64_encode($raw),$key),true);
    if(($p['purpose']??'')!=='subtitle'||$p['exp']<time()||$p['session']!==hash('sha256',session_id()))throw new GvError('Expired ticket.');
    $st=$db->prepare('SELECT id,manifest_enc FROM addons WHERE id=? AND enabled=1');$st->execute([$p['addon']]);$addon=$st->fetch();$st->closeCursor();
    if(!$addon||$p['version']!==hash('sha256',$addon['manifest_enc']))throw new GvError('Unavailable provider.');
    if($p['kind']==='list'){
        [$type,$encoded]=$p['data'];
        $cacheKey=hash('sha256','subs-v1|'.$p['session'].'|'.$addon['id'].'|'.$p['version'].'|'.$type.'|'.$encoded);
        $st=$db->prepare('SELECT body FROM cache WHERE k=? AND expires>?');$st->execute([$cacheKey,time()]);$body=$st->fetchColumn();$st->closeCursor();
        if(!$body){
            $base=substr(gv_manifest_url(gv_open($addon['manifest_enc'],$key)),0,-strlen('/manifest.json'));
            $response=gv_http_json($base.'/subtitles/'.rawurlencode($type).'/'.$encoded.'.json',[],8,null);
            $body=json_encode(gv_caption_files($response['subtitles']??[],$addon,$key),JSON_THROW_ON_ERROR);
            try{$db->prepare('INSERT OR REPLACE INTO cache(k,body,expires) VALUES(?,?,?)')->execute([$cacheKey,$body,time()+120]);}catch(Throwable $ignored){}
        }
        return ['application/json',$body];
    }
    if($p['kind']!=='file')throw new GvError('Invalid ticket.');
    [$ch,$state]=gv_http_open($p['data'][0],[],10,8192);
    try{
        curl_setopt($ch,CURLOPT_HTTPHEADER,['Accept: text/vtt, application/x-subrip, text/plain, */*']);
        if(!curl_exec($ch)||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200||$state->tooLarge)throw new GvError('Unavailable file.');
    }finally{curl_close($ch);}
    $body=$state->body;
    if(!preg_match('//u',$body)||!preg_match('/^(?:\xEF\xBB\xBF)?(?:\d+:)?\d{2}:\d{2}[.,]\d{3}\s+-->/m',$body))throw new GvError('Invalid captions.');
    return ['text/plain',$body];
}
function gv_watch_wire_sources(array $sources): array {
    $out=[];
    foreach($sources as $s){
        $out[]=['captions'=>$s['captions']??null,'url'=>$s['url'],'playbackUrl'=>$s['playbackUrl']??$s['url'],'externalUrl'=>$s['externalUrl']??'','downloadUrl'=>($GLOBALS['canDownload']??true)?($s['downloadUrl']??''):'','externalError'=>$s['externalError']??'','directAllowed'=>!empty($s['directAllowed']),'mime'=>$s['mime']??'','language'=>$s['language']??'Unknown','hdr'=>(bool)preg_match('/\bHDR(?:10)?\b/i',($s['label']??'').' '.($s['detail']??'')),'early'=>!empty($s['early']),'providerId'=>(int)($s['providerId']??0),'matchStatus'=>$s['matchStatus']??'native','providerName'=>gv_text(preg_replace('~https?://\S+~i','[URL hidden]',(string)($s['provider']??''))??'',80),'sourceFingerprint'=>substr(hash('sha256',($s['identity']??'').'|'.$s['url']),0,12)];
    }
    return $out;
}
function gv_watch_emit(array $event): void {
    if(!empty($GLOBALS['warming']))return;
    echo json_encode($event,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES)."\n";
    // Shared hosts may still buffer at the reverse proxy; the browser can
    // consume the same event stream when that response completes.
    if(ob_get_level()>0)@ob_flush();
    flush();
}
function gv_watch_metadata(array $details,array $meta,array $selectedEpisode,bool $nativeRoute,int $catalogAddonId,string $nativeType,string $nativeMetaId,string $playId,array $nativeTarget,array $nativeBack,array $nativeVideos,string $type,int $id,int $season,int $episode,string $mediaTitle,string $episodeTitle=''): array {
    $poster=$nativeRoute?gv_catalog_poster($meta['poster']??''):gv_image($details['poster_path']??null,'w185');
    $image=$nativeRoute?gv_catalog_poster($meta['background']??$meta['poster']??''):(gv_image($selectedEpisode['still_path']??$details['backdrop_path']??null,'w780')?:gv_image($details['poster_path']??null));
    $facts=[];$date=gv_text($details['release_date']??$details['first_air_date']??$meta['year']??$meta['releaseInfo']??'');if(preg_match('/^[0-9]{4}/',$date,$m))$facts[]=$m[0];
    $genre=$details['genres'][0]??'';$genre=gv_text(is_array($genre)?($genre['name']??''):$genre);if($genre!=='')$facts[]=$genre;
    $watch=$nativeRoute?array_replace($nativeTarget,['view'=>'watch','video'=>$playId]):['view'=>'watch','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode];
    $back=$nativeRoute?(count($nativeVideos)>1?$nativeTarget:$nativeBack):['view'=>'title','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode];
    return ['event'=>'meta','title'=>gv_title($details),'mediaTitle'=>$mediaTitle,'poster'=>$poster,'backdrop'=>$nativeRoute?'':gv_image($details['backdrop_path']??null,'w1280'),'facts'=>$facts,'episode'=>$nativeRoute?$episodeTitle:($type==='tv'?'S'.$season.' E'.$episode:''),'episodeLine'=>!$nativeRoute&&$type==='tv'?'Season '.$season.' · Episode '.$episode.' '.gv_text($selectedEpisode['name']??''):'',
        'key'=>$nativeRoute?'native:'.$catalogAddonId.':'.hash('sha256',json_encode([$nativeType,$nativeMetaId,$playId],JSON_INVALID_UTF8_SUBSTITUTE)):$type.':'.$id.($type==='tv'?':'.$season.':'.$episode:''),
        'watch'=>gv_url($watch),'back'=>gv_url($back),'backLabel'=>$nativeRoute?(count($nativeVideos)>1?(gv_live_type($nativeType)?'Back to streams':'Back to episodes'):'Back to category'):'Back to title','image'=>$image,'genres'=>implode(',',array_map('intval',array_column((array)($details['genres']??[]),'id'))),
        'runtimeSeconds'=>!$nativeRoute&&$type==='movie'?(int)round((gv_content_runtime($details['runtime']??null)??0)*60):0,
        'releaseYear'=>!$nativeRoute&&$type==='movie'?gv_content_year($details['release_date']??null):0];
}
function gv_streams(PDO $db,string $key,string $type,string $imdb,int $tmdb,int $season,int $episode,bool $diagnose=false,int $nativeAddon=0,string $nativeType='',string $nativeId='',string $mediaTitle='',bool $bot=false,bool $fast=false,?callable $progress=null,int $preferredAddonId=0,array $expected=[]): array {
    // Native playback and saved playlist links share this catalog-only fallback.
    if($nativeAddon&&gv_collection_card($nativeId))return [[],[]];
    if($nativeAddon&&gv_catalog_only(gv_catalog_profile($db,$nativeAddon))){
        if(!in_array($nativeType,['movie','series'],true))return [[],[]];
        $baseId=$nativeId;
        if($nativeType==='series'){
            if(!preg_match('/^(.+):([0-9]{1,3}):([1-9][0-9]{0,3})$/D',$nativeId,$parts))return [[],[]];
            [,$baseId,$season,$episode]=$parts;$season=(int)$season;$episode=(int)$episode;
        }
        [$type,$tmdb,$imdb]=gv_catalog_identity($db,$key,$nativeType,$baseId);
        if(!$tmdb&&$imdb==='')return [[],[]];
        if($tmdb&&!$imdb)try{$imdb=gv_imdb($db,$key,$type,$tmdb,[]);}catch(Throwable $ignored){}
        $nativeAddon=0;
    }
    $out=[];$warnings=[];$seen=[];$candidates=[];$prepared=[];$requests=[];$providers=[];$addonType=$nativeAddon?$nativeType:($type==='tv'?'series':'movie');
    $quality=gv_get($db,'quality','auto');
    $rows=$db->query('SELECT a.*,m.body AS catalog_body,m.updated_at AS catalog_updated FROM addons a LEFT JOIN addon_catalog_info m ON m.addon_id=a.id WHERE a.enabled=1 ORDER BY a.sort_order,a.id')->fetchAll();
    if($progress&&$fast)$rows=gc_provider_order($db,$rows,$addonType);
    $manifests=[];$metadata=[];$pending=[];$configHints=[];$sessions=[];$manifestCookies=[];$manifestMode=[];$streamSessions=[];$infos=[];
    if($nativeAddon&&!in_array($nativeAddon,array_map('intval',array_column($rows,'id')),true))return [[],[]];
    foreach($rows as $index=>$addon){
        if($nativeAddon&&(int)$addon['id']!==$nativeAddon&&!gv_extra_anime(json_decode($addon['catalog_body']??'[]',true)?:[],$addonType,$nativeId))continue;
        try{
            $manifest=gv_manifest_url(gv_open($addon['manifest_enc'],$key));
            $manifests[$index]=$manifest;
            $info=is_string($addon['catalog_body']??null)?json_decode($addon['catalog_body'],true):null;
            if(!is_array($info))$info=[];
            if(!isset($info['mediaTypes'])&&array_filter(array_column($info['catalogs']??[],'type'),'gv_live_type')){
                unset($info['streamIds']['series'],$info['streamIds']['movie']);
            }
            if(gv_catalog_only($info)&&(int)($addon['catalog_updated']??0)>time()-21600)continue;
            $infos[$index]=$info;
            $declaredTypes=$info['mediaTypes']??json_decode($addon['types'],true);
            if(!$nativeAddon&&is_array($declaredTypes)&&(array_filter($declaredTypes,'gv_live_type')||in_array('anime',$declaredTypes,true))&&!in_array($addonType,$declaredTypes,true)&&(int)($addon['catalog_updated']??0)>time()-21600)continue;
            $prefixes=$info['streamIds'][$addonType]??null;
            $profileReady=is_array($prefixes)&&$prefixes;
            $profileFresh=(int)($info['playbackManifestCheckedAt']??0)>time()-21600;
            $sessionRequired=!empty($info['manifestSessionRequired']);
            // Every provider lookup gets a private in-memory cookie jar. Some
            // add-ons establish media cookies on the stream response rather
            // than on manifest.json, including when capability data is cached.
            $share=curl_share_init();
            if(!$share||!curl_share_setopt($share,CURLSHOPT_SHARE,CURL_LOCK_DATA_COOKIE)){
                if(is_object($share)||is_resource($share))curl_share_close($share);
                throw new GvError('Unable to initialize the add-on HTTP session.');
            }
            $sessions[$index]=$share;
            if(isset($info['subtitleIds'])&&$profileFresh&&!$sessionRequired&&($nativeAddon?$fast:$profileReady)){
                $metadata[$index]=$nativeAddon?['*']:$prefixes;
                $configHints[$index]=!empty($info['configurable'])||!empty($info['configurationRequired']);
                $manifestCookies[$index]=0;$manifestMode[$index]='cached capability profile';
                continue;
            }
            // A manifest is fetched on the first play, every six hours, or when
            // the provider proved that its manifest response establishes cookies.
            // Cookies remain request-scoped and isolated per add-on.
            $pending[$index]=$manifest;
        }catch(Throwable $e){$warnings[]=$addon['name'].': '.($e instanceof GvError?$e->getMessage():'Source configuration unavailable.');}
    }
    $acceptManifest=static function(array $response)use(&$manifestCookies,&$manifestMode,&$warnings,&$metadata,&$configHints,&$infos,$rows,$nativeAddon,$addonType,$db): void {
        [$index,$manifest,$error]=$response;
        $manifestCookies[$index]=$response[3]??0;
        $manifestMode[$index]='live manifest, cookies retained: '.$manifestCookies[$index];
        if($error!==null){
            $warnings[]=$rows[$index]['name'].': Manifest refresh: '.$error;
            $cached=$infos[$index]['streamIds'][$addonType]??null;
            if($nativeAddon||(is_array($cached)&&$cached)){
                $metadata[$index]=$nativeAddon?['*']:$cached;
                $configHints[$index]=!empty($infos[$index]['configurable'])||!empty($infos[$index]['configurationRequired']);
                $manifestMode[$index]='stale cached capability profile';
            }
            return;
        }
        $info=gv_manifest_catalog_info($manifest);
        if(is_array($infos[$index]['preferredStreamId']??null))$info['preferredStreamId']=$infos[$index]['preferredStreamId'];
        $info['playbackManifestCheckedAt']=time();
        $info['manifestSessionRequired']=$manifestCookies[$index]>0;
        $infos[$index]=$info;
        $metadata[$index]=$info['streamIds'][$addonType]??['tt'];
        $configHints[$index]=!empty($info['configurable'])||!empty($info['configurationRequired']);
        try{gv_store_catalog_info($db,(int)$rows[$index]['id'],$info);}catch(Throwable $e){/* Playback does not depend on saving the cache. */}
    };
    $identities=static function($index,$prefixes)use($nativeAddon,$nativeId,$imdb,$tmdb,$rows,&$warnings,&$infos,$addonType): array {
        if(gv_catalog_only($infos[$index]??[]))return [];
        $streamTypes=$infos[$index]['streamTypes']??[];
        if(!$nativeAddon&&$streamTypes&&!in_array('*',$streamTypes,true)&&!in_array($addonType,$streamTypes,true))return [];
        $types=$infos[$index]['mediaTypes']??[];
        if(!$nativeAddon&&(array_filter($types,'gv_live_type')||in_array('anime',$types,true))&&!in_array($addonType,$types,true))return [];
        if($nativeAddon&&(int)$rows[$index]['id']!==$nativeAddon&&!gv_extra_anime($infos[$index],$addonType,$nativeId))return [];
        $ids=$nativeAddon?['native'=>$nativeId]:gv_deeplink_ids($prefixes,$imdb,$tmdb);
        $name=$rows[$index]['name'];
        if(!$ids){$warnings[]=$name.': No matching IMDb or TMDB identifier for the declared stream prefixes.';return [];}
        $preferred=gv_scalar($infos[$index]['preferredStreamId'][$addonType]??'',16);
        if(isset($ids[$preferred]))$ids=[$preferred=>$ids[$preferred]]+$ids;
        return $ids;
    };
    $preferences=[];
    if($progress&&$preferredAddonId&&!$nativeAddon){
        // A last-working provider is a scheduling hint only. Keep the original
        // ranking, all other providers, and every existing validation step.
        foreach($rows as $index=>$row){
            if((int)$row['id']!==$preferredAddonId)continue;
            if(isset($pending[$index]))$pending=[$index=>$pending[$index]]+$pending;
            if(isset($metadata[$index]))$metadata=[$index=>$metadata[$index]]+$metadata;
            break;
        }
    }
    if($bot){
        // A completed manifest can enqueue its stream immediately, even while
        // other manifests are loading. Each provider retains its own cookie jar.
        $jobs=new SplQueue();$remaining=[];$kinds=[];$videoIds=[];
        $queueStream=static function(int $index)use($jobs,&$remaining,&$kinds,&$videoIds,$manifests,$nativeAddon,$addonType,$season,$episode): void {
            if(empty($remaining[$index]))return;
            $kind=array_key_first($remaining[$index]);$id=$remaining[$index][$kind];
            unset($remaining[$index][$kind]);$kinds[$index]=$kind;
            $id=$nativeAddon?str_replace('%3A',':',rawurlencode($id)):$id.($addonType==='series'?':'.$season.':'.$episode:'');
            $videoIds[$index]=$id;
            $base=substr($manifests[$index],0,-strlen('/manifest.json'));
            $jobs->unshift([$index,$base.'/stream/'.$addonType.'/'.$id.'.json',GV_STREAM_TIMEOUT]);
        };
        foreach($pending as $index=>$url)$jobs->enqueue([$index,$url,15]);
        foreach(array_reverse($metadata,true) as $index=>$prefixes){
            $remaining[$index]=$identities($index,$prefixes);$queueStream($index);
        }
        foreach(gv_stream_batch([],GV_STREAM_TIMEOUT,$diagnose,$sessions,$jobs) as $response){
            [$index,$data,$error]=$response;
            if(!isset($kinds[$index])){
                $acceptManifest($response);
                if(isset($metadata[$index])){
                    $remaining[$index]=$identities($index,$metadata[$index]);$queueStream($index);
                }
                continue;
            }
            $name=$rows[$index]['name'];$local=[];
            if($error!==null)$warnings[]=$name.': '.$error;
            else{
                [$local,$summary]=gv_candidates_from_stream_response($data,$name,$name,$index,$quality,$expected);
                gv_caption_sources($local,$rows[$index],$infos[$index],$addonType,$videoIds[$index],$key);
                $warnings[]=$summary;
            }
            $cookies=gv_media_shared_cookies($sessions[$index]);
            foreach(array_slice($local,0,80) as $candidate){
                $candidates[]=$candidate;
                // Retain one backup only when it costs no extra host lookup.
                if($out&&($candidate['host']!==$winnerHost||$candidate['url']===$out[0]['url']))continue;
                if(!str_contains($candidate['language'],'English')||!gv_bot_supported($candidate))continue;
                // Do not cancel the other requests until the host and protected
                // ticket are usable. Do not consume a signed URL with a HEAD.
                try{
                    gv_public_ip($candidate['host']);
                    $ticket=gv_media_ticket($candidate['url'],$candidate['mime'],$candidate['proxyHeaders'],$cookies,time()+14400,$key,true,$mediaTitle);
                    $candidate['externalUrl']=gv_media_url($ticket,true,$mediaTitle);
                    $candidate['downloadUrl']=gv_media_url($ticket).'&download=1';
                }catch(Throwable $e){continue;}
                $candidate['externalError']='';$candidate['directAllowed']=false;
                $candidate['playbackUrl']=$candidate['externalUrl'];
                $winnerHost=$candidate['host'];
                unset($candidate['host'],$candidate['proxyHeaders']);
                $out[]=$candidate;$preferences[$index]=$kinds[$index];
                if(count($out)===2)break;
            }
            if($out)break;
            $queueStream($index);
        }
    }elseif($fast||$progress){
        // Browser watch only: start each provider's stream as soon as its own
        // manifest is available. Keep ranking and fallback IDs, but do not
        // hold playback behind unrelated slow providers after a viable result.
        $jobs=new SplQueue();$remaining=[];$kinds=[];$fallbackUsed=[];$videoIds=[];$settle=null;
        $queueStream=static function(int $index)use($jobs,&$remaining,&$kinds,&$videoIds,$manifests,$nativeAddon,$addonType,$season,$episode): void {
            if(empty($remaining[$index]))return;
            $kind=array_key_first($remaining[$index]);$id=$remaining[$index][$kind];
            unset($remaining[$index][$kind]);$kinds[$index]=$kind;
            $id=$nativeAddon?str_replace('%3A',':',rawurlencode($id)):$id.($addonType==='series'?':'.$season.':'.$episode:'');
            $videoIds[$index]=$id;
            $base=substr($manifests[$index],0,-strlen('/manifest.json'));
            $jobs->unshift([$index,$base.'/stream/'.$addonType.'/'.$id.'.json',GV_STREAM_TIMEOUT]);
        };
        foreach($pending as $index=>$url)$jobs->enqueue([$index,$url,15]);
        foreach(array_reverse($metadata,true) as $index=>$prefixes){$remaining[$index]=$identities($index,$prefixes);$queueStream($index);}
        $warmEnd=microtime(true)+8;
        $stop=static function()use(&$settle,$progress,$warmEnd):bool{
            if(!empty($GLOBALS['warming'])&&(!empty($GLOBALS['warmReady'])||microtime(true)>=$warmEnd))return true;
            return $progress?connection_aborted()!==0:($settle!==null&&microtime(true)>=$settle);};
        foreach(gv_stream_batch([],GV_STREAM_TIMEOUT,$diagnose,$sessions,$jobs,$stop) as $response){
            [$index,$data,$error]=$response;
            if(!isset($kinds[$index])){
                $acceptManifest($response);
                if(isset($metadata[$index])){$remaining[$index]=$identities($index,$metadata[$index]);$queueStream($index);}
                continue;
            }
            $kind=$kinds[$index];$name=$rows[$index]['name'];
            $diagnostic=$name.' ('.strtoupper($kind).(!empty($fallbackUsed[$index])?' fallback':'').')';
            if($diagnose)$diagnostic.=' GET /stream/'.$addonType.'/'.$videoIds[$index].'.json ('.($manifestMode[$index]??'manifest profile unavailable').')';
            $local=[];
            if($error!==null){
                if($diagnose&&str_starts_with($error,'Provider returned HTTP 400.')&&!empty($configHints[$index]))$error.=' Check the provider-issued configured manifest URL.';
                $warnings[]=$diagnostic.': '.$error;
            }else{
                [$local,$summary]=gv_candidates_from_stream_response($data,$name,$diagnostic,$index,$quality,$expected);
                gv_caption_sources($local,$rows[$index],$infos[$index],$addonType,$videoIds[$index],$key);$warnings[]=$summary;
                foreach(array_slice($local,0,80) as $candidate)$candidates[]=$candidate;
                if($local)$preferences[$index]=$kind;
            }
            if($progress&&isset($response[4]))gc_timing($db,(int)$rows[$index]['id'],$addonType,$response[4],$error!==null||(!$local&&empty($remaining[$index])));
            if($progress&&$local){
                $batch=[];$sent=0;$cookies=gv_media_shared_cookies($sessions[$index]);
                foreach(array_slice($local,0,80) as $candidate){
                    $digest=hash('sha256',$candidate['url']);
                    if(isset($prepared[$digest])){
                        if(($prepared[$digest]['matchStatus']??'native')==='unverified'&&$candidate['matchStatus']==='matched'){
                            $prepared[$digest]['matchStatus']='matched';
                            $prepared[$digest]['early']=str_contains($prepared[$digest]['language'],'English')&&gv_bot_supported($prepared[$digest]);
                            $progress([$prepared[$digest]]);
                        }
                        continue;
                    }
                    $ready=gv_browser_candidate($candidate,$cookies,$key,$mediaTitle,$warnings);
                    if(!$ready)continue;
                    $ready['early']=$candidate['matchStatus']!=='unverified'&&str_contains($candidate['language'],'English')&&gv_bot_supported($candidate);
                    $ready['providerId']=(int)$rows[$index]['id'];
                    $prepared[$digest]=$ready;$sent++;
                    if($ready['early']||$sent===1)$progress([$ready]);else $batch[]=$ready;
                    // Emit only a handful of the highest-ranked responses per
                    // provider; the final event includes the remaining list.
                    if($sent>=4||!empty($GLOBALS['warmReady']))break;
                }
                if($batch)$progress($batch);
            }
            if(!$progress&&$settle===null)foreach($local as $candidate){
                // Only shorten the search for an English, HLS/MP4/TS-compatible
                // candidate that passes the existing host/ticket validation.
                if(!str_contains($candidate['language'],'English')||!gv_bot_supported($candidate))continue;
                try{
                    gv_public_ip($candidate['host']);
                    gv_media_ticket($candidate['url'],$candidate['mime'],$candidate['proxyHeaders'],gv_media_shared_cookies($sessions[$index]),time()+14400,$key,true,$mediaTitle);
                    $settle=microtime(true)+0.35;break;
                }catch(Throwable $e){continue;}
            }
            if(!$local&&!empty($remaining[$index])){$fallbackUsed[$index]=true;$queueStream($index);}
        }
        if($settle!==null&&$stop())$warnings[]='Quick playback search completed.';
    }else{
        foreach(gv_stream_batch($pending,15,$diagnose,$sessions) as $response)$acceptManifest($response);
        $alternates=[];
        foreach($metadata as $index=>$prefixes){
            $ids=$identities($index,$prefixes);if(!$ids)continue;
            $name=$rows[$index]['name'];
            $base=substr($manifests[$index],0,-strlen('/manifest.json'));
            // Send one request first. For unrestricted/dual-ID manifests, a second
            // identity is tried only if the first produces no browser-ready stream.
            $kind=array_key_first($ids);$baseId=$ids[$kind];
            $id=$nativeAddon?str_replace('%3A',':',rawurlencode($baseId)):$baseId.($addonType==='series'?':'.$season.':'.$episode:'');
            $requestKey=$index.':'.$kind;
            $requests[$requestKey]=$base.'/stream/'.$addonType.'/'.$id.'.json';
            $providers[$requestKey]=[$name,$index,$kind,$id,$base];
            $alternates[$requestKey]=array_slice($ids,1,null,true);
            if(isset($sessions[$index]))$streamSessions[$requestKey]=$sessions[$index];
        }
        $fallbackRequests=[];$fallbackProviders=[];$fallbackSessions=[];
        foreach(array_chunk($requests,GV_ADDON_BATCH_SIZE,true) as $wave)foreach(gv_stream_batch($wave,GV_STREAM_TIMEOUT,$diagnose,$streamSessions) as [$requestKey,$data,$error]){
            [$name,$providerOrder,$kind,$videoId,$base]=$providers[$requestKey];
            $diagnostic=$name.' ('.strtoupper($kind).')';
            // The relative protocol endpoint is safe to show; the personalized
            // provider URL/prefix is not.
            if($diagnose)$diagnostic.=' GET /stream/'.$addonType.'/'.$videoId.'.json ('.($manifestMode[$providerOrder]??'manifest profile unavailable').')';
            if($error!==null){
                if($diagnose&&str_starts_with($error,'Provider returned HTTP 400.')&&!empty($configHints[$providerOrder]))$error.=' This add-on supports configuration; check that its provider-issued configured manifest URL is saved.';
                $warnings[]=$diagnostic.': '.$error;
                $local=[];
            }else{
                [$local,$summary]=gv_candidates_from_stream_response($data,$name,$diagnostic,$providerOrder,$quality,$expected);
                gv_caption_sources($local,$rows[$providerOrder],$infos[$providerOrder],$addonType,$videoId,$key);
                $warnings[]=$summary;
                foreach(array_slice($local,0,80) as $candidate)$candidates[]=$candidate;
                if($local)$preferences[$providerOrder]=$kind;
            }
            if(!$local&&($alternate=array_key_first($alternates[$requestKey]??[]))!==null){
                $baseId=$alternates[$requestKey][$alternate];
                $alternateId=$baseId.($addonType==='series'?':'.$season.':'.$episode:'');
                $fallbackKey=$providerOrder.':'.$alternate.':fallback';
                $fallbackRequests[$fallbackKey]=$base.'/stream/'.$addonType.'/'.$alternateId.'.json';
                $fallbackProviders[$fallbackKey]=[$name,$providerOrder,$alternate,$alternateId];
                if(isset($sessions[$providerOrder]))$fallbackSessions[$fallbackKey]=$sessions[$providerOrder];
            }
            unset($data,$local);
        }
        foreach(array_chunk($fallbackRequests,GV_ADDON_BATCH_SIZE,true) as $wave)foreach(gv_stream_batch($wave,GV_STREAM_TIMEOUT,$diagnose,$fallbackSessions) as [$requestKey,$data,$error]){
            [$name,$providerOrder,$kind,$videoId]=$fallbackProviders[$requestKey];
            $diagnostic=$name.' ('.strtoupper($kind).' fallback)';
            if($diagnose)$diagnostic.=' GET /stream/'.$addonType.'/'.$videoId.'.json';
            if($error!==null){
                if($diagnose&&str_starts_with($error,'Provider returned HTTP 400.')&&!empty($configHints[$providerOrder]))$error.=' This add-on supports configuration; check that its provider-issued configured manifest URL is saved.';
                $warnings[]=$diagnostic.': '.$error;continue;
            }
            [$local,$summary]=gv_candidates_from_stream_response($data,$name,$diagnostic,$providerOrder,$quality,$expected);
            gv_caption_sources($local,$rows[$providerOrder],$infos[$providerOrder],$addonType,$videoId,$key);
            $warnings[]=$summary;
            foreach(array_slice($local,0,80) as $candidate)$candidates[]=$candidate;
            if($local)$preferences[$providerOrder]=$kind;
            unset($data,$local);
        }
    }
    foreach($preferences as $index=>$kind){
        if($nativeAddon)continue;
        $current=$infos[$index]??[];
        if(!is_array($current))$current=[];
        $preferred=is_array($current['preferredStreamId']??null)?$current['preferredStreamId']:[];
        if(($preferred[$addonType]??'')===$kind)continue;
        $preferred[$addonType]=$kind;$current['preferredStreamId']=$preferred;$infos[$index]=$current;
        try{gv_store_catalog_info($db,(int)$rows[$index]['id'],$current);}catch(Throwable $e){/* Playback does not depend on learning the preferred ID. */}
    }
    $providerCookies=[];
    foreach($sessions as $index=>$share){
        if(!$out)$providerCookies[$index]=gv_media_shared_cookies($share);
        if(is_object($share)||is_resource($share))curl_share_close($share);
    }
    if($out)return [$out,$warnings];
    if(!empty($GLOBALS['warming']))return [[],[]];
    usort($candidates,static fn($a,$b)=>gv_stream_order($a,$b,$quality));
    foreach($candidates as $candidate){
        $digest=hash('sha256',$candidate['url']);if(isset($seen[$digest]))continue;
        $ready=$prepared[$digest]??gv_browser_candidate($candidate,$providerCookies[$candidate['providerOrder']]??[],$key,$mediaTitle,$warnings);
        if($ready&&$candidate['matchStatus']==='matched')$ready['matchStatus']='matched';
        if(!$ready)continue;$seen[$digest]=true;$candidate=$ready;
        $candidate['providerId']=(int)($rows[$candidate['providerOrder']]['id']??0);
        $out[]=$candidate;if(count($out)>=80)break;
    }
    return [$out,$warnings];
}

function gv_index_item(PDO $db,array $target,string $title,string $group,string $poster=''): void {
    try {
        $json=json_encode($target,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        $db->prepare('INSERT INTO vod_export_index VALUES(?,?,?,?,?,?,?) ON CONFLICT(identity) DO UPDATE SET title=excluded.title,category=excluded.category,poster=excluded.poster,updated=excluded.updated')->execute([hash('sha256',$json),$json,$title,$group,$poster,(int)($target['addon']??0),time()]);
    } catch(Throwable $e) { error_log('[GameChanger] VOD index write failed'); }
}
function gv_index_tmdb_safe(PDO $db,string $path,array $data): void {
    try { gv_index_tmdb($db,$path,$data); }
    catch(Throwable $e) { gv_catalog_diagnostic($db,$e,0,'tmdb-index:'.$path); }
}
function gv_index_tmdb(PDO $db,string $path,array $data): void {
    if(preg_match('~^/tv/(\d+)/season/(\d+)$~D',$path,$m)){
        $id=(int)$m[1];$sn=(int)$m[2];$name=gv_get($db,'vod_series_title_'.$id,'Series '.$id);
        foreach($data['episodes']??[] as $ep)if(is_array($ep)&&!empty($ep['episode_number']))gv_index_item($db,['type'=>'tv','id'=>$id,'season'=>$sn,'episode'=>(int)$ep['episode_number']],$name.sprintf(' - S%02dE%02d',$sn,$ep['episode_number']).' - '.($ep['name']??''),'Series',gv_image($ep['still_path']??''));
        return;
    }
    $items=$data['results']??[$data];
    foreach($items as $item){
        if(!is_array($item)||empty($item['id'])||!empty($item['adult']))continue;
        $type=$item['media_type']??(isset($item['first_air_date'])?'tv':(isset($item['release_date'])?'movie':''));
        if($type==='movie')gv_index_item($db,['type'=>'movie','id'=>(int)$item['id']],gv_title($item),'Movies',gv_image($item['poster_path']??''));
        elseif($type==='tv')try{gv_set($db,'vod_series_title_'.(int)$item['id'],gv_title($item));}catch(Throwable $e){}
    }
}
function gv_index_native(PDO $db,int $aid,string $type,string $id,array $meta,string $title,string $group,string $poster): void {
    if(gv_collection_card($id)||gv_live_type($type)||!empty($meta['adult'])||!empty($meta['isAdult']))return;
    $videos=$meta['videos']??[];
    if(!$videos&&$type!=='series'&&$type!=='tv')gv_index_item($db,['addon'=>$aid,'type'=>$type,'id'=>$id],$title,$group,$poster);
    foreach($videos as $v)if(is_array($v)&&!empty($v['id'])&&empty($v['adult'])&&empty($v['isAdult']))gv_index_item($db,['addon'=>$aid,'type'=>$type,'id'=>$v['id']],$title.' - '.($v['title']??$v['name']??$v['id']),$group,$poster);
}
// Full catalog synchronization. Admin-driven, resumable, no cron or daemon.
function gv_sync_enqueue(PDO $db,int $aid,string $kind,array $payload): void {
    $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    $identity=hash('sha256',$aid.'|'.$kind.'|'.$json);
    $db->prepare("INSERT OR IGNORE INTO vod_sync_jobs(identity,addon_id,kind,payload,state) VALUES(?,?,?,?,'pending')")->execute([$identity,$aid,$kind,$json]);
}
function gv_sync_status(PDO $db): array {
    $counts=['pending'=>0,'done'=>0,'failed'=>0,'limited'=>0];
    foreach($db->query('SELECT state,COUNT(*) AS n FROM vod_sync_jobs GROUP BY state') as $row)$counts[$row['state']]=(int)$row['n'];
    $total=array_sum($counts);
    $index=(int)$db->query('SELECT COUNT(*) FROM vod_export_index i WHERE i.addon_id=0 OR EXISTS (SELECT 1 FROM addons a WHERE a.id=i.addon_id AND a.enabled=1)')->fetchColumn();
    $start=(int)gv_get($db,'vod_sync_started','0');
    $finish=(int)gv_get($db,'vod_sync_finished','0');
    $interval=(int)gv_get($db,'vod_sync_interval','21600');
    return ['state'=>gv_get($db,'vod_sync_state','idle'),'auto'=>gv_get($db,'vod_sync_auto','0')==='1','interval'=>$interval,'started'=>$start,'finished'=>$finish,'next'=>$finish?$finish+$interval:0,'total'=>$total,'pending'=>$counts['pending'],'done'=>$counts['done'],'failed'=>$counts['failed'],'limited'=>$counts['limited'],'indexed'=>$index,'recent'=>$db->query("SELECT j.kind,j.state,j.detail,COALESCE(a.name,'Removed add-on') AS addon FROM vod_sync_jobs j LEFT JOIN addons a ON a.id=j.addon_id WHERE j.state IN ('failed','limited') ORDER BY j.id DESC LIMIT 8")->fetchAll()];
}
function gv_sync_start(PDO $db): void {
    $db->beginTransaction();
    try{
        $db->exec('DELETE FROM vod_sync_jobs');
        foreach($db->query('SELECT id FROM addons WHERE enabled=1 ORDER BY sort_order,id')->fetchAll() as $a)gv_sync_enqueue($db,(int)$a['id'],'manifest',[]);
        gv_set($db,'vod_sync_state','running');
        gv_set($db,'vod_sync_started',(string)time());
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
// Enumerate finite required filters; include optional finite filters individually
// to discover catalogs which expose additional items through category options.
function gv_sync_variants(array $d): array {
    $required=[[]];$optional=[];$limited=false;
    foreach($d['extras']??[] as $e){
        $name=$e['name'];if($name==='skip')continue;
        $options=$e['options']??[];
        if(!empty($e['required'])){
            if(!$options)return [[],true];
            $next=[];
            foreach($required as $base)foreach($options as $v){
                if(count($next)>=250){$limited=true;break 2;}
                $next[]=$base+[$name=>(string)$v];
            }
            $required=$next;
        }elseif($name!=='search'&&$options)$optional[$name]=$options;
    }
    $all=$required;
    foreach($required as $base)foreach($optional as $name=>$options)foreach($options as $v){
        if(count($all)>=250){$limited=true;break 3;}
        $all[]=$base+[$name=>(string)$v];
    }
    foreach($all as &$v)ksort($v);unset($v);
    return [$all,$limited];
}
function gv_sync_index_item(PDO $db,array $target,string $title,string $group,string $poster=''): void {
    $json=json_encode($target,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    $db->prepare('INSERT INTO vod_export_index VALUES(?,?,?,?,?,?,?) ON CONFLICT(identity) DO UPDATE SET title=excluded.title,category=excluded.category,poster=excluded.poster,updated=excluded.updated')->execute([hash('sha256',$json),$json,$title,$group,$poster,(int)$target['addon'],time()]);
}
function gv_sync_index_videos(PDO $db,int $aid,string $type,string $id,array $meta,string $title,string $group,string $poster): int {
    if(gv_collection_card($id)||gv_live_type($type)||!empty($meta['adult'])||!empty($meta['isAdult']))return 0;
    $videos=is_array($meta['videos']??null)?$meta['videos']:[];
    if(!$videos&&$type!=='series'&&$type!=='tv'){
        gv_sync_index_item($db,['addon'=>$aid,'type'=>$type,'id'=>$id],$title,$group,$poster);return 1;
    }
    $count=0;
    foreach($videos as $v){
        if(!is_array($v)||!empty($v['adult'])||!empty($v['isAdult']))continue;
        $vid=gv_scalar($v['id']??'',512);if($vid==='')continue;
        $label=gv_text($v['title']??$v['name']??$vid,220);
        if(isset($v['season'],$v['episode'])&&is_numeric($v['season'])&&is_numeric($v['episode']))$label=sprintf('S%02dE%02d - ',(int)$v['season'],(int)$v['episode']).$label;
        gv_sync_index_item($db,['addon'=>$aid,'type'=>$type,'id'=>$vid],$title.' - '.$label,$group,$poster);$count++;
    }
    return $count;
}
function gv_sync_job(PDO $db,string $key,array $job): array {
    $aid=(int)$job['addon_id'];
    $q=$db->prepare('SELECT * FROM addons WHERE id=? AND enabled=1');$q->execute([$aid]);$a=$q->fetch();$q->closeCursor();
    if(!$a)return ['limited','Add-on removed or disabled during synchronization.'];
    $p=json_decode($job['payload'],true,512,JSON_THROW_ON_ERROR);
    $manifest=gv_manifest_url(gv_open($a['manifest_enc'],$key));
    $base=substr($manifest,0,-strlen('/manifest.json'));
    if($job['kind']==='manifest'){
        $data=gv_http_json($manifest,[],12,null);$info=gv_manifest_catalog_info($data);
        $db->beginTransaction();
        try{
            // Preserve stream capability/session fields already discovered by playback.
            $q=$db->prepare('SELECT body FROM addon_catalog_info WHERE addon_id=?');$q->execute([$aid]);$old=json_decode((string)$q->fetchColumn(),true);$q->closeCursor();
            if(is_array($old))foreach(['preferredStreamId','playbackManifestCheckedAt','manifestSessionRequired'] as $field)if(array_key_exists($field,$old))$info[$field]=$old[$field];
            gv_store_catalog_info($db,$aid,$info);
            $n=0;$limited=false;$skipped=0;
            foreach($info['catalogs'] as $d){
                if(gv_live_type($d['type']))continue;
                [$variants,$partial]=gv_sync_variants($d);$limited=$limited||$partial;if(!$variants)$skipped++;
                $canSkip=in_array('skip',array_column($d['extras'],'name'),true);
                $skipRequired=false;foreach($d['extras'] as $x)if($x['name']==='skip'&&!empty($x['required']))$skipRequired=true;
                foreach($variants as $extra){
                    if($n>=10000){$limited=true;break 2;}
                    gv_sync_enqueue($db,$aid,'catalog',['catalog'=>$d['id'],'name'=>$d['name'],'type'=>$d['type'],'extra'=>$extra,'canSkip'=>$canSkip,'skipRequired'=>$skipRequired,'skip'=>0,'previous'=>'']);$n++;
                }
            }
            $db->commit();
            if(!$n)return ['limited','No enumerable supported catalogs exposed by this add-on.'];
            return $limited?['limited','Some filter combinations require manual input or exceed the safety limit.']:['done',''];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    if($job['kind']==='catalog'){
        $extra=$p['extra'];$skip=(int)$p['skip'];
        if($skip>0||$p['skipRequired'])$extra['skip']=(string)$skip;
        $suffix=$extra?'/'.http_build_query($extra,'','&',PHP_QUERY_RFC3986):'';
        $data=gv_http_json($base.'/catalog/'.rawurlencode($p['type']).'/'.rawurlencode($p['catalog']).$suffix.'.json',[],12,null);
        if(!is_array($data['metas']??null))throw new GvError('Unexpected provider response.');
        $metas=$data['metas'];$count=count($metas);
        if(!$count)return ['done',''];
        $ids=[];foreach($metas as $m)if(is_array($m)&&is_string($m['id']??null))$ids[]=$m['id'];sort($ids,SORT_STRING);
        $fingerprint=hash('sha256',json_encode($ids,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        if($skip>0&&$fingerprint===$p['previous'])return ['limited','Provider repeated the previous catalog page; stopped pagination.'];
        $tiles=[];
        foreach($metas as $m){
            if(!is_array($m)||!empty($m['adult'])||!empty($m['isAdult']))continue;
            if(is_string($m['type']??null)&&$m['type']!==$p['type']&&!($p['type']==='series'&&$m['type']==='tv'))continue;
            $id=gv_scalar($m['id']??'',512);if($id===''||gv_collection_card($id))continue;
            $tiles[$id]=['title'=>gv_text($m['name']??$m['title']??$id,220),'poster'=>gv_catalog_poster($m['poster']??''),'videos'=>is_array($m['videos']??null)?$m['videos']:[]];
        }
        $group=$a['name'].' - '.$p['name'];
        $db->beginTransaction();
        try{
            foreach($tiles as $id=>$tile){
                $id=(string)$id;
                if($p['type']==='series'){
                    // Job identity contains only the title ID/type, deduplicating
                    // a series found in multiple catalogs and filter variants.
                    if($tile['videos'])gv_sync_index_videos($db,$aid,$p['type'],$id,['videos'=>$tile['videos']],$tile['title'],$group,$tile['poster']);
                    gv_sync_enqueue($db,$aid,'meta',['type'=>$p['type'],'id'=>$id]);
                }else gv_sync_index_videos($db,$aid,$p['type'],$id,['videos'=>$tile['videos']],$tile['title'],$group,$tile['poster']);
            }
            $next=$skip+$count;
            if($p['canSkip']&&$next<=50000){$p['skip']=$next;$p['previous']=$fingerprint;gv_sync_enqueue($db,$aid,'catalog',$p);}
            $db->commit();
            if($p['canSkip']&&$next>50000)return ['limited','Catalog pagination reached the existing 50,000-offset safety limit.'];
            return ['done',''];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    if($job['kind']==='meta'){
        $data=gv_http_json($base.'/meta/'.rawurlencode($p['type']).'/'.rawurlencode($p['id']).'.json',[],12,null);
        if(!is_array($data['meta']??null)||!$data['meta'])throw new GvError('Unexpected provider response.');
        $m=$data['meta'];
        $poster=gv_catalog_poster($m['poster']??'');
        $title=gv_text($m['name']??$m['title']??$p['id'],220);
        $db->beginTransaction();
        try{
            $n=gv_sync_index_videos($db,$aid,$p['type'],$p['id'],$m,$title,$a['name'],$poster);
            $db->commit();
            return $n||!empty($m['adult'])||!empty($m['isAdult'])?['done','']:['limited','Series metadata did not expose individual episode IDs.'];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    return ['failed','Unknown synchronization job.'];
}
function gv_sync_tick(PDO $db,string $key): void {
    $s=gv_sync_status($db);
    if($s['state']!=='running'){
        if($s['state']!=='paused'&&$s['auto']&&(!$s['finished']||time()>=$s['next']))gv_sync_start($db);
        else return;
    }
    $q=$db->prepare("SELECT * FROM vod_sync_jobs WHERE state='pending' AND ready_at<=? ORDER BY CASE kind WHEN 'manifest' THEN 0 WHEN 'catalog' THEN 1 ELSE 2 END,id LIMIT 1");$q->execute([time()]);$job=$q->fetch();$q->closeCursor();
    if($job){
        try{
            [$state,$detail]=gv_sync_job($db,$key,$job);
            $db->prepare('UPDATE vod_sync_jobs SET state=?,detail=? WHERE id=?')->execute([$state,$detail,(int)$job['id']]);
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            $ref=gv_catalog_diagnostic($db,$e,(int)$job['addon_id'],'sync:'.$job['identity']);
            $attempt=(int)$job['attempts']+1;
            $db->prepare('UPDATE vod_sync_jobs SET state=?,attempts=?,ready_at=?,detail=? WHERE id=?')->execute([$attempt>=3?'failed':'pending',$attempt,time()+min(60,5*$attempt),'Provider/index failure. Diagnostic: '.$ref,(int)$job['id']]);
        }
    }
    if(!(int)$db->query("SELECT COUNT(*) FROM vod_sync_jobs WHERE state='pending'")->fetchColumn()){
        gv_set($db,'vod_sync_finished',(string)time());gv_set($db,'vod_sync_state','complete');
    }
}
function gv_sync_api(PDO $db,string $key,string $dbPath,bool $admin,bool $installed): never {
    header('Content-Type: application/json; charset=utf-8');
    $lock=null;
    try{
        gv_secure_admin();gv_check_csrf();
        if(!$installed||!$admin||!defined('GV_ADMIN_ENTRY'))throw new GvError('Administrator sign-in required.');
        $cmd=gv_scalar($_POST['command']??'',20);
        if(!in_array($cmd,['status','start','pause','configure','tick'],true))throw new GvError('Invalid synchronization command.');
        session_write_close();
        $lock=fopen($dbPath.'.sync.lock','c');
        if(!$lock)throw new GvError('Unable to open synchronization lock.');
        if(!flock($lock,LOCK_EX|LOCK_NB)){echo json_encode(['ok'=>true,'busy'=>true,'status'=>gv_sync_status($db)],JSON_THROW_ON_ERROR);exit;}
        if($cmd==='start'){
            $state=gv_get($db,'vod_sync_state','idle');
            if($state==='paused')gv_set($db,'vod_sync_state','running');
            elseif($state!=='running')gv_sync_start($db);
        }elseif($cmd==='pause')gv_set($db,'vod_sync_state','paused');
        elseif($cmd==='configure'){
            $interval=gv_int($_POST['interval']??'',3600,86400,21600);
            gv_set($db,'vod_sync_auto',($_POST['auto']??'')==='1'?'1':'0');
            gv_set($db,'vod_sync_interval',(string)$interval);
        }elseif($cmd==='tick')gv_sync_tick($db,$key);
        echo json_encode(['ok'=>true,'status'=>gv_sync_status($db)],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    }catch(Throwable $e){
        http_response_code($admin?400:403);
        echo json_encode(['ok'=>false,'error'=>$e instanceof GvError?$e->getMessage():'Synchronization request failed. Check the server logs.'],JSON_INVALID_UTF8_SUBSTITUTE);
    }finally{if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}}
    exit;
}

function gv_export_m3u(PDO $db,string $key): never {
    session_write_close();
    $clean=static fn($v)=>str_replace(["\r","\n",'"'],[' ',' ',"'"],$v);
    $last='';
    header('Content-Type: audio/x-mpegurl; charset=utf-8');
    header('Content-Disposition: attachment; filename="Complete-VOD.m3u"');
    echo "#EXTM3U\n";
    do {
        $q=$db->prepare('SELECT i.* FROM vod_export_index i WHERE i.identity>? AND (i.addon_id=0 OR EXISTS (SELECT 1 FROM addons a WHERE a.id=i.addon_id AND a.enabled=1)) ORDER BY i.identity LIMIT 250');
        $q->execute([$last]);$rows=$q->fetchAll();$q->closeCursor();
        foreach($rows as $row){
            $last=$row['identity'];
            $target=json_decode($row['target'],true,512,JSON_THROW_ON_ERROR);$target['title']=$row['title'];
            if(!empty($target['addon'])&&gv_collection_card((string)($target['id']??'')))continue;
            $ticket=gv_b64url_encode(gv_seal(json_encode($target,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),$key));
            $url=gv_media_url($ticket,true,$row['title'],'vod');
            echo '#EXTINF:-1 tvg-name="'.$clean($row['title']).'" tvg-logo="'.$clean($row['poster']).'" group-title="'.$clean($row['category']).'",'.$clean($row['title'])."\n#EXTVLCOPT:meta-title=".$clean($row['title'])."\n".$url."\n";
        }
    } while(count($rows)===250&&!connection_aborted());
    exit;
}
function gv_export_resolve(PDO $db,string $key): never {
    try{
        $raw=gv_b64url_decode(gv_scalar($_GET['vod']??'',8000));if($raw===false)throw new GvError('Invalid playlist link.');
        $t=json_decode(gv_open($raw,$key),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($t))throw new GvError('Invalid playlist link.');
        if(!empty($t['addon'])){[$streams]=gv_streams($db,$key,'movie','',0,1,1,false,(int)$t['addon'],$t['type'],$t['id'],(string)($t['title']??''));}
        else{$type=$t['type'];if(!in_array($type,['movie','tv'],true))throw new GvError('Invalid media type.');$id=(int)$t['id'];$d=gv_tmdb($db,$key,'/'.$type.'/'.$id,['append_to_response'=>'external_ids']);if(!empty($d['adult']))throw new GvError('Unavailable title.');$imdb=gv_imdb($db,$key,$type,$id,$d);$sNum=(int)($t['season']??1);$eNum=(int)($t['episode']??1);[$streams]=gv_streams($db,$key,$type,$imdb,$id,$sNum,$eNum,false,0,'','',(string)($t['title']??gv_title($d)),false,false,null,0,gv_content_expected($d,$type,$id,$imdb,$sNum,$eNum));}
        foreach($streams as $s)if(!empty($s['externalUrl'])){parse_str(parse_url($s['externalUrl'],PHP_URL_QUERY),$q);$_GET['ticket']=$q['ticket'];gv_media_serve($key);}
        gv_media_fail(404,'No compatible stream currently available.');
    }catch(Throwable $e){gv_media_fail(502,'Playlist media resolution failed.');}
}


/* Space Grotesk lettering outlines
Copyright 2020 The Space Grotesk Project Authors (https://github.com/floriankarsten/space-grotesk)

This Font Software is licensed under the SIL Open Font License, Version 1.1.
This license is copied below, and is also available with a FAQ at:
http://scripts.sil.org/OFL


-----------------------------------------------------------
SIL OPEN FONT LICENSE Version 1.1 - 26 February 2007
-----------------------------------------------------------

PREAMBLE
The goals of the Open Font License (OFL) are to stimulate worldwide
development of collaborative font projects, to support the font creation
efforts of academic and linguistic communities, and to provide a free and
open framework in which fonts may be shared and improved in partnership
with others.

The OFL allows the licensed fonts to be used, studied, modified and
redistributed freely as long as they are not sold by themselves. The
fonts, including any derivative works, can be bundled, embedded, 
redistributed and/or sold with any software provided that any reserved
names are not used by derivative works. The fonts and derivatives,
however, cannot be released under any other type of license. The
requirement for fonts to remain under this license does not apply
to any document created using the fonts or their derivatives.

DEFINITIONS
"Font Software" refers to the set of files released by the Copyright
Holder(s) under this license and clearly marked as such. This may
include source files, build scripts and documentation.

"Reserved Font Name" refers to any names specified as such after the
copyright statement(s).

"Original Version" refers to the collection of Font Software components as
distributed by the Copyright Holder(s).

"Modified Version" refers to any derivative made by adding to, deleting,
or substituting -- in part or in whole -- any of the components of the
Original Version, by changing formats or by porting the Font Software to a
new environment.

"Author" refers to any designer, engineer, programmer, technical
writer or other person who contributed to the Font Software.

PERMISSION & CONDITIONS
Permission is hereby granted, free of charge, to any person obtaining
a copy of the Font Software, to use, study, copy, merge, embed, modify,
redistribute, and sell modified and unmodified copies of the Font
Software, subject to the following conditions:

1) Neither the Font Software nor any of its individual components,
in Original or Modified Versions, may be sold by itself.

2) Original or Modified Versions of the Font Software may be bundled,
redistributed and/or sold with any software, provided that each copy
contains the above copyright notice and this license. These can be
included either as stand-alone text files, human-readable headers or
in the appropriate machine-readable metadata fields within text or
binary files as long as those fields can be easily viewed by the user.

3) No Modified Version of the Font Software may use the Reserved Font
Name(s) unless explicit written permission is granted by the corresponding
Copyright Holder. This restriction only applies to the primary font name as
presented to the users.

4) The name(s) of the Copyright Holder(s) or the Author(s) of the Font
Software shall not be used to promote, endorse or advertise any
Modified Version, except to acknowledge the contribution(s) of the
Copyright Holder(s) and the Author(s) or with their explicit written
permission.

5) The Font Software, modified or unmodified, in part or in whole,
must be distributed entirely under this license, and must not be
distributed under any other license. The requirement for fonts to
remain under this license does not apply to any document created
using the Font Software.

TERMINATION
This license becomes null and void if any of the above conditions are
not met.

DISCLAIMER
THE FONT SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND,
EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO ANY WARRANTIES OF
MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT
OF COPYRIGHT, PATENT, TRADEMARK, OR OTHER RIGHT. IN NO EVENT SHALL THE
COPYRIGHT HOLDER BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY,
INCLUDING ANY GENERAL, SPECIAL, INDIRECT, INCIDENTAL, OR CONSEQUENTIAL
DAMAGES, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
FROM, OUT OF THE USE OR INABILITY TO USE THE FONT SOFTWARE OR FROM
OTHER DEALINGS IN THE FONT SOFTWARE.

*/
function gv_brand_line(string $line,bool $small,string $prefix): float {
    static $outlines=null;
    if($outlines===null)$outlines=json_decode(<<<'GLYPHS'
[{" ":[254,0,0,""],"!":[298,54,244,"M85 230V700H213V230ZM150 -14Q109 -14 81.5 12.5Q54 39 54 81Q54 123 81.5 149.5Q109 176 150 176Q190 176 217.0 149.5Q244 123 244 81Q244 39 217.0 12.5Q190 -14 150 -14Z"],"\"":[514,54,460,"M79 393V461H118Q164 461 164 507V539H147Q107 539 80.5 563.0Q54 587 54 624Q54 664 80.5 689.0Q107 714 147 714Q188 714 214.0 688.5Q240 663 240 620V505Q240 393 128 393ZM299 393V461H338Q384 461 384 507V539H367Q327 539 300.5 563.0Q274 587 274 624Q274 664 300.5 689.0Q327 714 367 714Q408 714 434.0 688.5Q460 663 460 620V505Q460 393 348 393Z"],"#":[636,40,596,"M148 0V186H40V294H148V406H40V514H148V700H262V514H374V700H488V514H596V406H488V294H596V186H488V0H374V186H262V0ZM262 294H374V406H262Z"],"$":[606,34,574,"M309 -14Q228 -14 166.0 15.0Q104 44 69.0 98.0Q34 152 34 228V256H164V228Q164 165 203.0 133.5Q242 102 309 102Q377 102 410.5 129.0Q444 156 444 198Q444 227 428.0 245.0Q412 263 381.0 274.5Q350 286 305 296L282 301Q210 317 158.5 341.5Q107 366 79.5 406.0Q52 446 52 510Q52 574 82.5 619.5Q113 665 168.5 689.5Q224 714 299 714Q374 714 432.5 688.5Q491 663 524.5 612.5Q558 562 558 486V456H428V486Q428 526 412.5 550.5Q397 575 368.0 586.5Q339 598 299 598Q239 598 210.5 575.5Q182 553 182 514Q182 488 195.5 470.0Q209 452 236.0 440.0Q263 428 305 419L328 414Q403 398 458.0 373.0Q513 348 543.5 307.0Q574 266 574 202Q574 138 541.5 89.5Q509 41 449.5 13.5Q390 -14 309 -14ZM248 -116V816H368V-116Z"],"%":[758,26,732,"M148 -13 72 48 610 713 686 652ZM570 -10Q494 -10 451.0 30.5Q408 71 408 141V148Q408 219 451.0 259.5Q494 300 570 300Q644 300 688.0 259.5Q732 219 732 148V141Q732 71 689.0 30.5Q646 -10 570 -10ZM570 72Q599 72 615.5 90.0Q632 108 632 137V153Q632 182 615.5 200.0Q599 218 570 218Q541 218 524.5 200.0Q508 182 508 153V137Q508 108 524.5 90.0Q541 72 570 72ZM188 400Q112 400 69.0 440.5Q26 481 26 551V558Q26 629 69.0 669.5Q112 710 188 710Q262 710 306.0 669.5Q350 629 350 558V551Q350 481 307.0 440.5Q264 400 188 400ZM188 482Q217 482 233.5 500.0Q250 518 250 547V563Q250 592 233.5 610.0Q217 628 188 628Q159 628 142.5 610.0Q126 592 126 563V547Q126 518 142.5 500.0Q159 482 188 482Z"],"&":[591,28,577,"M235 0Q173 0 126.5 22.5Q80 45 54.0 87.5Q28 130 28 189Q28 232 43.5 264.0Q59 296 86.0 317.0Q113 338 146 348V362Q96 377 64.0 414.0Q32 451 32 512Q32 573 59.0 615.0Q86 657 132.5 678.5Q179 700 239 700H348V596H262Q217 596 187.5 572.0Q158 548 158 501Q158 468 172.5 447.0Q187 426 210.5 416.0Q234 406 262 406H359V496H485V406H577V302H485V0ZM258 104H359V302H258Q214 302 184.0 277.0Q154 252 154 203Q154 153 185.5 128.5Q217 104 258 104Z"],"'":[294,54,240,"M79 393V461H118Q164 461 164 507V539H147Q107 539 80.5 563.0Q54 587 54 624Q54 664 80.5 689.0Q107 714 147 714Q188 714 214.0 688.5Q240 663 240 620V505Q240 393 128 393Z"],"(":[398,50,390,"M390 -246Q279 -246 203.0 -207.0Q127 -168 88.5 -88.0Q50 -8 50 116V394Q50 518 88.5 598.0Q127 678 203.0 717.0Q279 756 390 756V648Q281 648 226.5 585.5Q172 523 172 390V120Q172 -13 226.5 -75.5Q281 -138 390 -138Z"],")":[390,0,340,"M0 -246V-138Q110 -138 164.0 -75.5Q218 -13 218 120V390Q218 523 164.0 585.5Q110 648 0 648V756Q112 756 187.5 717.0Q263 678 301.5 598.0Q340 518 340 394V116Q340 -8 301.5 -88.0Q263 -168 187.5 -207.0Q112 -246 0 -246Z"],"*":[540,44,496,"M44 437V511H122L194 498L199 511L139 552L84 608L136 660L192 605L233 545L246 550L233 622V700H307V622L294 550L307 545L348 605L404 660L456 608L401 552L341 511L346 498L418 511H496V437H418L346 450L341 437L401 396L456 340L404 288L348 343L307 403L294 398L307 326V248H233V326L246 398L233 403L192 343L136 288L84 340L139 396L199 437L194 450L122 437Z"],"+":[620,101,519,"M251 141V293H101V407H251V559H369V407H519V293H369V141Z"],",":[294,54,240,"M79 -147V-79H118Q164 -79 164 -33V-1H147Q107 -1 80.5 23.0Q54 47 54 84Q54 124 80.5 149.0Q107 174 147 174Q188 174 214.0 148.5Q240 123 240 80V-35Q240 -147 128 -147Z"],"-":[432,68,364,"M68 198V312H364V198Z"],".":[298,54,244,"M150 -14Q109 -14 81.5 12.5Q54 39 54 81Q54 123 81.5 149.5Q109 176 150 176Q190 176 217.0 149.5Q244 123 244 81Q244 39 217.0 12.5Q190 -14 150 -14Z"],"/":[388,-16,404,"M-16 -200 278 700H404L110 -200Z"],"0":[648,50,598,"M324 -14Q200 -14 125.0 54.5Q50 123 50 262V438Q50 573 125.0 643.5Q200 714 324 714Q449 714 523.5 643.5Q598 573 598 438V262Q598 123 523.5 54.5Q449 -14 324 -14ZM324 100Q399 100 434.5 141.0Q470 182 470 258V444Q470 521 430.5 560.5Q391 600 324 600Q255 600 216.5 559.0Q178 518 178 444V258Q178 179 214.5 139.5Q251 100 324 100Z"],"1":[452,12,386,"M258 0V606H240L146 384H12L155 700H386V0Z"],"2":[594,42,556,"M42 0V84Q42 157 66.0 205.5Q90 254 135.5 285.5Q181 317 247 337L314 358Q351 370 376.0 387.5Q401 405 414.5 430.0Q428 455 428 487V491Q428 541 394.0 570.5Q360 600 301 600Q243 600 207.5 568.5Q172 537 172 478V460H44V476Q44 552 78.0 605.0Q112 658 170.5 686.0Q229 714 301 714Q373 714 431.0 686.5Q489 659 522.5 609.5Q556 560 556 493V483Q556 416 528.5 369.5Q501 323 454.0 293.5Q407 264 347 245L283 225Q240 212 216.0 196.5Q192 181 182.5 162.5Q173 144 173 118V114H550V0Z"],"3":[608,34,568,"M304 -14Q225 -14 164.0 14.0Q103 42 68.5 94.5Q34 147 34 219V237H162V223Q162 167 201.0 133.5Q240 100 304 100Q369 100 404.5 131.0Q440 162 440 209V219Q440 251 424.0 271.0Q408 291 381.0 300.5Q354 310 320 310H180V450L406 570V586H52V700H548V530L337 418V402H374Q421 402 465.5 383.0Q510 364 539.0 324.5Q568 285 568 222V210Q568 142 535.0 91.5Q502 41 442.5 13.5Q383 -14 304 -14Z"],"4":[636,26,614,"M370 0V142H26V290L268 700H498V256H614V142H498V0ZM148 256H370V618H352L148 272Z"],"5":[600,38,566,"M303 -14Q221 -14 161.5 15.0Q102 44 70.0 97.0Q38 150 38 220V230H168V221Q168 171 201.5 135.5Q235 100 301 100Q367 100 402.5 135.5Q438 171 438 228V238Q438 294 402.5 327.0Q367 360 314 360Q285 360 266.0 352.0Q247 344 235.0 332.0Q223 320 215 308H60V700H538V584H188V413H206Q216 426 233.0 438.0Q250 450 277.0 458.0Q304 466 341 466Q403 466 454.0 440.0Q505 414 535.5 363.5Q566 313 566 239V227Q566 153 534.5 99.0Q503 45 444.0 15.5Q385 -14 303 -14Z"],"6":[618,50,578,"M312 -14Q232 -14 173.0 16.0Q114 46 82.0 99.0Q50 152 50 221V460Q50 545 84.5 601.5Q119 658 179.5 686.0Q240 714 318 714Q396 714 453.5 688.0Q511 662 542.5 613.0Q574 564 574 496H444Q444 538 415.0 569.0Q386 600 318 600Q251 600 214.5 565.0Q178 530 178 468V396H196Q213 416 248.0 434.0Q283 452 350 452Q411 452 462.5 426.0Q514 400 546.0 350.5Q578 301 578 231V219Q578 150 545.0 97.5Q512 45 452.0 15.5Q392 -14 312 -14ZM314 100Q377 100 413.5 133.0Q450 166 450 221V229Q450 266 433.5 293.0Q417 320 386.5 335.0Q356 350 314 350Q273 350 242.0 335.0Q211 320 194.5 293.0Q178 266 178 229V221Q178 166 214.5 133.0Q251 100 314 100Z"],"7":[554,26,530,"M131 0V26Q131 65 137.0 92.5Q143 120 163 155L398 570V586H26V700H530V548L282 105Q269 82 264.0 64.0Q259 46 259 20V0Z"],"8":[600,28,572,"M300 -14Q220 -14 158.5 10.0Q97 34 62.5 79.5Q28 125 28 187V199Q28 247 45.0 278.5Q62 310 87.5 328.0Q113 346 136 353V371Q113 379 90.0 397.0Q67 415 52.5 445.0Q38 475 38 517V529Q38 584 70.5 625.5Q103 667 162.0 690.5Q221 714 300 714Q379 714 438.0 690.5Q497 667 529.5 625.5Q562 584 562 529V517Q562 475 547.5 445.0Q533 415 510.5 397.0Q488 379 464 371V353Q488 346 513.0 328.0Q538 310 555.0 278.5Q572 247 572 199V187Q572 125 537.5 79.5Q503 34 441.5 10.0Q380 -14 300 -14ZM300 100Q369 100 406.5 126.5Q444 153 444 197V205Q444 249 407.5 275.5Q371 302 300 302Q230 302 193.0 275.5Q156 249 156 205V197Q156 153 193.5 126.5Q231 100 300 100ZM300 416Q364 416 399.0 439.0Q434 462 434 504V512Q434 554 398.0 577.0Q362 600 300 600Q238 600 202.0 577.0Q166 554 166 512V504Q166 462 201.0 439.0Q236 416 300 416Z"],"9":[618,40,568,"M300 -14Q222 -14 164.5 12.0Q107 38 75.5 87.0Q44 136 44 204H174Q174 162 203.5 131.0Q233 100 300 100Q368 100 404.0 135.5Q440 171 440 232V304H422Q405 284 370.5 266.0Q336 248 268 248Q208 248 156.0 274.0Q104 300 72.0 349.5Q40 399 40 469V481Q40 551 73.0 603.0Q106 655 166.0 684.5Q226 714 306 714Q386 714 445.0 684.0Q504 654 536.0 601.0Q568 548 568 479V240Q568 155 533.5 98.5Q499 42 438.5 14.0Q378 -14 300 -14ZM304 350Q346 350 376.5 365.0Q407 380 423.5 407.0Q440 434 440 471V479Q440 535 403.5 567.5Q367 600 304 600Q241 600 204.5 567.5Q168 535 168 479V471Q168 434 184.5 407.0Q201 380 232.0 365.0Q263 350 304 350Z"],":":[298,54,244,"M150 -14Q109 -14 81.5 12.5Q54 39 54 81Q54 123 81.5 149.5Q109 176 150 176Q190 176 217.0 149.5Q244 123 244 81Q244 39 217.0 12.5Q190 -14 150 -14ZM150 320Q109 320 81.5 346.5Q54 373 54 415Q54 457 81.5 483.5Q109 510 150 510Q190 510 217.0 483.5Q244 457 244 415Q244 373 217.0 346.5Q190 320 150 320Z"],";":[298,54,244,"M150 320Q109 320 81.5 346.5Q54 373 54 415Q54 457 81.5 483.5Q109 510 150 510Q190 510 217.0 483.5Q244 457 244 415Q244 373 217.0 346.5Q190 320 150 320ZM81 -147V-79H120Q166 -79 166 -33V-1H149Q109 -1 82.5 23.0Q56 47 56 84Q56 124 82.5 149.0Q109 174 149 174Q190 174 216.0 148.5Q242 123 242 80V-35Q242 -147 130 -147Z"],"<":[620,100,520,"M520 130 100 272V428L520 570V450L222 359V341L520 250Z"],"=":[620,101,519,"M101 380V494H519V380ZM101 206V320H519V206Z"],">":[620,100,520,"M100 130V250L398 341V359L100 450V570L520 428V272Z"],"?":[578,34,536,"M209 230V254Q209 305 229.5 338.0Q250 371 296 393L313 401Q358 422 382.0 446.0Q406 470 406 510Q406 539 391.5 559.5Q377 580 351.0 591.0Q325 602 290 602Q254 602 225.5 590.0Q197 578 180.5 554.0Q164 530 164 494V472H34V492Q34 561 68.0 611.0Q102 661 160.0 687.5Q218 714 290 714Q361 714 416.5 688.0Q472 662 504.0 616.0Q536 570 536 510Q536 450 514.0 411.5Q492 373 458.5 349.5Q425 326 390 309L373 301Q355 293 348.0 281.5Q341 270 341 248V230ZM279 -14Q239 -14 211.5 12.5Q184 39 184 81Q184 123 211.5 149.5Q239 176 279 176Q320 176 347.0 149.5Q374 123 374 81Q374 39 347.0 12.5Q320 -14 279 -14Z"],"@":[1014,66,952,"M524 -200Q381 -200 278.5 -145.5Q176 -91 121.0 9.0Q66 109 66 246V270Q66 407 120.0 506.5Q174 606 274.0 660.0Q374 714 512 714H534Q660 714 754.0 661.5Q848 609 900.0 515.0Q952 421 952 296V222Q952 117 909.0 58.5Q866 0 780 0H722Q675 0 650.0 19.0Q625 38 625 70V72H607Q599 51 583.5 33.0Q568 15 544.0 4.5Q520 -6 483 -6Q420 -6 374.5 27.5Q329 61 304.5 117.0Q280 173 280 242V258Q280 328 303.5 384.0Q327 440 370.5 473.0Q414 506 473 506Q510 506 534.0 497.0Q558 488 573.0 473.0Q588 458 598 440H616V500H738V146Q738 129 745.0 120.5Q752 112 769 112H773Q802 112 815.0 139.5Q828 167 828 222V294Q828 389 795.5 457.5Q763 526 697.0 563.0Q631 600 530 600H516Q415 600 342.0 562.0Q269 524 229.5 449.5Q190 375 190 266V250Q190 141 230.5 66.0Q271 -9 347.5 -47.5Q424 -86 532 -86H740V-200ZM509 102Q558 102 587.0 140.0Q616 178 616 244V256Q616 322 587.0 360.0Q558 398 509 398Q460 398 432.0 360.0Q404 322 404 256V244Q404 178 432.0 140.0Q460 102 509 102Z"],"A":[634,18,616,"M18 0 202 700H432L616 0H480L442 154H192L154 0ZM223 276H411L326 617H308Z"],"B":[664,46,622,"M46 0V116H138V584H46V700H406Q470 700 517.5 678.5Q565 657 591.5 617.5Q618 578 618 523V513Q618 465 600.0 434.5Q582 404 557.5 387.5Q533 371 511 364V346Q533 340 559.0 323.5Q585 307 603.5 276.0Q622 245 622 195V185Q622 127 595.0 85.5Q568 44 520.5 22.0Q473 0 410 0ZM270 120H394Q437 120 463.5 141.0Q490 162 490 201V211Q490 250 464.0 271.0Q438 292 394 292H270ZM270 412H392Q433 412 459.5 433.0Q486 454 486 491V501Q486 539 460.0 559.5Q434 580 392 580H270Z"],"C":[644,50,602,"M332 -14Q202 -14 126.0 58.5Q50 131 50 266V434Q50 569 126.0 641.5Q202 714 332 714Q461 714 531.5 643.5Q602 573 602 450V444H472V454Q472 516 437.5 556.0Q403 596 332 596Q262 596 222.0 553.0Q182 510 182 436V264Q182 191 222.0 147.5Q262 104 332 104Q403 104 437.5 144.5Q472 185 472 246V264H602V250Q602 127 531.5 56.5Q461 -14 332 -14Z"],"D":[666,46,622,"M46 0V116H138V584H46V700H334Q475 700 548.5 628.5Q622 557 622 416V284Q622 143 548.5 71.5Q475 0 334 0ZM270 120H336Q416 120 453.0 162.0Q490 204 490 280V420Q490 497 453.0 538.5Q416 580 336 580H270Z"],"E":[554,66,522,"M66 0V700H516V580H198V413H488V293H198V120H522V0Z"],"F":[534,66,506,"M66 0V700H506V580H198V411H482V291H198V0Z"],"G":[662,50,602,"M308 -14Q236 -14 177.5 18.5Q119 51 84.5 113.5Q50 176 50 266V434Q50 569 126.0 641.5Q202 714 332 714Q461 714 531.5 645.5Q602 577 602 460V456H472V464Q472 501 456.5 531.0Q441 561 410.0 578.5Q379 596 332 596Q262 596 222.0 553.0Q182 510 182 436V264Q182 191 222.0 146.5Q262 102 334 102Q406 102 439.0 140.0Q472 178 472 236V246H306V358H602V0H480V67H462Q455 50 439.5 31.0Q424 12 393.0 -1.0Q362 -14 308 -14Z"],"H":[656,66,590,"M66 0V700H198V411H458V700H590V0H458V291H198V0Z"],"I":[264,66,198,"M66 0V700H198V0Z"],"J":[610,32,568,"M267 -14Q159 -14 95.5 45.0Q32 104 32 210V276H164V210Q164 163 190.0 136.5Q216 110 263 110Q307 110 331.5 136.0Q356 162 356 210V580H236V700H568V580H488V210Q488 101 429.0 43.5Q370 -14 267 -14Z"],"K":[626,66,622,"M66 0V700H198V422H216L443 700H612L320 355L622 0H448L216 284H198V0Z"],"L":[542,66,518,"M66 0V700H198V120H518V0Z"],"M":[882,66,816,"M66 0V700H311L432 90H450L571 700H816V0H688V603H670L550 0H332L212 603H194V0Z"],"N":[670,66,604,"M66 0V700H317L456 90H474V700H604V0H353L214 610H196V0Z"],"O":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104Z"],"P":[604,66,578,"M66 0V700H354Q420 700 470.5 673.5Q521 647 549.5 599.0Q578 551 578 485V471Q578 406 548.5 357.5Q519 309 468.5 282.5Q418 256 354 256H198V0ZM198 376H341Q388 376 417.0 402.0Q446 428 446 473V483Q446 528 417.0 554.0Q388 580 341 580H198Z"],"Q":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104ZM384 -180Q335 -180 304.5 -149.5Q274 -119 274 -68V0H402V-48Q402 -78 430 -78H489V-180Z"],"R":[632,66,588,"M66 0V700H370Q436 700 485.0 677.0Q534 654 561.0 612.0Q588 570 588 513V501Q588 438 558.0 399.0Q528 360 484 342V324Q524 322 546.0 296.5Q568 271 568 229V0H436V210Q436 234 423.5 249.0Q411 264 382 264H198V0ZM198 384H356Q403 384 429.5 409.5Q456 435 456 477V487Q456 529 430.0 554.5Q404 580 356 580H198Z"],"S":[606,34,574,"M309 -14Q228 -14 166.0 15.0Q104 44 69.0 98.0Q34 152 34 228V256H164V228Q164 165 203.0 133.5Q242 102 309 102Q377 102 410.5 129.0Q444 156 444 198Q444 227 427.5 245.0Q411 263 379.5 274.5Q348 286 303 296L280 301Q208 317 156.5 341.5Q105 366 77.5 406.0Q50 446 50 510Q50 574 80.5 619.5Q111 665 166.5 689.5Q222 714 297 714Q372 714 430.5 688.5Q489 663 522.5 612.5Q556 562 556 486V456H426V486Q426 526 410.5 550.5Q395 575 366.0 586.5Q337 598 297 598Q237 598 208.5 575.5Q180 553 180 514Q180 488 193.5 470.0Q207 452 234.0 440.0Q261 428 303 419L326 414Q401 398 456.5 373.0Q512 348 543.0 307.0Q574 266 574 202Q574 138 541.5 89.5Q509 41 449.5 13.5Q390 -14 309 -14Z"],"T":[588,24,564,"M228 0V580H24V700H564V580H360V0Z"],"U":[672,62,610,"M336 -14Q250 -14 188.5 17.5Q127 49 94.5 107.5Q62 166 62 246V700H194V242Q194 178 230.5 141.0Q267 104 336 104Q405 104 441.5 141.0Q478 178 478 242V700H610V246Q610 166 577.5 107.5Q545 49 483.5 17.5Q422 -14 336 -14Z"],"V":[618,18,600,"M196 0 18 700H154L302 85H316L464 700H600L422 0Z"],"W":[898,30,868,"M122 0 30 700H161L229 92H247L335 700H563L651 92H669L737 700H868L776 0H548L458 622H440L350 0Z"],"X":[644,22,622,"M22 0 227 353 24 700H174L313 447H331L470 700H620L417 353L622 0H472L331 259H313L172 0Z"],"Y":[624,8,616,"M246 0V241L8 700H155L303 400H321L469 700H616L378 241V0Z"],"Z":[576,46,532,"M46 0V168L392 566V582H56V700H530V532L184 134V118H532V0Z"],"[":[358,70,342,"M172 -246Q127 -246 98.5 -217.5Q70 -189 70 -144V654Q70 699 98.5 727.5Q127 756 172 756H342V648H219Q192 648 192 618V-108Q192 -138 219 -138H342V-246Z"],"\\":[388,-16,404,"M278 -200 -16 700H110L404 -200Z"],"]":[358,16,288,"M16 -246V-138H139Q166 -138 166 -108V618Q166 648 139 648H16V756H186Q231 756 259.5 727.5Q288 699 288 654V-144Q288 -189 259.5 -217.5Q231 -246 186 -246Z"],"^":[620,70,550,"M70 424 216 700H404L550 424H410L319 620H301L210 424Z"],"_":[620,65,555,"M65 -162V-48H555V-162Z"],"`":[296,40,256,"M146 552 40 700H182L256 552Z"],"{":[466,36,450,"M280 -246Q235 -246 206.5 -217.5Q178 -189 178 -144V166Q178 195 151 195H36V315H151Q178 315 178 344V654Q178 699 206.5 727.5Q235 756 280 756H450V648H327Q300 648 300 618V344Q300 310 278.5 287.0Q257 264 222 264H206V246H222Q257 246 278.5 223.0Q300 200 300 166V-108Q300 -138 327 -138H450V-246Z"],"|":[258,66,192,"M66 -246V806H192V-246Z"],"}":[466,16,430,"M16 -246V-138H139Q166 -138 166 -108V166Q166 200 187.5 223.0Q209 246 244 246H260V264H244Q209 264 187.5 287.0Q166 310 166 344V618Q166 648 139 648H16V756H186Q231 756 259.5 727.5Q288 699 288 654V344Q288 315 315 315H430V195H315Q288 195 288 166V-144Q288 -189 259.5 -217.5Q231 -246 186 -246Z"],"~":[620,43,576,"M113 237 43 330 163 420Q183 436 205.5 446.5Q228 457 257 457Q286 457 305.5 445.5Q325 434 338 416Q352 397 360.0 389.0Q368 381 381 381Q393 381 403.5 387.5Q414 394 427 404L506 463L576 370L456 280Q436 264 413.5 253.5Q391 243 362 243Q333 243 313.5 254.5Q294 266 281 284Q267 304 259.5 311.5Q252 319 238 319Q226 319 215.5 312.5Q205 306 192 296Z"],"\u00a1":[298,54,244,"M85 -200V266H213V-200ZM150 510Q190 510 217.0 483.5Q244 457 244 415Q244 373 217.0 346.5Q190 320 150 320Q109 320 81.5 346.5Q54 373 54 415Q54 457 81.5 483.5Q109 510 150 510Z"],"\u00a2":[598,50,556,"M307 -14Q235 -14 176.5 16.0Q118 46 84.0 103.0Q50 160 50 241V255Q50 336 84.0 393.0Q118 450 176.5 480.0Q235 510 307 510Q378 510 429.0 485.0Q480 460 511.5 416.5Q543 373 553 318L431 292Q427 322 413.0 346.0Q399 370 373.5 384.0Q348 398 310 398Q272 398 241.5 381.5Q211 365 193.5 332.5Q176 300 176 253V243Q176 196 193.5 163.5Q211 131 241.5 114.5Q272 98 310 98Q367 98 396.5 127.5Q426 157 434 205L556 176Q543 123 511.5 79.5Q480 36 429.0 11.0Q378 -14 307 -14ZM253 -116V612H365V-116Z"],"\u00a3":[638,52,586,"M52 0V114H126V286H56V388H126V494Q126 598 187.5 656.0Q249 714 354 714Q459 714 520.5 656.0Q582 598 582 494V432H456V498Q456 546 428.5 573.0Q401 600 354 600Q308 600 280.0 573.0Q252 546 252 498V388H352V286H252V114H586V0Z"],"\u00a4":[620,38,582,"M115 78 38 155 99 216Q80 245 70.0 278.5Q60 312 60 350Q60 387 70.0 421.0Q80 455 99 484L38 545L115 622L176 561Q205 579 238.5 589.5Q272 600 310 600Q347 600 381.0 589.5Q415 579 444 561L505 622L582 545L521 484Q539 455 549.5 421.0Q560 387 560 350Q560 312 549.5 278.5Q539 245 521 216L582 155L505 78L444 139Q415 120 381.0 110.0Q347 100 310 100Q272 100 238.5 110.0Q205 120 176 139ZM310 208Q350 208 382.0 227.0Q414 246 433.0 278.0Q452 310 452 350Q452 390 433.0 422.0Q414 454 382.0 473.0Q350 492 310 492Q271 492 238.5 473.0Q206 454 187.0 422.0Q168 390 168 350Q168 311 187.0 278.5Q206 246 238.0 227.0Q270 208 310 208Z"],"\u00a5":[620,-2,622,"M244 0V267L223 277L-2 700H148L301 402H319L472 700H622L397 277L376 267V0ZM83 106V208H537V106ZM83 262V364H537V262Z"],"\u00a6":[258,66,192,"M66 366V806H192V366ZM66 -246V194H192V-246Z"],"\u00a7":[474,30,434,"M240 -14Q143 -14 86.5 40.5Q30 95 30 184V198H138V186Q138 142 162.5 115.0Q187 88 239 88Q282 88 303.0 104.0Q324 120 324 152Q324 182 304.0 198.5Q284 215 231 225Q147 240 99.5 279.0Q52 318 52 390Q52 414 57.5 434.5Q63 455 73 472Q52 505 52 550V556Q52 606 75.5 641.0Q99 676 139.5 695.0Q180 714 232 714Q318 714 372.0 669.5Q426 625 426 548V526H318V538Q318 558 310.0 575.0Q302 592 283.5 602.0Q265 612 235 612Q201 612 181.5 597.0Q162 582 162 556Q162 524 191.0 509.5Q220 495 263 487Q353 471 393.5 430.5Q434 390 434 324Q434 274 416 238Q425 222 429.5 203.5Q434 185 434 164V156Q434 81 383.5 33.5Q333 -14 240 -14ZM320 309Q321 311 321.0 313.5Q321 316 321 320Q321 346 302.5 363.0Q284 380 231 389Q214 392 198.0 396.5Q182 401 166 406Q163 400 163 390Q163 359 192.5 345.0Q222 331 263 323Q280 320 293.0 317.0Q306 314 320 309Z"],"\u00a8":[448,40,408,"M327 550Q293 550 269.5 571.5Q246 593 246 630Q246 667 269.5 688.5Q293 710 327 710Q362 710 385.0 688.5Q408 667 408 630Q408 593 385.0 571.5Q362 550 327 550ZM121 550Q87 550 63.5 571.5Q40 593 40 630Q40 667 63.5 688.5Q87 710 121 710Q156 710 179.0 688.5Q202 667 202 630Q202 593 179.0 571.5Q156 550 121 550Z"],"\u00a9":[720,50,670,"M350 -12Q258 -12 190.5 24.0Q123 60 86.5 127.5Q50 195 50 290V410Q50 505 86.5 572.5Q123 640 190.5 676.0Q258 712 350 712H370Q462 712 529.5 676.0Q597 640 633.5 572.5Q670 505 670 410V290Q670 195 633.5 127.5Q597 60 529.5 24.0Q462 -12 370 -12ZM352 84H368Q464 84 516.0 136.5Q568 189 568 288V412Q568 511 516.0 563.5Q464 616 368 616H352Q256 616 204.0 563.5Q152 511 152 412V288Q152 189 204.0 136.5Q256 84 352 84ZM362 154Q298 154 260.0 193.0Q222 232 222 304V398Q222 470 260.0 509.0Q298 548 362 548Q433 548 466.5 509.5Q500 471 500 408V394H406V414Q406 434 395.5 446.0Q385 458 362 458Q340 458 329.0 446.0Q318 434 318 414V288Q318 268 329.0 256.0Q340 244 362 244Q385 244 395.5 256.0Q406 268 406 288V308H500V294Q500 231 466.5 192.5Q433 154 362 154Z"],"\u00ab":[720,52,652,"M646 6 352 180V316L646 490H652V354L471 257V239L652 142V6ZM346 6 52 180V316L346 490H352V354L171 257V239L352 142V6Z"],"\u00ac":[620,100,520,"M408 162V293H100V407H520V162Z"],"\u00ad":[432,68,364,"M68 198V312H364V198Z"],"\u00ae":[516,48,468,"M258 298Q198 298 150.5 324.5Q103 351 75.5 398.0Q48 445 48 506Q48 567 75.5 614.0Q103 661 150.5 687.5Q198 714 258 714Q318 714 365.5 687.5Q413 661 440.5 614.0Q468 567 468 506Q468 445 440.5 398.0Q413 351 365.5 324.5Q318 298 258 298ZM258 340Q333 340 378.5 385.5Q424 431 424 506Q424 581 378.5 626.5Q333 672 258 672Q183 672 137.5 626.5Q92 581 92 506Q92 431 137.5 385.5Q183 340 258 340ZM186 397V619H271Q308 619 327.0 601.0Q346 583 346 559Q346 540 336.5 525.5Q327 511 306 503V493Q323 492 330.5 482.0Q338 472 338 455V397H296V457Q296 478 275 478H228V397ZM228 516H271Q288 516 296.0 526.0Q304 536 304 549Q304 563 296.0 572.0Q288 581 271 581H228Z"],"\u00af":[408,40,368,"M40 566V666H368V566Z"],"\u00b0":[394,32,362,"M197 394Q151 394 113.5 414.5Q76 435 54.0 471.5Q32 508 32 555Q32 601 54.0 637.0Q76 673 113.5 693.5Q151 714 197 714Q243 714 280.5 693.5Q318 673 340.0 637.0Q362 601 362 554Q362 508 340.0 471.5Q318 435 280.5 414.5Q243 394 197 394ZM197 490Q225 490 243.5 508.0Q262 526 262 554Q262 583 243.5 600.5Q225 618 197 618Q169 618 150.5 600.5Q132 583 132 554Q132 526 150.5 508.0Q169 490 197 490Z"],"\u00b1":[620,101,519,"M251 162V294H101V408H251V540H369V408H519V294H369V162ZM101 0V114H519V0Z"],"\u00b2":[364,26,336,"M26 350V394Q26 454 58.0 488.0Q90 522 157 537Q201 547 221.5 560.0Q242 573 242 594Q242 614 226.0 625.0Q210 636 186 636Q162 636 144.0 623.5Q126 611 124 580L30 587Q35 648 78.0 680.0Q121 712 186 712Q251 712 293.5 679.5Q336 647 336 593Q336 539 298.5 512.0Q261 485 197 471Q157 463 141.5 453.0Q126 443 126 426H334V350Z"],"\u00b3":[363,20,337,"M181 338Q115 338 70.0 370.0Q25 402 20 460L113 470Q116 445 135.5 429.5Q155 414 181 414Q210 414 226.5 429.0Q243 444 243 465Q243 487 226.5 498.5Q210 510 179 510H113V576L198 612V626H27V700H335V622L229 572V558Q280 556 308.5 532.5Q337 509 337 461Q337 425 316.5 397.5Q296 370 260.5 354.0Q225 338 181 338Z"],"\u00b4":[296,40,256,"M40 552 114 700H256L150 552Z"],"\u00b6":[614,16,548,"M254 0V284H228Q166 284 118.0 310.5Q70 337 43.0 382.5Q16 428 16 486V498Q16 558 44.0 603.5Q72 649 121.5 674.5Q171 700 234 700H548V0H440V598H362V0ZM222 386H254V598H222Q179 598 151.5 570.0Q124 542 124 495V489Q124 442 153.0 414.0Q182 386 222 386Z"],"\u00b7":[218,14,204,"M110 191Q69 191 41.5 217.5Q14 244 14 286Q14 328 41.5 354.5Q69 381 110 381Q150 381 177.0 354.5Q204 328 204 286Q204 244 177.0 217.5Q150 191 110 191Z"],"\u00b8":[328,40,288,"M155 -214Q123 -214 92.5 -208.0Q62 -202 40 -195L60 -120Q79 -126 100.5 -131.0Q122 -136 149 -136Q169 -136 182.0 -129.0Q195 -122 195 -107Q195 -93 183.5 -86.5Q172 -80 146 -80H108L115 20H201L197 -39Q235 -39 261.5 -60.0Q288 -81 288 -122Q288 -154 269.0 -174.5Q250 -195 219.5 -204.5Q189 -214 155 -214Z"],"\u00b9":[262,16,222,"M130 350V622H116L101 544H16L54 700H222V350Z"],"\u00bb":[720,68,668,"M368 6V142L549 239V257L368 354V490H374L668 316V180L374 6ZM68 6V142L249 239V257L68 354V490H74L368 316V180L74 6Z"],"\u00bc":[830,16,814,"M130 350V622H116L101 544H16L54 700H222V350ZM145 -10 78 45 617 710 684 655ZM660 0V71H458V159L591 350H754V147H814V71H754V0ZM558 147H660V286H646L558 159Z"],"\u00bd":[824,16,796,"M130 350V622H116L101 544H16L54 700H222V350ZM145 -10 78 45 617 710 684 655ZM486 0V44Q486 104 518.0 138.0Q550 172 617 187Q661 197 681.5 210.0Q702 223 702 244Q702 264 686.0 275.0Q670 286 646 286Q622 286 604.0 273.5Q586 261 584 230L490 237Q495 298 538.0 330.0Q581 362 646 362Q711 362 753.5 329.5Q796 297 796 243Q796 189 758.5 162.0Q721 135 657 121Q617 113 601.5 103.0Q586 93 586 76H794V0Z"],"\u00be":[891,20,875,"M181 338Q115 338 70.0 370.0Q25 402 20 460L113 470Q116 445 135.5 429.5Q155 414 181 414Q210 414 226.5 429.0Q243 444 243 465Q243 487 226.5 498.5Q210 510 179 510H113V576L198 612V626H27V700H335V622L229 572V558Q280 556 308.5 532.5Q337 509 337 461Q337 425 316.5 397.5Q296 370 260.5 354.0Q225 338 181 338ZM206 -10 139 45 678 710 745 655ZM721 0V71H519V159L652 350H815V147H875V71H815V0ZM619 147H721V286H707L619 159Z"],"\u00bf":[578,42,544,"M288 -214Q217 -214 161.5 -188.0Q106 -162 74.0 -116.0Q42 -70 42 -10Q42 50 64.0 88.5Q86 127 119.5 151.0Q153 175 188 191L205 199Q223 207 230.0 218.5Q237 230 237 252V266H369V246Q369 195 349.0 162.0Q329 129 282 107L265 99Q220 78 196.0 54.5Q172 31 172 -10Q172 -39 186.5 -59.5Q201 -80 227.0 -91.0Q253 -102 288 -102Q324 -102 352.5 -90.0Q381 -78 397.5 -54.0Q414 -30 414 6V28H544V8Q544 -61 510.0 -110.5Q476 -160 418.0 -187.0Q360 -214 288 -214ZM299 510Q340 510 367.0 483.5Q394 457 394 415Q394 373 367.0 346.5Q340 320 299 320Q259 320 231.5 346.5Q204 373 204 415Q204 457 231.5 483.5Q259 510 299 510Z"],"\u00c0":[634,18,616,"M18 0 202 700H432L616 0H480L442 154H192L154 0ZM223 276H411L326 617H308ZM283 758 179 888H325L395 758Z"],"\u00c1":[634,18,616,"M18 0 202 700H432L616 0H480L442 154H192L154 0ZM223 276H411L326 617H308ZM239 758 309 888H455L351 758Z"],"\u00c2":[634,18,616,"M18 0 202 700H432L616 0H480L442 154H192L154 0ZM223 276H411L326 617H308ZM125 758 239 888H395L509 758H375L326 824H308L259 758Z"],"\u00c3":[634,18,616,"M18 0 202 700H432L616 0H480L442 154H192L154 0ZM223 276H411L326 617H308ZM200 746 136 797 168 840Q186 864 206.5 877.0Q227 890 255 890Q279 890 294.0 883.0Q309 876 326 862Q336 854 346.5 845.5Q357 837 372 837Q388 837 398.0 847.0Q408 857 417 868L434 890L498 839L466 796Q448 772 427.5 759.0Q407 746 379 746Q355 746 340.0 753.0Q325 760 308 774Q298 782 287.5 790.5Q277 799 262 799Q246 799 236.0 789.0Q226 779 217 768Z"],"\u00c4":[634,18,616,"M18 0 202 700H432L616 0H480L442 154H192L154 0ZM223 276H411L326 617H308ZM428 754Q394 754 370.5 775.5Q347 797 347 834Q347 871 370.5 892.5Q394 914 428 914Q463 914 486.0 892.5Q509 871 509 834Q509 797 486.0 775.5Q463 754 428 754ZM206 754Q172 754 148.5 775.5Q125 797 125 834Q125 871 148.5 892.5Q172 914 206 914Q241 914 264.0 892.5Q287 871 287 834Q287 797 264.0 775.5Q241 754 206 754Z"],"\u00c5":[634,18,616,"M18 0 202 700H432L616 0H480L442 154H192L154 0ZM223 276H411L326 617H308ZM317 748Q274 748 243.5 776.5Q213 805 213 848Q213 891 243.0 919.5Q273 948 317 948Q361 948 391.0 920.0Q421 892 421 848Q421 802 389.5 775.0Q358 748 317 748ZM317 818Q331 818 339.0 826.5Q347 835 347 848Q347 861 339.0 869.5Q331 878 317 878Q304 878 295.5 869.5Q287 861 287 848Q287 835 295.5 826.5Q304 818 317 818Z"],"\u00c6":[821,18,789,"M375 0V700H783V580H505V413H755V293H505V120H789V0ZM18 0 252 700H375V630H357L242 276H375V154H203L153 0Z"],"\u00c7":[644,50,602,"M332 -14Q202 -14 126.0 58.5Q50 131 50 266V434Q50 569 126.0 641.5Q202 714 332 714Q461 714 531.5 643.5Q602 573 602 450V444H472V454Q472 516 437.5 556.0Q403 596 332 596Q262 596 222.0 553.0Q182 510 182 436V264Q182 191 222.0 147.5Q262 104 332 104Q403 104 437.5 144.5Q472 185 472 246V264H602V250Q602 127 531.5 56.5Q461 -14 332 -14ZM332 -214Q300 -214 269.5 -208.0Q239 -202 217 -195L237 -120Q256 -126 277.5 -131.0Q299 -136 326 -136Q346 -136 359.0 -129.0Q372 -122 372 -107Q372 -93 360.5 -86.5Q349 -80 323 -80H285L292 20H378L374 -39Q412 -39 438.5 -60.0Q465 -81 465 -122Q465 -154 446.0 -174.5Q427 -195 396.5 -204.5Q366 -214 332 -214Z"],"\u00c8":[554,66,522,"M66 0V700H516V580H198V413H488V293H198V120H522V0ZM262 758 158 888H304L374 758Z"],"\u00c9":[554,66,522,"M66 0V700H516V580H198V413H488V293H198V120H522V0ZM218 758 288 888H434L330 758Z"],"\u00ca":[554,66,522,"M66 0V700H516V580H198V413H488V293H198V120H522V0ZM104 758 218 888H374L488 758H354L305 824H287L238 758Z"],"\u00cb":[554,66,522,"M66 0V700H516V580H198V413H488V293H198V120H522V0ZM407 754Q373 754 349.5 775.5Q326 797 326 834Q326 871 349.5 892.5Q373 914 407 914Q442 914 465.0 892.5Q488 871 488 834Q488 797 465.0 775.5Q442 754 407 754ZM185 754Q151 754 127.5 775.5Q104 797 104 834Q104 871 127.5 892.5Q151 914 185 914Q220 914 243.0 892.5Q266 871 266 834Q266 797 243.0 775.5Q220 754 185 754Z"],"\u00cc":[264,-6,210,"M66 0V700H198V0ZM98 758 -6 888H140L210 758Z"],"\u00cd":[264,54,270,"M66 0V700H198V0ZM54 758 124 888H270L166 758Z"],"\u00ce":[264,-60,324,"M66 0V700H198V0ZM-60 758 54 888H210L324 758H190L141 824H123L74 758Z"],"\u00cf":[264,-60,324,"M66 0V700H198V0ZM243 754Q209 754 185.5 775.5Q162 797 162 834Q162 871 185.5 892.5Q209 914 243 914Q278 914 301.0 892.5Q324 871 324 834Q324 797 301.0 775.5Q278 754 243 754ZM21 754Q-13 754 -36.5 775.5Q-60 797 -60 834Q-60 871 -36.5 892.5Q-13 914 21 914Q56 914 79.0 892.5Q102 871 102 834Q102 797 79.0 775.5Q56 754 21 754Z"],"\u00d0":[666,46,622,"M46 0V116H138V584H46V700H334Q475 700 548.5 628.5Q622 557 622 416V284Q622 143 548.5 71.5Q475 0 334 0ZM270 120H336Q416 120 453.0 162.0Q490 204 490 280V420Q490 497 453.0 538.5Q416 580 336 580H270ZM46 306V396H386V306Z"],"\u00d1":[670,66,604,"M66 0V700H317L456 90H474V700H604V0H353L214 610H196V0ZM217 746 153 797 185 840Q203 864 223.5 877.0Q244 890 272 890Q296 890 311.0 883.0Q326 876 343 862Q353 854 363.5 845.5Q374 837 389 837Q405 837 415.0 847.0Q425 857 434 868L451 890L515 839L483 796Q465 772 444.5 759.0Q424 746 396 746Q372 746 357.0 753.0Q342 760 325 774Q315 782 304.5 790.5Q294 799 279 799Q263 799 253.0 789.0Q243 779 234 768Z"],"\u00d2":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104ZM304 758 200 888H346L416 758Z"],"\u00d3":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104ZM260 758 330 888H476L372 758Z"],"\u00d4":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104ZM146 758 260 888H416L530 758H396L347 824H329L280 758Z"],"\u00d5":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104ZM221 746 157 797 189 840Q207 864 227.5 877.0Q248 890 276 890Q300 890 315.0 883.0Q330 876 347 862Q357 854 367.5 845.5Q378 837 393 837Q409 837 419.0 847.0Q429 857 438 868L455 890L519 839L487 796Q469 772 448.5 759.0Q428 746 400 746Q376 746 361.0 753.0Q346 760 329 774Q319 782 308.5 790.5Q298 799 283 799Q267 799 257.0 789.0Q247 779 238 768Z"],"\u00d6":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104ZM449 754Q415 754 391.5 775.5Q368 797 368 834Q368 871 391.5 892.5Q415 914 449 914Q484 914 507.0 892.5Q530 871 530 834Q530 797 507.0 775.5Q484 754 449 754ZM227 754Q193 754 169.5 775.5Q146 797 146 834Q146 871 169.5 892.5Q193 914 227 914Q262 914 285.0 892.5Q308 871 308 834Q308 797 285.0 775.5Q262 754 227 754Z"],"\u00d7":[620,96,524,"M177 138 96 219 228 350 96 481 177 562 310 431 443 562 524 481 392 350 524 219 443 138 310 269Z"],"\u00d8":[676,50,626,"M338 -14Q206 -14 128.0 58.5Q50 131 50 266V434Q50 569 128.0 641.5Q206 714 338 714Q470 714 548.0 641.5Q626 569 626 434V266Q626 131 548.0 58.5Q470 -14 338 -14ZM338 104Q412 104 453.0 147.0Q494 190 494 262V438Q494 510 453.0 553.0Q412 596 338 596Q265 596 223.5 553.0Q182 510 182 438V262Q182 190 223.5 147.0Q265 104 338 104ZM207 -93 124 -59 470 781 553 747Z"],"\u00d9":[672,62,610,"M336 -14Q250 -14 188.5 17.5Q127 49 94.5 107.5Q62 166 62 246V700H194V242Q194 178 230.5 141.0Q267 104 336 104Q405 104 441.5 141.0Q478 178 478 242V700H610V246Q610 166 577.5 107.5Q545 49 483.5 17.5Q422 -14 336 -14ZM302 758 198 888H344L414 758Z"],"\u00da":[672,62,610,"M336 -14Q250 -14 188.5 17.5Q127 49 94.5 107.5Q62 166 62 246V700H194V242Q194 178 230.5 141.0Q267 104 336 104Q405 104 441.5 141.0Q478 178 478 242V700H610V246Q610 166 577.5 107.5Q545 49 483.5 17.5Q422 -14 336 -14ZM258 758 328 888H474L370 758Z"],"\u00db":[672,62,610,"M336 -14Q250 -14 188.5 17.5Q127 49 94.5 107.5Q62 166 62 246V700H194V242Q194 178 230.5 141.0Q267 104 336 104Q405 104 441.5 141.0Q478 178 478 242V700H610V246Q610 166 577.5 107.5Q545 49 483.5 17.5Q422 -14 336 -14ZM144 758 258 888H414L528 758H394L345 824H327L278 758Z"],"\u00dc":[672,62,610,"M336 -14Q250 -14 188.5 17.5Q127 49 94.5 107.5Q62 166 62 246V700H194V242Q194 178 230.5 141.0Q267 104 336 104Q405 104 441.5 141.0Q478 178 478 242V700H610V246Q610 166 577.5 107.5Q545 49 483.5 17.5Q422 -14 336 -14ZM447 754Q413 754 389.5 775.5Q366 797 366 834Q366 871 389.5 892.5Q413 914 447 914Q482 914 505.0 892.5Q528 871 528 834Q528 797 505.0 775.5Q482 754 447 754ZM225 754Q191 754 167.5 775.5Q144 797 144 834Q144 871 167.5 892.5Q191 914 225 914Q260 914 283.0 892.5Q306 871 306 834Q306 797 283.0 775.5Q260 754 225 754Z"],"\u00dd":[624,8,616,"M246 0V241L8 700H155L303 400H321L469 700H616L378 241V0ZM234 758 304 888H450L346 758Z"],"\u00de":[604,66,578,"M198 138V258H341Q388 258 417.0 284.0Q446 310 446 355V365Q446 410 417.0 436.0Q388 462 341 462H198V582H354Q420 582 470.5 555.5Q521 529 549.5 481.0Q578 433 578 367V353Q578 288 548.5 239.5Q519 191 468.5 164.5Q418 138 354 138ZM66 0V700H198V0Z"],"\u00f7":[620,101,519,"M101 293V407H519V293ZM310 73Q274 73 249.0 98.5Q224 124 224 159Q224 194 249.0 219.5Q274 245 310 245Q346 245 371.0 219.5Q396 194 396 159Q396 124 371.0 98.5Q346 73 310 73ZM310 455Q274 455 249.0 480.5Q224 506 224 541Q224 576 249.0 601.5Q274 627 310 627Q346 627 371.0 601.5Q396 576 396 541Q396 506 371.0 480.5Q346 455 310 455Z"]},{" ":[257,0,0,""],"!":[253,58,194,"M86 187V700H167V187ZM126 -14Q97 -14 77.5 5.0Q58 24 58 54Q58 84 77.5 103.0Q97 122 126 122Q156 122 175.0 103.0Q194 84 194 54Q194 24 175.0 5.0Q156 -14 126 -14Z"],"\"":[425,58,366,"M75 468V518H104Q140 518 140 554V586H126Q97 586 77.5 604.0Q58 622 58 649Q58 678 77.5 696.0Q97 714 126 714Q155 714 174.0 695.0Q193 676 193 647V554Q193 468 107 468ZM248 468V518H277Q313 518 313 554V586H299Q270 586 250.5 604.0Q231 622 231 649Q231 678 250.5 696.0Q270 714 299 714Q328 714 347.0 695.0Q366 676 366 647V554Q366 468 280 468Z"],"#":[628,43,585,"M169 0V204H43V273H169V427H43V496H169V700H242V496H385V700H458V496H585V427H458V273H585V204H458V0H385V204H242V0ZM242 273H385V427H242Z"],"$":[613,48,564,"M313 -14Q237 -14 177.0 13.0Q117 40 82.5 94.5Q48 149 48 231V252H131V231Q131 144 182.0 101.5Q233 59 313 59Q395 59 438.0 96.0Q481 133 481 189Q481 228 462.0 251.0Q443 274 408.0 288.5Q373 303 326 314L273 327Q212 343 165.0 366.0Q118 389 91.5 426.5Q65 464 65 523Q65 582 95.0 625.0Q125 668 178.0 691.0Q231 714 302 714Q373 714 429.0 689.5Q485 665 518.0 617.5Q551 570 551 498V456H468V498Q468 549 446.5 580.0Q425 611 387.5 626.0Q350 641 302 641Q233 641 191.0 610.5Q149 580 149 524Q149 487 166.5 464.0Q184 441 217.0 426.5Q250 412 296 401L349 388Q409 375 458.0 352.5Q507 330 535.5 291.5Q564 253 564 191Q564 129 533.0 83.0Q502 37 445.5 11.5Q389 -14 313 -14ZM275 -116V816H352V-116Z"],"%":[772,35,738,"M135 -14 81 29 638 714 691 671ZM579 -13Q506 -13 462.5 29.5Q419 72 419 145V151Q419 224 462.5 266.5Q506 309 579 309Q650 309 694.0 266.5Q738 224 738 151V145Q738 72 694.5 29.5Q651 -13 579 -13ZM579 45Q621 45 645.5 72.0Q670 99 670 142V154Q670 198 645.5 224.5Q621 251 579 251Q536 251 511.5 224.5Q487 198 487 154V142Q487 99 511.5 72.0Q536 45 579 45ZM194 391Q121 391 78.0 434.0Q35 477 35 549V555Q35 628 78.0 670.5Q121 713 194 713Q266 713 309.5 670.5Q353 628 353 555V549Q353 477 309.5 434.0Q266 391 194 391ZM194 449Q236 449 261.0 476.0Q286 503 286 546V558Q286 602 261.0 628.5Q236 655 194 655Q151 655 126.5 628.5Q102 602 102 558V546Q102 503 126.5 476.0Q151 449 194 449Z"],"&":[604,44,579,"M250 0Q192 0 145.0 22.0Q98 44 71.0 85.0Q44 126 44 185Q44 229 61.0 262.0Q78 295 105.5 316.5Q133 338 164 349V360Q118 374 84.0 411.5Q50 449 50 514Q50 574 78.0 616.0Q106 658 152.0 679.0Q198 700 254 700H380V632H264Q208 632 169.5 601.5Q131 571 131 509Q131 467 149.5 440.0Q168 413 198.0 400.5Q228 388 264 388H402V495H481V388H579V319H481V0ZM260 68H402V319H260Q203 319 163.5 288.5Q124 258 124 194Q124 130 164.5 99.0Q205 68 260 68Z"],"'":[251,58,193,"M75 468V518H104Q140 518 140 554V586H126Q97 586 77.5 604.0Q58 622 58 649Q58 678 77.5 696.0Q97 714 126 714Q155 714 174.0 695.0Q193 676 193 647V554Q193 468 107 468Z"],"(":[379,60,369,"M369 -235Q273 -235 203.5 -201.0Q134 -167 97.0 -94.5Q60 -22 60 93V417Q60 533 97.0 605.0Q134 677 203.5 711.0Q273 745 369 745V676Q250 675 193.0 610.5Q136 546 136 412V98Q136 -35 193.0 -100.0Q250 -165 369 -166Z"],")":[377,7,317,"M7 -235V-166Q128 -165 184.0 -100.0Q240 -35 240 98V412Q240 546 184.0 610.5Q128 675 7 676V745Q104 745 173.0 711.0Q242 677 279.5 605.0Q317 533 317 417V93Q317 -22 279.5 -94.5Q242 -167 173.0 -201.0Q104 -235 7 -235Z"],"*":[520,47,473,"M47 460V514H132L201 505L206 516L150 558L90 619L128 656L188 596L231 541L242 546L233 615V700H287V615L278 546L289 541L332 596L392 656L430 619L370 558L314 516L319 505L388 514H473V460H388L319 468L314 458L370 415L430 355L392 317L332 377L289 433L278 428L287 359V274H233V359L242 428L231 433L188 377L128 317L90 355L150 415L206 458L201 468L132 460Z"],"+":[620,100,520,"M272 140V314H100V386H272V560H348V386H520V314H348V140Z"],",":[251,58,193,"M75 -125V-75H104Q140 -75 140 -39V-7H126Q97 -7 77.5 11.0Q58 29 58 56Q58 85 77.5 103.0Q97 121 126 121Q155 121 174.0 102.0Q193 83 193 54V-39Q193 -125 107 -125Z"],"-":[455,79,375,"M79 221V294H375V221Z"],".":[253,58,194,"M126 -14Q97 -14 77.5 5.0Q58 24 58 54Q58 84 77.5 103.0Q97 122 126 122Q156 122 175.0 103.0Q194 84 194 54Q194 24 175.0 5.0Q156 -14 126 -14Z"],"/":[370,0,373,"M0 -200 294 700H373L79 -200Z"],"0":[641,60,581,"M320 -14Q201 -14 130.5 56.5Q60 127 60 268V432Q60 572 130.5 643.0Q201 714 320 714Q440 714 510.5 643.0Q581 572 581 432V268Q581 127 510.5 56.5Q440 -14 320 -14ZM320 59Q410 59 455.0 113.0Q500 167 500 264V437Q500 534 454.0 587.5Q408 641 320 641Q232 641 186.5 587.0Q141 533 141 437V264Q141 166 186.0 112.5Q231 59 320 59Z"],"1":[418,18,338,"M257 0V646H242L106 397H18L185 700H338V0Z"],"2":[603,53,554,"M53 0V73Q53 148 79.5 193.0Q106 238 153.5 265.5Q201 293 267 313L322 330Q367 344 401.0 364.5Q435 385 454.0 416.5Q473 448 473 494V498Q473 564 427.0 602.5Q381 641 309 641Q233 641 185.0 600.5Q137 560 137 478V464H57V477Q57 553 90.0 606.0Q123 659 180.0 686.5Q237 714 309 714Q381 714 436.5 687.0Q492 660 523.0 612.0Q554 564 554 500V491Q554 423 527.0 378.5Q500 334 452.5 306.0Q405 278 341 258L287 241Q236 225 202.5 207.5Q169 190 152.0 163.0Q135 136 135 90V73H548V0Z"],"3":[604,45,553,"M303 -14Q229 -14 170.5 14.0Q112 42 78.5 95.0Q45 148 45 223V242H126V224Q126 147 175.0 103.0Q224 59 303 59Q383 59 427.5 100.5Q472 142 472 205V213Q472 259 450.0 287.5Q428 316 390.5 329.5Q353 343 308 343H194V444L461 615V627H62V700H547V587L286 419V407H336Q395 407 444.5 385.5Q494 364 523.5 321.5Q553 279 553 215V204Q553 138 522.0 89.0Q491 40 435.0 13.0Q379 -14 303 -14Z"],"4":[625,32,598,"M397 0V143H32V239L326 700H478V216H598V143H478V0ZM113 216H397V651H383L113 228Z"],"5":[599,51,551,"M302 -14Q225 -14 169.0 15.5Q113 45 82.0 97.5Q51 150 51 219V231H132V222Q132 143 178.0 101.0Q224 59 300 59Q380 59 425.0 104.0Q470 149 470 227V236Q470 311 426.5 355.5Q383 400 314 400Q274 400 248.0 387.5Q222 375 207.0 356.5Q192 338 182 321H72V700H532V627H153V385H167Q178 405 197.5 424.0Q217 443 250.0 456.0Q283 469 332 469Q393 469 442.5 441.0Q492 413 521.5 361.0Q551 309 551 237V226Q551 155 521.0 101.0Q491 47 435.0 16.5Q379 -14 302 -14Z"],"6":[612,60,561,"M310 -14Q238 -14 181.5 14.5Q125 43 92.5 96.0Q60 149 60 222V466Q60 545 91.0 600.0Q122 655 178.5 684.5Q235 714 313 714Q390 714 444.5 686.5Q499 659 527.5 611.5Q556 564 556 502H474Q474 564 434.0 602.5Q394 641 313 641Q231 641 186.0 596.5Q141 552 141 474V377H155Q173 407 215.0 432.5Q257 458 332 458Q395 458 447.0 430.0Q499 402 530.0 351.0Q561 300 561 230V218Q561 147 528.5 95.0Q496 43 439.0 14.5Q382 -14 310 -14ZM310 59Q386 59 433.0 102.0Q480 145 480 219V227Q480 277 458.5 313.0Q437 349 399.0 369.5Q361 390 310 390Q260 390 222.0 369.5Q184 349 162.5 313.0Q141 277 141 227V219Q141 145 188.0 102.0Q235 59 310 59Z"],"7":[564,32,533,"M152 0V25Q152 60 158.0 84.0Q164 108 181 141L448 616V627H32V700H533V604L254 104Q242 83 237.5 66.0Q233 49 233 23V0Z"],"8":[623,46,576,"M311 -14Q230 -14 170.5 10.5Q111 35 78.5 79.5Q46 124 46 184V195Q46 247 68.0 281.0Q90 315 121.5 333.5Q153 352 180 357V370Q153 378 124.5 396.0Q96 414 77.5 445.0Q59 476 59 521V532Q59 589 91.5 629.5Q124 670 181.0 692.0Q238 714 311 714Q385 714 441.5 692.0Q498 670 530.5 629.5Q563 589 563 532V521Q563 476 545.0 445.0Q527 414 499.0 396.0Q471 378 443 370V357Q471 352 502.0 333.5Q533 315 554.5 281.0Q576 247 576 195V184Q576 124 544.0 79.5Q512 35 452.5 10.5Q393 -14 311 -14ZM311 59Q396 59 445.5 92.0Q495 125 495 188V196Q495 259 446.0 292.0Q397 325 311 325Q226 325 177.0 292.0Q128 259 128 196V188Q128 125 177.5 92.0Q227 59 311 59ZM311 398Q391 398 436.5 428.5Q482 459 482 515V523Q482 580 436.0 610.5Q390 641 311 641Q232 641 186.0 610.5Q140 580 140 523V515Q140 459 186.0 428.5Q232 398 311 398Z"],"9":[612,51,552,"M299 -14Q222 -14 167.5 13.5Q113 41 85.0 89.0Q57 137 57 198H138Q138 136 179.0 97.5Q220 59 299 59Q382 59 426.5 103.5Q471 148 471 226V323H458Q439 293 397.5 267.5Q356 242 281 242Q218 242 165.5 270.0Q113 298 82.0 349.0Q51 400 51 470V482Q51 554 84.0 605.5Q117 657 173.5 685.5Q230 714 302 714Q375 714 431.5 685.5Q488 657 520.0 604.5Q552 552 552 478V234Q552 156 521.5 100.5Q491 45 434.0 15.5Q377 -14 299 -14ZM302 310Q352 310 390.0 330.5Q428 351 449.5 387.5Q471 424 471 473V481Q471 556 424.5 598.5Q378 641 302 641Q226 641 179.0 598.5Q132 556 132 481V473Q132 424 153.5 387.5Q175 351 213.5 330.5Q252 310 302 310Z"],":":[253,58,194,"M126 -14Q97 -14 77.5 5.0Q58 24 58 54Q58 84 77.5 103.0Q97 122 126 122Q156 122 175.0 103.0Q194 84 194 54Q194 24 175.0 5.0Q156 -14 126 -14ZM126 367Q97 367 77.5 386.0Q58 405 58 435Q58 465 77.5 484.0Q97 503 126 503Q156 503 175.0 484.0Q194 465 194 435Q194 405 175.0 386.0Q156 367 126 367Z"],";":[253,58,194,"M126 367Q97 367 77.5 386.0Q58 405 58 435Q58 465 77.5 484.0Q97 503 126 503Q156 503 175.0 484.0Q194 465 194 435Q194 405 175.0 386.0Q156 367 126 367ZM76 -125V-75H105Q141 -75 141 -39V-7H127Q98 -7 78.5 11.0Q59 29 59 56Q59 85 78.5 103.0Q98 121 127 121Q156 121 175.0 102.0Q194 83 194 54V-39Q194 -125 108 -125Z"],"<":[620,100,520,"M520 130 100 299V401L520 570V486L181 356V344L520 214Z"],"=":[620,100,520,"M100 389V461H520V389ZM100 239V311H520V239Z"],">":[620,100,520,"M100 130V214L440 344V356L100 486V570L520 401V299Z"],"?":[580,43,534,"M237 187V248Q237 294 254.0 320.5Q271 347 314 366L342 378Q394 400 423.0 430.5Q452 461 452 516Q452 557 431.0 585.0Q410 613 374.0 628.0Q338 643 293 643Q248 643 209.5 627.5Q171 612 147.5 580.5Q124 549 124 501V466H43V501Q43 570 75.5 617.5Q108 665 164.5 689.5Q221 714 293 714Q364 714 418.5 688.5Q473 663 503.5 618.5Q534 574 534 516Q534 459 512.5 421.5Q491 384 457.0 359.5Q423 335 382 317L355 305Q336 297 328.0 284.0Q320 271 320 247V187ZM280 -14Q250 -14 231.0 5.0Q212 24 212 54Q212 84 231.0 103.0Q250 122 280 122Q309 122 328.5 103.0Q348 84 348 54Q348 24 328.5 5.0Q309 -14 280 -14Z"],"@":[1026,77,953,"M532 -200Q398 -200 295.5 -148.0Q193 -96 135.0 2.5Q77 101 77 242V263Q77 403 132.0 501.5Q187 600 285.5 652.0Q384 704 514 704H535Q659 704 753.0 653.5Q847 603 900.0 510.0Q953 417 953 287V253Q953 126 906.5 63.0Q860 0 775 0H742Q701 0 680.0 18.5Q659 37 659 68V78H645Q637 57 619.5 36.5Q602 16 572.5 2.0Q543 -12 497 -12Q438 -12 391.0 20.0Q344 52 317.5 108.0Q291 164 291 233V251Q291 322 317.0 377.0Q343 432 389.0 464.0Q435 496 494 496Q539 496 568.0 483.5Q597 471 614.0 452.0Q631 433 641 414H655V484H732V96Q732 81 737.5 75.0Q743 69 757 69H769Q825 69 849.5 112.5Q874 156 874 257V285Q874 396 833.0 473.5Q792 551 716.0 592.0Q640 633 534 633H517Q408 633 327.0 591.0Q246 549 201.0 466.0Q156 383 156 260V244Q156 122 203.5 38.5Q251 -45 337.0 -87.0Q423 -129 536 -129H732V-200ZM512 59Q575 59 615.0 106.0Q655 153 655 237V247Q655 331 615.0 378.5Q575 426 512 426Q449 426 409.0 378.0Q369 330 369 248V236Q369 155 409.0 107.0Q449 59 512 59Z"],"A":[630,25,605,"M25 0 241 700H389L605 0H518L464 177H166L112 0ZM187 253H442L322 649H308Z"],"B":[661,47,608,"M47 0V75H145V625H47V700H398Q459 700 506.5 678.0Q554 656 580.5 616.5Q607 577 607 524V516Q607 467 588.0 435.5Q569 404 543.0 386.5Q517 369 492 361V347Q517 341 544.0 323.5Q571 306 589.5 274.0Q608 242 608 193V183Q608 126 580.5 84.5Q553 43 505.5 21.5Q458 0 397 0ZM229 76H388Q454 76 489.0 107.0Q524 138 524 191V200Q524 253 489.0 284.0Q454 315 388 315H229ZM229 391H391Q451 391 487.0 421.5Q523 452 523 502V512Q523 563 487.5 593.5Q452 624 391 624H229Z"],"C":[642,60,590,"M333 -14Q208 -14 134.0 58.5Q60 131 60 270V430Q60 569 134.0 641.5Q208 714 333 714Q457 714 523.5 645.0Q590 576 590 456V451H507V459Q507 538 464.5 588.5Q422 639 333 639Q244 639 194.0 584.5Q144 530 144 432V268Q144 170 194.0 115.5Q244 61 333 61Q422 61 464.5 111.5Q507 162 507 241V257H590V244Q590 124 523.5 55.0Q457 -14 333 -14Z"],"D":[663,47,609,"M47 0V75H145V625H47V700H320Q458 700 533.5 630.0Q609 560 609 415V285Q609 139 533.5 69.5Q458 0 320 0ZM229 76H320Q422 76 474.0 126.0Q526 176 526 281V418Q526 525 474.0 574.0Q422 623 320 623H229Z"],"E":[563,80,516,"M80 0V700H511V624H164V390H483V314H164V76H516V0Z"],"F":[540,80,503,"M80 0V700H503V624H164V389H476V313H164V0Z"],"G":[660,60,587,"M324 -14Q246 -14 186.5 18.5Q127 51 93.5 114.0Q60 177 60 270V430Q60 569 134.0 641.5Q208 714 333 714Q457 714 522.0 646.0Q587 578 587 464V459H504V466Q504 516 486.0 555.0Q468 594 430.0 616.5Q392 639 333 639Q244 639 194.0 584.5Q144 530 144 432V268Q144 170 194.0 115.5Q244 61 334 61Q422 61 463.5 111.0Q505 161 505 244V261H293V333H587V0H511V76H497Q486 54 466.0 33.0Q446 12 412.0 -1.0Q378 -14 324 -14Z"],"H":[656,80,576,"M80 0V700H164V389H492V700H576V0H492V313H164V0Z"],"I":[244,80,164,"M80 0V700H164V0Z"],"J":[594,41,550,"M263 -14Q160 -14 100.5 44.0Q41 102 41 210V264H124V210Q124 145 158.5 104.0Q193 63 262 63Q332 63 361.0 103.5Q390 144 390 210V624H267V700H550V624H474V210Q474 101 420.0 43.5Q366 -14 263 -14Z"],"K":[610,80,598,"M80 0V700H164V395H178L474 700H586L245 354L598 0H483L178 311H164V0Z"],"L":[546,80,518,"M80 0V700H164V76H518V0Z"],"M":[865,80,785,"M80 0V700H240L426 53H439L625 700H785V0H704V645H690L505 0H360L175 645H161V0Z"],"N":[664,80,583,"M80 0V700H243L487 53H500V700H583V0H420L177 648H163V0Z"],"O":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61Z"],"P":[601,80,568,"M80 0V700H348Q411 700 460.5 675.5Q510 651 539.0 606.0Q568 561 568 497V484Q568 421 538.5 375.5Q509 330 459.0 306.0Q409 282 348 282H164V0ZM164 358H339Q406 358 445.0 391.5Q484 425 484 486V496Q484 557 445.5 590.5Q407 624 339 624H164Z"],"Q":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61ZM375 -162Q338 -162 315.5 -139.5Q293 -117 293 -78V0H375V-63Q375 -93 403 -93H469V-162Z"],"R":[631,80,583,"M80 0V700H363Q428 700 477.5 677.5Q527 655 555.0 613.5Q583 572 583 514V503Q583 434 550.0 394.0Q517 354 472 340V326Q508 325 531.5 302.5Q555 280 555 235V0H472V225Q472 255 455.5 271.0Q439 287 406 287H164V0ZM164 363H355Q424 363 461.5 396.5Q499 430 499 490V497Q499 557 462.0 590.5Q425 624 355 624H164Z"],"S":[613,48,564,"M313 -14Q237 -14 177.0 13.0Q117 40 82.5 94.5Q48 149 48 231V252H131V231Q131 144 182.0 101.5Q233 59 313 59Q395 59 438.0 96.0Q481 133 481 189Q481 228 461.5 251.0Q442 274 407.0 288.5Q372 303 325 314L273 327Q212 343 165.0 366.0Q118 389 91.5 426.5Q65 464 65 523Q65 582 94.5 625.0Q124 668 177.5 691.0Q231 714 301 714Q372 714 428.5 689.5Q485 665 517.5 617.5Q550 570 550 498V456H467V498Q467 549 445.5 580.0Q424 611 386.5 626.0Q349 641 301 641Q232 641 190.0 610.5Q148 580 148 524Q148 487 166.0 464.0Q184 441 217.0 426.5Q250 412 296 401L348 388Q409 375 457.5 352.5Q506 330 535.0 291.5Q564 253 564 191Q564 129 533.0 83.0Q502 37 445.5 11.5Q389 -14 313 -14Z"],"T":[588,27,561,"M252 0V624H27V700H561V624H336V0Z"],"U":[666,75,592,"M333 -14Q255 -14 197.0 14.0Q139 42 107.0 97.5Q75 153 75 234V700H158V233Q158 147 204.0 104.0Q250 61 333 61Q416 61 462.0 104.0Q508 147 508 233V700H592V234Q592 153 560.0 97.5Q528 42 469.5 14.0Q411 -14 333 -14Z"],"V":[619,25,594,"M236 0 25 700H112L303 51H316L507 700H594L383 0Z"],"W":[875,37,838,"M151 0 37 700H121L220 54H234L363 700H513L641 54H655L754 700H838L724 0H574L445 650H431L302 0Z"],"X":[638,32,606,"M32 0 258 353 35 700H134L312 411H325L504 700H602L380 353L606 0H508L325 295H312L130 0Z"],"Y":[610,14,596,"M263 0V267L14 700H110L298 364H312L500 700H596L347 267V0Z"],"Z":[577,50,531,"M50 0V111L440 613V625H62V700H523V589L133 87V75H531V0Z"],"[":[335,83,316,"M161 -235Q126 -235 104.5 -212.5Q83 -190 83 -156V666Q83 700 104.5 722.5Q126 745 161 745H316V676H186Q159 676 159 646V-136Q159 -166 186 -166H316V-235Z"],"\\":[370,-3,371,"M291 -200 -3 700H77L371 -200Z"],"]":[335,19,252,"M19 -235V-166H149Q176 -166 176 -136V646Q176 676 149 676H19V745H175Q209 745 230.5 722.5Q252 700 252 666V-156Q252 -190 230.5 -212.5Q209 -235 175 -235Z"],"^":[620,74,546,"M74 424 248 700H372L546 424H452L316 646H304L169 424Z"],"_":[620,77,543,"M77 -122V-49H543V-122Z"],"`":[280,54,226,"M150 563 54 700H150L226 563Z"],"{":[432,39,413,"M257 -235Q224 -235 201.5 -212.5Q179 -190 179 -156V167Q179 217 125 217H39V293H125Q179 293 179 343V666Q179 700 201.5 722.5Q224 745 257 745H413V676H283Q256 676 256 646V342Q256 306 236.5 284.0Q217 262 182 262H175V248H182Q217 248 236.5 226.0Q256 204 256 168V-136Q256 -166 283 -166H413V-235Z"],"|":[240,80,159,"M80 -246V806H159V-246Z"],"}":[432,19,393,"M19 -235V-166H149Q176 -166 176 -136V168Q176 204 195.5 226.0Q215 248 250 248H257V262H250Q215 262 195.5 284.0Q176 306 176 342V646Q176 676 149 676H19V745H175Q208 745 230.0 722.5Q252 700 252 666V343Q252 293 306 293H393V217H306Q252 217 252 167V-156Q252 -190 230.0 -212.5Q208 -235 175 -235Z"],"~":[620,83,536,"M130 269 83 326 176 399Q194 414 213.0 425.0Q232 436 256 436Q285 436 302.0 421.0Q319 406 334 383Q345 366 352.5 357.0Q360 348 373 348Q384 348 392.0 352.5Q400 357 409 365L490 431L536 374L443 301Q426 287 407.0 275.5Q388 264 363 264Q334 264 317.5 279.0Q301 294 286 317Q275 335 268.0 343.5Q261 352 247 352Q236 352 228.5 347.5Q221 343 211 335Z"],"\u00a1":[253,58,194,"M86 -200V302H167V-200ZM126 503Q156 503 175.0 484.0Q194 465 194 435Q194 405 175.0 386.0Q156 367 126 367Q97 367 77.5 386.0Q58 405 58 435Q58 465 77.5 484.0Q97 503 126 503Z"],"\u00a2":[599,60,547,"M309 -14Q238 -14 181.5 16.5Q125 47 92.5 104.0Q60 161 60 239V250Q60 329 92.5 385.5Q125 442 181.5 472.5Q238 503 309 503Q379 503 428.5 477.0Q478 451 506.5 408.0Q535 365 543 316L466 300Q461 336 443.0 366.0Q425 396 392.0 414.0Q359 432 310 432Q261 432 222.5 410.0Q184 388 161.5 347.0Q139 306 139 249V240Q139 183 161.5 142.0Q184 101 222.5 79.0Q261 57 310 57Q383 57 421.5 95.0Q460 133 470 189L547 172Q537 124 507.5 81.0Q478 38 428.5 12.0Q379 -14 309 -14ZM274 -116V612H348V-116Z"],"\u00a3":[628,59,564,"M59 0V73H133V308H63V375H133V499Q133 604 190.5 659.0Q248 714 346 714Q445 714 502.0 659.0Q559 604 559 499V439H479V499Q479 565 444.5 603.0Q410 641 346 641Q283 641 248.5 603.0Q214 565 214 499V375H339V308H214V73H564V0Z"],"\u00a4":[620,51,570,"M103 91 51 143 110 202Q85 233 72.5 270.5Q60 308 60 350Q60 392 72.5 430.0Q85 468 110 498L51 558L103 610L162 550Q193 573 230.5 586.5Q268 600 310 600Q352 600 390.0 586.5Q428 573 458 550L518 610L570 558L510 498Q533 468 546.5 430.0Q560 392 560 350Q560 308 546.5 270.5Q533 233 510 202L570 143L518 91L458 150Q428 125 390.0 112.5Q352 100 310 100Q268 100 230.5 112.5Q193 125 162 150ZM310 171Q360 171 400.0 194.5Q440 218 463.5 258.0Q487 298 487 350Q487 403 463.5 443.0Q440 483 400.0 506.5Q360 530 310 530Q260 530 220.0 506.5Q180 483 156.5 442.5Q133 402 133 350Q133 298 156.5 257.5Q180 217 220.5 194.0Q261 171 310 171Z"],"\u00a5":[620,16,604,"M268 0V285L253 292L16 700H114L303 365H317L506 700H604L367 292L352 285V0ZM106 151V218H514V151ZM106 276V343H514V276Z"],"\u00a6":[240,80,159,"M80 366V806H159V366ZM80 -246V194H159V-246Z"],"\u00a7":[498,43,445,"M256 -14Q157 -14 100.0 39.5Q43 93 43 184V204H117V188Q117 126 152.5 90.0Q188 54 257 54Q311 54 340.0 80.5Q369 107 369 148Q369 191 340.0 211.5Q311 232 244 243Q153 259 109.5 294.5Q66 330 66 394Q66 418 72.5 438.0Q79 458 93 476Q66 511 66 560V565Q66 612 90.5 645.0Q115 678 155.5 696.0Q196 714 245 714Q331 714 385.0 672.0Q439 630 439 552V520H365V546Q365 579 349.0 601.0Q333 623 306.5 634.5Q280 646 247 646Q202 646 171.5 625.5Q141 605 141 564Q141 517 177.5 497.0Q214 477 274 464Q358 447 401.5 414.0Q445 381 445 320Q445 270 421 236Q432 218 438.0 198.5Q444 179 444 156V149Q444 77 396.5 31.5Q349 -14 256 -14ZM361 283Q365 290 367.5 297.5Q370 305 370 316Q370 351 340.0 369.5Q310 388 245 400Q218 405 194.0 413.0Q170 421 151 429Q141 415 141 394Q141 358 172.0 340.0Q203 322 271 310Q303 304 323.5 298.0Q344 292 361 283Z"],"\u00a8":[415,54,361,"M301 564Q276 564 259.0 580.5Q242 597 242 624Q242 651 259.0 667.0Q276 683 301 683Q328 683 344.5 667.0Q361 651 361 624Q361 597 344.5 580.5Q328 564 301 564ZM114 564Q88 564 71.0 580.5Q54 597 54 624Q54 651 71.0 667.0Q88 683 114 683Q140 683 157.0 667.0Q174 651 174 624Q174 597 157.0 580.5Q140 564 114 564Z"],"\u00a9":[704,60,644,"M346 -12Q260 -12 195.5 21.5Q131 55 95.5 123.0Q60 191 60 295V405Q60 509 95.5 577.0Q131 645 195.5 678.5Q260 712 346 712H359Q446 712 510.0 678.5Q574 645 609.0 577.0Q644 509 644 405V295Q644 191 609.0 123.0Q574 55 510.0 21.5Q446 -12 359 -12ZM348 53H358Q460 53 517.5 111.5Q575 170 575 295V405Q575 530 517.5 588.5Q460 647 358 647H348Q245 647 187.5 588.5Q130 530 130 405V295Q130 170 187.5 111.5Q245 53 348 53ZM358 133Q290 133 250.5 173.0Q211 213 211 291V407Q211 487 251.5 528.0Q292 569 356 569Q425 569 461.0 528.5Q497 488 497 424V405H428V430Q428 462 412.0 484.0Q396 506 357 506Q324 506 302.0 484.5Q280 463 280 422V276Q280 237 303.0 217.0Q326 197 357 197Q391 197 409.5 216.0Q428 235 428 275V296H497V277Q497 213 462.0 173.0Q427 133 358 133Z"],"\u00ab":[683,52,614,"M608 20 319 201V293L608 474H614V389L392 253V241L614 106V20ZM340 20 52 201V293L340 474H346V389L125 253V241L346 106V20Z"],"\u00ac":[620,101,519,"M448 215V314H101V386H519V215Z"],"\u00ad":[455,79,375,"M79 221V294H375V221Z"],"\u00ae":[531,56,476,"M266 298Q206 298 158.5 324.5Q111 351 83.5 398.0Q56 445 56 506Q56 567 83.5 614.0Q111 661 158.5 687.5Q206 714 266 714Q326 714 373.5 687.5Q421 661 448.5 614.0Q476 567 476 506Q476 445 448.5 398.0Q421 351 373.5 324.5Q326 298 266 298ZM266 337Q342 337 388.5 383.5Q435 430 435 506Q435 582 388.5 628.5Q342 675 266 675Q190 675 143.5 628.5Q97 582 97 506Q97 430 143.5 383.5Q190 337 266 337ZM194 397V619H279Q316 619 335.0 600.5Q354 582 354 558Q354 538 344.5 524.0Q335 510 314 502V494Q331 493 338.5 483.0Q346 473 346 459V397H307V458Q307 479 286 479H233V397ZM233 515H280Q297 515 306.0 525.5Q315 536 315 550Q315 564 306.0 574.0Q297 584 280 584H233Z"],"\u00af":[417,54,362,"M54 575V640H362V575Z"],"\u00b0":[381,36,345,"M191 408Q147 408 112.0 427.5Q77 447 56.5 482.0Q36 517 36 561Q36 606 56.5 640.5Q77 675 112.0 694.5Q147 714 191 714Q234 714 269.0 694.5Q304 675 324.5 640.5Q345 606 345 561Q345 517 324.5 482.0Q304 447 269.0 427.5Q234 408 191 408ZM191 474Q229 474 252.5 498.0Q276 522 276 561Q276 601 252.5 624.5Q229 648 191 648Q153 648 129.0 624.5Q105 601 105 561Q105 522 129.0 498.0Q153 474 191 474Z"],"\u00b1":[620,100,520,"M272 148V314H100V387H272V553H348V387H520V314H348V148ZM100 0V73H520V0Z"],"\u00b2":[366,27,335,"M27 350V381Q27 435 61.5 469.0Q96 503 166 519Q220 531 246.5 548.5Q273 566 273 596Q273 625 249.5 642.5Q226 660 187 660Q148 660 122.0 641.0Q96 622 93 581L30 585Q36 649 79.0 681.0Q122 713 187 713Q253 713 294.0 681.5Q335 650 335 596Q335 541 300.0 514.0Q265 487 202 473Q148 461 123.0 446.0Q98 431 94 403H333V350Z"],"\u00b3":[376,27,342,"M187 337Q123 337 77.0 369.0Q31 401 27 462L90 468Q93 430 121.0 410.0Q149 390 187 390Q228 390 253.5 409.0Q279 428 279 458Q279 491 255.0 506.0Q231 521 185 521H124V576L246 636V647H35V700H341V637L213 573V562Q274 560 308.0 535.0Q342 510 342 457Q342 421 322.0 394.0Q302 367 266.5 352.0Q231 337 187 337Z"],"\u00b4":[280,54,226,"M54 555 131 691H226L130 555Z"],"\u00b6":[577,27,497,"M261 0V305H246Q182 305 132.5 328.5Q83 352 55.0 395.0Q27 438 27 497V508Q27 568 55.5 611.0Q84 654 134.0 677.0Q184 700 248 700H497V0H423V631H335V0ZM245 373H261V631H245Q175 631 138.0 596.0Q101 561 101 506V500Q101 445 138.0 409.0Q175 373 245 373Z"],"\u00b7":[187,25,161,"M93 219Q64 219 44.5 238.0Q25 257 25 287Q25 317 44.5 336.0Q64 355 93 355Q123 355 142.0 336.0Q161 317 161 287Q161 257 142.0 238.0Q123 219 93 219Z"],"\u00b8":[323,54,269,"M159 -205Q129 -205 102.0 -197.0Q75 -189 54 -176L78 -126Q95 -136 114.5 -143.0Q134 -150 158 -150Q178 -150 192.0 -142.0Q206 -134 206 -116Q206 -100 193.5 -92.0Q181 -84 157 -84H120L130 21H188L182 -45Q221 -45 245.0 -65.0Q269 -85 269 -123Q269 -151 254.0 -169.5Q239 -188 214.0 -196.5Q189 -205 159 -205Z"],"\u00b9":[251,19,202,"M140 350V633H127L83 544H19L99 700H202V350Z"],"\u00bb":[683,69,631,"M337 20V106L558 241V253L337 389V474H343L631 293V201L343 20ZM69 20V106L291 241V253L69 389V474H75L364 293V201L75 20Z"],"\u00bc":[815,19,798,"M140 350V633H127L83 544H19L99 700H202V350ZM115 -11 68 27 624 711 671 673ZM658 0V83H443V147L613 350H721V136H797V83H721V0ZM516 136H658V301H646L516 147Z"],"\u00bd":[823,19,792,"M140 350V633H127L83 544H19L99 700H202V350ZM115 -11 68 27 624 711 671 673ZM484 0V31Q484 85 518.5 119.0Q553 153 623 169Q677 181 703.5 198.5Q730 216 730 246Q730 275 706.5 292.5Q683 310 644 310Q605 310 579.0 291.0Q553 272 550 231L487 235Q493 299 536.0 331.0Q579 363 644 363Q710 363 751.0 331.5Q792 300 792 246Q792 191 757.0 164.0Q722 137 659 123Q605 111 580.0 96.0Q555 81 551 53H790V0Z"],"\u00be":[895,27,877,"M187 337Q123 337 77.0 369.0Q31 401 27 462L90 468Q93 430 121.0 410.0Q149 390 187 390Q228 390 253.5 409.0Q279 428 279 458Q279 491 255.0 506.0Q231 521 185 521H124V576L246 636V647H35V700H341V637L213 573V562Q274 560 308.0 535.0Q342 510 342 457Q342 421 322.0 394.0Q302 367 266.5 352.0Q231 337 187 337ZM195 -11 148 27 704 711 751 673ZM738 0V83H523V147L693 350H801V136H877V83H801V0ZM596 136H738V301H726L596 147Z"],"\u00bf":[580,46,538,"M287 -215Q216 -215 161.5 -189.5Q107 -164 76.5 -119.0Q46 -74 46 -17Q46 39 67.5 76.5Q89 114 123.5 139.0Q158 164 198 182L226 194Q245 202 252.5 215.0Q260 228 260 252V302H343V251Q343 205 326.5 178.5Q310 152 266 133L238 120Q187 98 157.5 68.5Q128 39 128 -17Q128 -57 149.0 -86.0Q170 -115 206.5 -130.0Q243 -145 287 -145Q333 -145 371.0 -129.5Q409 -114 432.5 -82.0Q456 -50 456 -3V33H538V-3Q538 -70 505.0 -118.0Q472 -166 415.5 -190.5Q359 -215 287 -215ZM300 503Q329 503 348.5 484.0Q368 465 368 435Q368 405 348.5 386.0Q329 367 300 367Q270 367 251.0 386.0Q232 405 232 435Q232 465 251.0 484.0Q270 503 300 503Z"],"\u00c0":[630,25,605,"M25 0 241 700H389L605 0H518L464 177H166L112 0ZM187 253H442L322 649H308ZM295 761 206 882H304L371 761Z"],"\u00c1":[630,25,605,"M25 0 241 700H389L605 0H518L464 177H166L112 0ZM187 253H442L322 649H308ZM259 758 326 879H424L336 758Z"],"\u00c2":[630,25,605,"M25 0 241 700H389L605 0H518L464 177H166L112 0ZM187 253H442L322 649H308ZM140 758 267 879H362L489 758H392L321 831H308L237 758Z"],"\u00c3":[630,25,605,"M25 0 241 700H389L605 0H518L464 177H166L112 0ZM187 253H442L322 649H308ZM196 758 149 790 181 840Q194 859 211.0 871.5Q228 884 254 884Q277 884 294.5 874.0Q312 864 331 844Q344 831 353.0 823.5Q362 816 374 816Q386 816 393.5 823.0Q401 830 408 840L434 881L481 849L449 799Q437 781 420.0 768.0Q403 755 377 755Q353 755 336.0 765.0Q319 775 300 795Q287 808 278.0 815.0Q269 822 257 822Q245 822 237.0 815.0Q229 808 222 798Z"],"\u00c4":[630,25,605,"M25 0 241 700H389L605 0H518L464 177H166L112 0ZM187 253H442L322 649H308ZM414 760Q388 760 371.0 776.5Q354 793 354 819Q354 846 371.0 862.0Q388 878 414 878Q440 878 456.5 862.0Q473 846 473 819Q473 793 456.5 776.5Q440 760 414 760ZM216 760Q190 760 173.0 776.5Q156 793 156 819Q156 846 173.0 862.0Q190 878 216 878Q242 878 259.0 862.0Q276 846 276 819Q276 793 259.0 776.5Q242 760 216 760Z"],"\u00c5":[630,25,605,"M25 0 241 700H389L605 0H518L464 177H166L112 0ZM187 253H442L322 649H308ZM315 748Q274 748 245.0 774.5Q216 801 216 844Q216 886 245.0 912.5Q274 939 314 939Q356 939 385.0 912.5Q414 886 414 844Q414 801 385.0 774.5Q356 748 315 748ZM315 801Q335 801 346.5 813.0Q358 825 358 844Q358 862 346.5 874.5Q335 887 315 887Q295 887 283.5 874.5Q272 862 272 844Q272 825 283.5 813.0Q295 801 315 801Z"],"\u00c6":[831,25,783,"M388 0V700H779V624H472V390H751V314H472V76H783V0ZM25 0 310 700H388V653H375L214 253H388V177H185L114 0Z"],"\u00c7":[642,60,590,"M333 -14Q208 -14 134.0 58.5Q60 131 60 270V430Q60 569 134.0 641.5Q208 714 333 714Q457 714 523.5 645.0Q590 576 590 456V451H507V459Q507 538 464.5 588.5Q422 639 333 639Q244 639 194.0 584.5Q144 530 144 432V268Q144 170 194.0 115.5Q244 61 333 61Q422 61 464.5 111.5Q507 162 507 241V257H590V244Q590 124 523.5 55.0Q457 -14 333 -14ZM334 -205Q304 -205 277.0 -197.0Q250 -189 229 -176L253 -126Q270 -136 289.5 -143.0Q309 -150 333 -150Q353 -150 367.0 -142.0Q381 -134 381 -116Q381 -100 368.5 -92.0Q356 -84 332 -84H295L305 21H363L357 -45Q396 -45 420.0 -65.0Q444 -85 444 -123Q444 -151 429.0 -169.5Q414 -188 389.0 -196.5Q364 -205 334 -205Z"],"\u00c8":[563,80,516,"M80 0V700H511V624H164V390H483V314H164V76H516V0ZM282 761 193 882H291L358 761Z"],"\u00c9":[563,80,516,"M80 0V700H511V624H164V390H483V314H164V76H516V0ZM245 758 312 879H410L322 758Z"],"\u00ca":[563,80,516,"M80 0V700H511V624H164V390H483V314H164V76H516V0ZM127 758 254 879H349L476 758H379L308 831H295L224 758Z"],"\u00cb":[563,80,516,"M80 0V700H511V624H164V390H483V314H164V76H516V0ZM401 760Q375 760 358.0 776.5Q341 793 341 819Q341 846 358.0 862.0Q375 878 401 878Q427 878 443.5 862.0Q460 846 460 819Q460 793 443.5 776.5Q427 760 401 760ZM203 760Q177 760 160.0 776.5Q143 793 143 819Q143 846 160.0 862.0Q177 878 203 878Q229 878 246.0 862.0Q263 846 263 819Q263 793 246.0 776.5Q229 760 203 760Z"],"\u00cc":[244,13,178,"M80 0V700H164V0ZM102 761 13 882H111L178 761Z"],"\u00cd":[244,66,231,"M80 0V700H164V0ZM66 758 133 879H231L143 758Z"],"\u00ce":[244,-52,296,"M80 0V700H164V0ZM-52 758 75 879H170L297 758H200L129 831H116L45 758Z"],"\u00cf":[244,-37,281,"M80 0V700H164V0ZM221 760Q195 760 178.0 776.5Q161 793 161 819Q161 846 178.0 862.0Q195 878 221 878Q247 878 263.5 862.0Q280 846 280 819Q280 793 263.5 776.5Q247 760 221 760ZM23 760Q-3 760 -20.0 776.5Q-37 793 -37 819Q-37 846 -20.0 862.0Q-3 878 23 878Q49 878 66.0 862.0Q83 846 83 819Q83 793 66.0 776.5Q49 760 23 760Z"],"\u00d0":[663,47,609,"M47 0V75H145V625H47V700H320Q458 700 533.5 630.0Q609 560 609 415V285Q609 139 533.5 69.5Q458 0 320 0ZM229 76H320Q422 76 474.0 126.0Q526 176 526 281V418Q526 525 474.0 574.0Q422 623 320 623H229ZM47 316V378H350V316Z"],"\u00d1":[664,80,583,"M80 0V700H243L487 53H500V700H583V0H420L177 648H163V0ZM215 758 168 790 200 840Q213 859 230.0 871.5Q247 884 273 884Q296 884 313.5 874.0Q331 864 350 844Q363 831 372.0 823.5Q381 816 393 816Q405 816 412.5 823.0Q420 830 427 840L453 881L500 849L468 799Q456 781 439.0 768.0Q422 755 396 755Q372 755 355.0 765.0Q338 775 319 795Q306 808 297.0 815.0Q288 822 276 822Q264 822 256.0 815.0Q248 808 241 798Z"],"\u00d2":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61ZM314 761 225 882H323L390 761Z"],"\u00d3":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61ZM278 758 345 879H443L355 758Z"],"\u00d4":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61ZM160 758 287 879H382L509 758H412L341 831H328L257 758Z"],"\u00d5":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61ZM215 758 168 790 200 840Q213 859 230.0 871.5Q247 884 273 884Q296 884 313.5 874.0Q331 864 350 844Q363 831 372.0 823.5Q381 816 393 816Q405 816 412.5 823.0Q420 830 427 840L453 881L500 849L468 799Q456 781 439.0 768.0Q422 755 396 755Q372 755 355.0 765.0Q338 775 319 795Q306 808 297.0 815.0Q288 822 276 822Q264 822 256.0 815.0Q248 808 241 798Z"],"\u00d6":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61ZM434 760Q408 760 391.0 776.5Q374 793 374 819Q374 846 391.0 862.0Q408 878 434 878Q460 878 476.5 862.0Q493 846 493 819Q493 793 476.5 776.5Q460 760 434 760ZM236 760Q210 760 193.0 776.5Q176 793 176 819Q176 846 193.0 862.0Q210 878 236 878Q262 878 279.0 862.0Q296 846 296 819Q296 793 279.0 776.5Q262 760 236 760Z"],"\u00d7":[620,112,508,"M164 151 112 203 259 350 112 497 164 549 310 402 456 549 508 497 361 350 508 203 456 151 310 299Z"],"\u00d8":[669,60,609,"M334 -14Q209 -14 134.5 58.5Q60 131 60 270V430Q60 569 134.5 641.5Q209 714 334 714Q460 714 534.5 641.5Q609 569 609 430V270Q609 131 534.5 58.5Q460 -14 334 -14ZM334 61Q425 61 475.0 115.5Q525 170 525 267V433Q525 530 475.0 584.5Q425 639 334 639Q244 639 194.0 584.5Q144 530 144 433V267Q144 170 194.0 115.5Q244 61 334 61ZM198 -87 140 -64 472 775 529 752Z"],"\u00d9":[666,75,592,"M333 -14Q255 -14 197.0 14.0Q139 42 107.0 97.5Q75 153 75 234V700H158V233Q158 147 204.0 104.0Q250 61 333 61Q416 61 462.0 104.0Q508 147 508 233V700H592V234Q592 153 560.0 97.5Q528 42 469.5 14.0Q411 -14 333 -14ZM313 761 224 882H322L389 761Z"],"\u00da":[666,75,592,"M333 -14Q255 -14 197.0 14.0Q139 42 107.0 97.5Q75 153 75 234V700H158V233Q158 147 204.0 104.0Q250 61 333 61Q416 61 462.0 104.0Q508 147 508 233V700H592V234Q592 153 560.0 97.5Q528 42 469.5 14.0Q411 -14 333 -14ZM277 758 344 879H442L354 758Z"],"\u00db":[666,75,592,"M333 -14Q255 -14 197.0 14.0Q139 42 107.0 97.5Q75 153 75 234V700H158V233Q158 147 204.0 104.0Q250 61 333 61Q416 61 462.0 104.0Q508 147 508 233V700H592V234Q592 153 560.0 97.5Q528 42 469.5 14.0Q411 -14 333 -14ZM159 758 286 879H381L508 758H411L340 831H327L256 758Z"],"\u00dc":[666,75,592,"M333 -14Q255 -14 197.0 14.0Q139 42 107.0 97.5Q75 153 75 234V700H158V233Q158 147 204.0 104.0Q250 61 333 61Q416 61 462.0 104.0Q508 147 508 233V700H592V234Q592 153 560.0 97.5Q528 42 469.5 14.0Q411 -14 333 -14ZM432 760Q406 760 389.0 776.5Q372 793 372 819Q372 846 389.0 862.0Q406 878 432 878Q458 878 474.5 862.0Q491 846 491 819Q491 793 474.5 776.5Q458 760 432 760ZM234 760Q208 760 191.0 776.5Q174 793 174 819Q174 846 191.0 862.0Q208 878 234 878Q260 878 277.0 862.0Q294 846 294 819Q294 793 277.0 776.5Q260 760 234 760Z"],"\u00dd":[610,14,596,"M263 0V267L14 700H110L298 364H312L500 700H596L347 267V0ZM249 758 316 879H414L326 758Z"],"\u00de":[601,80,568,"M164 152V228H339Q406 228 445.0 262.0Q484 296 484 356V366Q484 427 445.5 460.5Q407 494 339 494H164V570H348Q411 570 460.5 545.5Q510 521 539.0 476.0Q568 431 568 367V355Q568 292 538.5 246.0Q509 200 459.0 176.0Q409 152 348 152ZM80 0V700H164V0Z"],"\u00f7":[620,100,520,"M100 314V386H520V314ZM310 120Q282 120 263.5 138.5Q245 157 245 185Q245 213 263.5 232.0Q282 251 310 251Q338 251 356.5 232.0Q375 213 375 185Q375 157 356.5 138.5Q338 120 310 120ZM310 449Q282 449 263.5 468.0Q245 487 245 515Q245 543 263.5 561.5Q282 580 310 580Q338 580 356.5 561.5Q375 543 375 515Q375 487 356.5 468.0Q338 449 310 449Z"]}]
GLYPHS
    ,true,512,JSON_THROW_ON_ERROR);
    $font=$outlines[(int)$small];
    $x=$small?94:92;$y=$small?67.75:43.44;
    $height=$small?13:29;$width=$small?290:329;
    $face=$prefix.($small?'ott-face':'metal-face');
    $tracking=$small?420:96;
    $natural=$small?.02656:.04087;
    $cursor=0;$right=0;$paths='';
    foreach(preg_split('//u',$line,-1,PREG_SPLIT_NO_EMPTY) as $i=>$char){
        if(!isset($font[$char])){
            // Use system glyphs for scripts outside the bundled alphabet.
            $count=preg_match_all('/\X/u',$line);
            $length=min($width,max(16,$count*($small?24:30)));
            echo '<text x="'.$x.'" y="'.$y.'" font-family="Arial,sans-serif" font-size="'.($small?17:37).'" font-weight="'.($small?400:700).'" textLength="'.$length.'" lengthAdjust="spacingAndGlyphs" fill="url(#'.$prefix.'fallback)">'.gv_e($line).'</text>';
            return $x+$length;
        }
        [$advance,$left,$end,$path]=$font[$char];
        if(!$i)$cursor=-$left;
        if($path!=='')$paths.='<path transform="translate('.$cursor.' 0)" d="'.$path.'"/>';
        $right=$cursor+$end;
        $cursor+=$advance+$tracking;
    }
    $sx=min($natural,$width/max(1,$right));
    $sy=$height/728;
    $shape='<g transform="translate('.$x.' '.$y.') scale('.round($sx,7).' -'.round($sy,7).')">'.$paths.'</g>';
    if(!$small)echo '<g fill="#191a2b" stroke="#101121" stroke-width="33" transform="translate(0 1.6)">'.$shape.'</g>';
    echo '<g fill="url(#'.$face.')"'.($small?'':' stroke="url(#'.$prefix.'metal-edge)" stroke-width="9" stroke-linejoin="round"').'>'.$shape.'</g>';
    return $x+$right*$sx;
}
function gv_brand_logo(string $site,bool $player): void {
    $class=$player?'gc-premium-lockup':'gc-header-lockup';
    $prefix=$player?'gc-':'gc-header-';
    $words=preg_split('/\s+/u',trim($site),-1,PREG_SPLIT_NO_EMPTY);
    $bottom=count($words)>1?array_pop($words):'OTT';
    $top=implode(' ',$words);
    $upper=static fn($v)=>function_exists('mb_strtoupper')?mb_strtoupper($v,'UTF-8'):strtoupper($v);
?>
<svg xmlns="http://www.w3.org/2000/svg" class="<?=$class?>" viewBox="0 0 430 82" role="img" aria-label="<?=gv_e($site)?>" preserveAspectRatio="xMinYMid meet">
<title><?=gv_e($site)?></title>
<defs>
<linearGradient id="<?=$prefix?>fallback" x2="0" y2="1"><stop stop-color="#fff"/><stop offset="1" stop-color="#acaec2"/></linearGradient>
 <linearGradient id="<?=$prefix?>metal-face" x1="0" y1="714" x2="0" y2="-14" gradientUnits="userSpaceOnUse">
  <stop offset="0" stop-color="#fff"/><stop offset=".29" stop-color="#f3f4fb"/><stop offset=".49" stop-color="#c0c4d6"/><stop offset=".53" stop-color="#e1e3ee"/><stop offset="1" stop-color="#a7aaba"/>
 </linearGradient>
 <linearGradient id="<?=$prefix?>metal-edge" x1="0" y1="739" x2="0" y2="-39" gradientUnits="userSpaceOnUse">
  <stop stop-color="#fff"/><stop offset=".5" stop-color="#dee3f0"/><stop offset="1" stop-color="#79788f"/>
 </linearGradient>
 <linearGradient id="<?=$prefix?>purple-left" x1="8" y1="8" x2="26" y2="77" gradientUnits="userSpaceOnUse">
  <stop stop-color="#f4d9ff"/><stop offset=".25" stop-color="#c98aff"/><stop offset=".63" stop-color="#8f3cfa"/><stop offset="1" stop-color="#6f2bdf"/>
 </linearGradient>
 <linearGradient id="<?=$prefix?>purple-top" x1="12" y1="6" x2="75" y2="42" gradientUnits="userSpaceOnUse">
  <stop stop-color="#f3d6ff"/><stop offset=".35" stop-color="#bb69ff"/><stop offset="1" stop-color="#7633d5"/>
 </linearGradient>
 <linearGradient id="<?=$prefix?>purple-bottom" x1="75" y1="41" x2="13" y2="74" gradientUnits="userSpaceOnUse">
  <stop stop-color="#b765ff"/><stop offset=".44" stop-color="#8a36ed"/><stop offset="1" stop-color="#3d1b82"/>
 </linearGradient>
 <linearGradient id="<?=$prefix?>purple-rim" x1="12" y1="7" x2="68" y2="58" gradientUnits="userSpaceOnUse">
  <stop stop-color="#f5ddff"/><stop offset=".42" stop-color="#bb72ff"/><stop offset="1" stop-color="#6d31cd"/>
 </linearGradient>
 <linearGradient id="<?=$prefix?>ott-face" x1="0" y1="714" x2="0" y2="-14" gradientUnits="userSpaceOnUse"><stop stop-color="#f0eaff"/><stop offset="1" stop-color="#b7abc9"/></linearGradient>
 <linearGradient id="<?=$prefix?>brand-rule"><stop stop-color="#a959f3" stop-opacity=".75"/><stop offset=".62" stop-color="#cda6f3" stop-opacity=".3"/><stop offset="1" stop-color="#cda6f3" stop-opacity="0"/></linearGradient>
</defs>
<!-- Three independently shaded faces form a continuous faceted play emblem. -->
<path d="M11 10 76 44 11 80Z M25 29V58L52 44Z" fill="#190b39" fill-rule="evenodd" transform="translate(1 1)"/>
<path d="M11 5 23 23 23 55 11 75Z" fill="url(#<?=$prefix?>purple-left)"/>
<path d="M11 5 78 41 55 41 23 23Z" fill="url(#<?=$prefix?>purple-top)"/>
<path d="M78 41 11 75 23 55 55 41Z" fill="url(#<?=$prefix?>purple-bottom)"/>
<path d="M11 5 78 41 11 75Z M23 23V55L55 41Z" fill="none" stroke="url(#<?=$prefix?>purple-rim)" stroke-width="1.2" stroke-linejoin="round"/>
<path d="M13 8 74 41M13 72V9M25 26 54 41" fill="none" stroke="#f5ddff" stroke-opacity=".47" stroke-width=".8" stroke-linecap="round"/>
<?php gv_brand_line($upper($top),false,$prefix);
$rule=round(gv_brand_line($upper($bottom),true,$prefix)+16,2); ?>
<path d="M<?=$rule?> 62H419" fill="none" stroke="url(#<?=$prefix?>brand-rule)" stroke-width="1.4"/>
</svg>
<?php
}

function gc_defaults(): array {
    return ['signup'=>0,'approval'=>0,'access'=>'open','download'=>'all','cast'=>'all','limit'=>2,
        'web'=>0,'header'=>0,'footer'=>0,'rows'=>0,'detail'=>0,'banner'=>'','target'=>'','uploaded'=>0,
        'player'=>0,'pre'=>0,'mid'=>0,'post'=>0,'pause'=>0,'interval'=>15,'skip'=>5,'mp4'=>'','vast'=>''];
}
function gc_settings(PDO $db): array {
    return (json_decode(gv_get($db,'access_ads','{}'),true)?:[])+gc_defaults();
}
function gc_member(PDO $db,string $sid): array {
    if(!$sid)return [];
    $q=$db->prepare("SELECT u.* FROM customer_sessions s JOIN customers u ON s.uid=u.id WHERE s.sid=? AND s.seen>? AND u.status='active'");
    $q->execute([$sid,time()-86400]);return $q->fetch()?:[];
}
function gc_right(array $cfg,array $user,string $feature): bool {
    $mode=$user[$feature]??'inherit';
    if($mode!=='inherit')return $mode==='allow';
    return $cfg[$feature]==='all'||($cfg[$feature]==='members'&&$user);
}
function gc_choice(string $key,array $options): string {
    $v=$_POST[$key]??'';if(!in_array($v,$options,true))throw new GvError('Invalid setting.');return $v;
}
function gc_name(): string {
    $name=gv_scalar($_POST['username']??'',40);
    if(!preg_match('/^[A-Za-z0-9_.-]{3,40}$/D',$name))throw new GvError('Use 3–40 letters, digits, dots, underscores or hyphens.');
    return $name;
}
function gc_password(string $field='password'): string {
    $v=$_POST[$field]??null;
    if(!is_string($v)||strlen($v)<12||strlen($v)>72||str_contains($v,chr(0)))throw new GvError('Use a password of 12–72 bytes.');
    return password_hash($v,PASSWORD_DEFAULT);
}
function gc_customer_write(PDO $db,array $cfg,bool $staff): void {
    $id=$staff?gv_int($_POST['uid']??0,0,2147483647,-1):0;
    $cmd=$staff?gc_choice('cmd',['save','delete','revoke','logout_all']):'save';
    if($id<0||(!$id&&$cmd!=='save'))throw new GvError('Invalid account.');
    if($cmd==='delete'){
        if(($_POST['confirm']??'')!=='1')throw new GvError('Confirm account deletion.');
        $db->prepare('DELETE FROM customers WHERE id=?')->execute([$id]);return;
    }
    if($cmd==='revoke'||$cmd==='logout_all'){
        if($cmd==='revoke')$db->prepare('DELETE FROM customer_sessions WHERE uid=? AND sid=?')->execute([$id,gv_scalar($_POST['sid']??'',64)]);
        else $db->prepare('DELETE FROM customer_sessions WHERE uid=?')->execute([$id]);
        return;
    }
    $name=gc_name();$display=gv_scalar($_POST['display']??'',80)?:$name;
    $status=$staff?gc_choice('status',['active','pending','suspended']):($cfg['approval']?'pending':'active');
    $limit=$staff?gv_int($_POST['devices']??'',0,999,-1):$cfg['limit'];
    if($limit<0)throw new GvError('Invalid device limit.');
    $values=[$name,$display,$status,$limit,$staff&&isset($_POST['adfree'])?1:0];
    foreach(['download','cast'] as $k)$values[]=$staff?gc_choice($k,['inherit','allow','deny']):'inherit';
    $hash=(!$id||($_POST['password']??'')!=='')?gc_password():'';
    $db->beginTransaction();
    try{
        if(!$id)$db->prepare('INSERT INTO customers(username,display,status,devices,adfree,download,cast,pass) VALUES(?,?,?,?,?,?,?,?)')->execute([...$values,$hash]);
        else{
            $db->prepare("UPDATE customers SET username=?,display=?,status=?,devices=?,adfree=?,download=?,cast=?,pass=COALESCE(NULLIF(?,''),pass) WHERE id=?")->execute([...$values,$hash,$id]);
            if($hash||$status!=='active')$db->prepare('DELETE FROM customer_sessions WHERE uid=?')->execute([$id]);
            elseif($limit)$db->prepare('DELETE FROM customer_sessions WHERE uid=? AND sid NOT IN (SELECT sid FROM customer_sessions WHERE uid=? ORDER BY seen DESC LIMIT ?)')->execute([$id,$id,$limit]);
        }
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw new GvError('Could not save the account. Check for a duplicate username.');}
}
function gc_login(PDO $db,string $previous): void {
    gv_rate($db,'customer-login',15,300);
    $q=$db->prepare('SELECT * FROM customers WHERE username=?');$q->execute([gc_name()]);$u=$q->fetch();$q->closeCursor();
    $password=$_POST['password']??'';
    if(!is_string($password)||strlen($password)>72||!password_verify($password,$u['pass']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi')||!$u)throw new GvError('Incorrect username or password.');
    if($u['status']!=='active')throw new GvError($u['status']==='pending'?'Awaiting administrator approval.':'Account suspended.');
    $token=bin2hex(random_bytes(32));$now=time();
    $db->beginTransaction();
    try{
        $db->prepare('DELETE FROM customer_sessions WHERE seen<=? OR sid=?')->execute([$now-86400,$previous]);
        $q=$db->prepare('SELECT COUNT(*) FROM customer_sessions WHERE uid=?');$q->execute([$u['id']]);
        if($u['devices']&&(int)$q->fetchColumn()>=(int)$u['devices'])throw new GvError('Device limit reached. Sign out on another device or ask the administrator to end that session.');
        $db->prepare('INSERT INTO customer_sessions(sid,uid,seen,agent) VALUES(?,?,?,?)')->execute([hash('sha256',$token),$u['id'],$now,gv_text($_SERVER['HTTP_USER_AGENT']??'Browser',160)]);
        $q=$db->prepare("UPDATE customers SET last_login=? WHERE id=? AND pass=? AND status='active'");$q->execute([$now,$u['id'],$u['pass']]);
        if(!$q->rowCount())throw new GvError('Account changed. Sign in again.');
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
    session_regenerate_id(true);$_SESSION['member']=$token;$_SESSION['gv_csrf']=bin2hex(random_bytes(32));
}
function gc_save_config(PDO $db,array $cfg): void {
    $ads=$_POST['action']==='ads_settings';
    foreach($ads?['web','header','footer','rows','detail','player','pre','mid','post','pause']:['signup','approval'] as $k)$cfg[$k]=(int)isset($_POST[$k]);
    if(!$ads){
        $cfg['access']=gc_choice('access',['open','watch','private']);
        foreach(['download','cast'] as $k)$cfg[$k]=gc_choice($k,['all','members','off']);
        $cfg['limit']=gv_int($_POST['limit']??'',0,999,-1);
        if($cfg['limit']<0)throw new GvError('Invalid default device limit.');
    }else{
        foreach(['banner','target','mp4','vast'] as $k){
            $url=trim((string)($_POST[$k]??''));
            if($url!=='')gv_url_parts($url);
            $cfg[$k]=$url;
        }
        $cfg['skip']=gv_int($_POST['skip']??'',0,600,5);$cfg['interval']=gv_int($_POST['interval']??'',1,240,15);
        $file=$_FILES['art']??[];
        if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
            if($file['error']!==UPLOAD_ERR_OK||$file['size']>2097152||!is_uploaded_file($file['tmp_name']))throw new GvError('Upload a banner up to 2 MB.');
            $bytes=file_get_contents($file['tmp_name']);$img=@getimagesizefromstring($bytes);
            if(!$img||!in_array($img['mime'],['image/png','image/jpeg','image/webp'],true)||$img[0]*$img[1]>16000000)throw new GvError('Use a PNG, JPEG or WebP banner.');
            $cfg['uploaded']=1;
        }elseif(isset($_POST['clear_art']))$cfg['uploaded']=0;
        if(($cfg['web']||($cfg['player']&&$cfg['pause']))&&!$cfg['uploaded']&&!$cfg['banner'])throw new GvError('Choose a banner image first.');
        if($cfg['player']&&($cfg['pre']||$cfg['mid']||$cfg['post'])&&!$cfg['mp4']&&!$cfg['vast'])throw new GvError('Enter a video ad or VAST URL.');
    }
    $db->beginTransaction();
    try{
        if(isset($bytes))gv_set($db,'ad_art',$img['mime'].'|'.base64_encode($bytes));
        elseif(!$cfg['uploaded'])gv_set($db,'ad_art','');
        gv_set($db,'access_ads',json_encode($cfg,JSON_THROW_ON_ERROR));$db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
}
function gc_data(PDO $db,int $uid): array {
    $out=['list'=>[],'resume'=>[],'history'=>[]];
    $q=$db->prepare('SELECT kind,body FROM customer_items WHERE uid=? ORDER BY stamp DESC,rowid DESC');$q->execute([$uid]);
    foreach($q as $r)$out[$r['kind']][]=json_decode($r['body'],true);
    return $out;
}
function gc_sync(PDO $db,int $uid): void {
    $kind=gc_choice('kind',['resume','list']);$key=gv_scalar($_POST['item']??'',620);
    $raw=gv_scalar($_POST['body']??'',16000);$item=json_decode($raw,true);
    if(!$key||!is_array($item)||!is_string($item['title']??null))throw new GvError('Invalid entry.');
    if($kind==='list'){
        if(!is_int($item['id']??null)||$item['id']<1||!in_array($item['type']??'',['movie','tv'],true)||$key!==$item['type'].':'.$item['id'])throw new GvError('Invalid title.');
    }else{
        $url=$item['url']??'';
        if(!is_string($url)||!str_starts_with($url,gv_url().'?')||($item['key']??'')!==$key)throw new GvError('Invalid episode.');
        parse_str((string)parse_url($url,PHP_URL_QUERY),$args);
        if(!is_string($item['genres']??'')||!is_numeric($item['duration']??null)||!is_numeric($item['seconds']??null)||($args['view']??'')!=='watch')throw new GvError('Invalid playback route.');
    }
    foreach($item as $v)if(!is_scalar($v)&&$v!==null)throw new GvError('Invalid item.');
    $db->beginTransaction();
    try{
        $put=$db->prepare('INSERT INTO customer_items(uid,kind,item,body,stamp) VALUES(?,?,?,?,?) ON CONFLICT(uid,kind,item) DO UPDATE SET body=excluded.body,stamp=excluded.stamp');
        foreach(($kind==='resume'&&isset($_POST['watched']))?['history','resume']:[$kind] as $k){
            if($k===$kind&&isset($_POST['remove']))$db->prepare('DELETE FROM customer_items WHERE uid=? AND kind=? AND item=?')->execute([$uid,$k,$key]);
            else{
                $put->execute([$uid,$k,$key,$raw,(int)(microtime(true)*1000000)]);
                $db->prepare('DELETE FROM customer_items WHERE rowid IN (SELECT rowid FROM customer_items WHERE uid=? AND kind=? ORDER BY stamp DESC LIMIT -1 OFFSET ?)')->execute([$uid,$k,$k==='resume'?60:200]);
            }
        }
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
}
function gc_fields(string $action): void { ?>
<input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="<?=gv_e($action)?>">
<?php }
function gc_options(array $items,string $current):void {
    foreach($items as $k=>$v)echo '<option value="'.gv_e($k).'"'.($current===$k?' selected':'').'>'.gv_e($v).'</option>';
}
function gc_banner(array $cfg,string $slot):void {
    if(!$cfg['web']||!$cfg[$slot])return;
    $src=$cfg['uploaded']?gv_url(['view'=>'ad_art']):$cfg['banner'];if(!$src)return;
    echo '<aside class="gc-banner" aria-label="Advertisement"><small>Sponsored</small>';
    if($cfg['target'])echo '<a href="'.gv_e($cfg['target']).'" target="_blank" rel="noopener sponsored noreferrer">';
    echo '<img loading="lazy" alt="Advertisement" referrerpolicy="no-referrer" src="'.gv_e($src).'">';
    if($cfg['target'])echo '</a>';
    echo '</aside>';
}
function gc_speed(PDO $db): array {
    $mode=gv_get($db,'search_mode','balanced');
    [$parallel,$timeout]=match($mode){
        'fast'=>[16,10],'deep'=>[8,30],
        'custom'=>[gv_int(gv_get($db,'search_parallel'),1,16,8),gv_int(gv_get($db,'search_timeout'),5,45,15)],
        default=>[8,15]
    };
    $ttl=gv_int(gv_get($db,'source_minutes','5'),0,60,5)*60;
    return compact('mode','parallel','timeout','ttl')+['prefetch'=>$ttl&&gv_get($db,'source_prefetch','1')==='1','revision'=>gv_get($db,'source_revision','0')];
}
function gc_scope(PDO $db,array $target,array $speed): string {
    $h=hash_init('sha256');
    hash_update($h,json_encode([$target,session_id(),$GLOBALS['memberSid']??'',$_SERVER['REMOTE_ADDR']??'',$_SERVER['HTTP_HOST']??'',gv_base(),
        $GLOBALS['canDownload']??true,$GLOBALS['canCast']??true,gv_get($db,'quality'),gv_get($db,'language'),$speed['revision']],JSON_THROW_ON_ERROR));
    foreach($db->query('SELECT id,manifest_enc,sort_order FROM addons WHERE enabled=1 ORDER BY id') as $a)hash_update($h,json_encode($a,JSON_THROW_ON_ERROR));
    return hash_final($h);
}
function gc_expiration(string $url,int $ttl): int {
    $until=time()+$ttl;
    parse_str((string)parse_url($url,PHP_URL_QUERY),$params);
    foreach(array_change_key_case($params) as $k=>$v){
        if(!is_string($v))continue;
        if(in_array($k,['expires','expiry','exp','expire','e'],true)&&preg_match('/^\d{10}(?:\d{3})?$/D',$v))$until=min($until,(int)substr($v,0,10)-20);
        if(preg_match('/(?:^|~)exp=(\d{10})(?:~|$)/',$v,$m))$until=min($until,(int)$m[1]-20);
    }
    return $until;
}
function gc_hits(PDO $db,string $key,string $scope): array {
    if(!$scope)return [];
    $out=[];
    try{
        $q=$db->prepare('SELECT token,body,played FROM source_cache WHERE scope=? AND expires>? ORDER BY played DESC,priority,created DESC LIMIT 6');
        $q->execute([$scope,time()]);
        foreach($q as $row){
            $s=json_decode(gv_open($row['body'],$key),true);
            if(!is_array($s)||gc_expiration($s['url'],60)<=time())continue;
            $s['cached']=true;$s['proven']=!empty($row['played']);$s['feedback']=$row['token'];$out[]=$s;
        }
    }catch(Throwable $ignored){}
    return $out;
}
function gc_wire(array $batch): array {
    global $db,$key,$searchScope,$speed,$searchKind;
    static $stored=[];
    $wire=gv_watch_wire_sources($batch);
    if(empty($searchScope))return $wire;
    foreach($wire as &$s){
        if(!in_array($s['matchStatus'],['matched','native'],true)||!$s['providerId'])continue;
        $finger=$s['sourceFingerprint'];
        if(isset($stored[$finger])){$s['feedback']=$stored[$finger];continue;}
        if(count($stored)>=8)continue;
        try{
            $until=gc_expiration($s['url'],$speed['ttl']);if($until<=time())continue;
            $json=json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            if(strlen($json)>131072)continue;
            $token=bin2hex(random_bytes(20));
            $rank=str_contains($s['language'],'English')?0:($s['language']==='Unknown'?1:2);
            $q=$db->prepare('INSERT INTO source_cache(scope,finger,token,session,aid,kind,body,created,expires,priority) VALUES(?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT(scope,finger) DO UPDATE SET body=excluded.body,expires=excluded.expires,created=excluded.created,priority=excluded.priority');
            $q->execute([$searchScope,$finger,$token,hash('sha256',session_id()),$s['providerId'],$searchKind,gv_seal($json,$key),time(),$until,$rank]);
            $q=$db->prepare('SELECT token FROM source_cache WHERE scope=? AND finger=?');$q->execute([$searchScope,$finger]);
            $s['feedback']=$stored[$finger]=(string)$q->fetchColumn();
        }catch(Throwable $ignored){}
    }
    return $wire;
}
function gc_push(array $batch):void {
    $wire=gc_wire($batch);
    if(!empty($GLOBALS['warming'])){
        foreach($wire as $s)if(!empty($s['feedback'])&&str_contains($s['language'],'English'))$GLOBALS['warmReady']=true;
    }else gv_watch_emit(['event'=>'sources','sources'=>$wire]);
}
function gc_signal(PDO $db,string $token,bool $success):void {
    $db->beginTransaction();
    try{
        $q=$db->prepare('SELECT aid,kind,played,scope,finger FROM source_cache WHERE token=? AND session=? AND expires>?');
        $q->execute([$token,hash('sha256',session_id()),time()]);$row=$q->fetch();$q->closeCursor();
        if($row){
            if($success)$db->prepare('UPDATE source_cache SET played=? WHERE token=?')->execute([time(),$token]);
            else $db->prepare('UPDATE source_cache SET expires=0,played=0 WHERE token=?')->execute([$token]);
            if(!$success||!$row['played']){
                $db->prepare('INSERT INTO source_stats(aid,kind,wins,misses,updated) VALUES(?,?,?,?,?)
                    ON CONFLICT(aid,kind) DO UPDATE SET wins=min(30,wins+excluded.wins),misses=CASE WHEN excluded.wins THEN 0 ELSE min(10,misses+1) END,updated=excluded.updated')
                    ->execute([$row['aid'],$row['kind'],(int)$success,(int)!$success,time()]);
            }
        }
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
}
function gc_provider_order(PDO $db,array $rows,string $kind): array {
    $scores=[];
    try{
        $q=$db->prepare('SELECT * FROM source_stats WHERE kind=? AND updated>?');$q->execute([$kind,time()-604800]);
        foreach($q as $r){
            $scores[$r['aid']]=($r['latency']?:1500)-min(10,$r['wins'])*140+($r['updated']>time()-600?min(5,$r['misses'])*2300:0);
        }
        usort($rows,static fn($a,$b)=>($scores[$a['id']]??1500)<=>($scores[$b['id']]??1500));
    }catch(Throwable $ignored){}
    return $rows;
}
function gc_timing(PDO $db,int $id,string $kind,int $ms,bool $failed):void {
    try{
        $db->prepare('INSERT INTO source_stats(aid,kind,latency,misses,updated) VALUES(?,?,?,?,?)
            ON CONFLICT(aid,kind) DO UPDATE SET latency=CASE WHEN latency=0 THEN excluded.latency ELSE round(.7*latency+.3*excluded.latency) END,
            misses=CASE WHEN excluded.misses THEN min(10,misses+1) ELSE max(0,misses-1) END,updated=excluded.updated')
            ->execute([$id,$kind,max(1,$ms),(int)$failed,time()]);
    }catch(Throwable $ignored){}
}
// App startup.
umask(0077);
$nonce=base64_encode(random_bytes(18));
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$playerOnly=gv_player_only();
header('X-Frame-Options: '.($playerOnly?'SAMEORIGIN':'DENY'));
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
// Only the playback page needs cross-origin manifest/segment fetches and MediaSource blobs.
$watchCsp=!defined('GV_ADMIN_ENTRY')&&($_GET['view']??'')==='watch';
$mediaCsp=$watchCsp?'https: blob:':'https:';
$connectCsp=$watchCsp?"'self' https:":"'self'";
$workerCsp=$watchCsp?'blob:':"'none'";
$frameCsp=$playerOnly?"'self'":"'none'";
$frameSources=$watchCsp?"https://*.google.com https://*.gstatic.com":"'none'";
$imageCsp=(!defined('GV_ADMIN_ENTRY')&&($_GET['view']??'catalog')==='catalog'&&!isset($_GET['type'])&&empty($_GET['q']))||!defined('GV_ADMIN_ENTRY')&&in_array(($_GET['view']??''),['addon_catalog','catalogs','addon_title'],true)||(!defined('GV_ADMIN_ENTRY')&&$watchCsp&&!empty($_GET['addon']))?"'self' https:":"'self' https://image.tmdb.org";
if(!defined('GV_ADMIN_ENTRY'))$imageCsp="'self' https:";
header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'".($watchCsp?" https://www.gstatic.com https://*.google.com":"")."; style-src 'nonce-$nonce'; img-src $imageCsp; media-src $mediaCsp; connect-src $connectCsp; worker-src $workerCsp; base-uri 'none'; form-action 'self'; frame-src $frameSources; frame-ancestors $frameCsp; object-src 'none'");
try{
    if(PHP_VERSION_ID<80100||!extension_loaded('pdo_sqlite')||!extension_loaded('curl')||!extension_loaded('openssl'))throw new GvError('This application requires PHP 8.1+, PDO_SQLite, cURL and OpenSSL.');
    if(!defined('GV_STREAM_ENTRY')){
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    session_name('GCVOD'.substr(hash('sha256',__FILE__),0,12));
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>gv_https(),'httponly'=>true,'samesite'=>'Lax']);
    if(!session_start())throw new GvError('PHP sessions are unavailable.');
    $_SESSION['gv_csrf']??=bin2hex(random_bytes(32));
    }
    [$dir,$dbPath,$keyPath]=gv_storage();
    $db=gv_db($dbPath);
    $key=base64_decode(gv_private_file($keyPath,static fn()=>base64_encode(random_bytes(32))),true);
    if($key===false||strlen($key)!==32)throw new GvError('Private key is invalid. Restore the original key file.');
    $installed=gv_get($db,'admin_hash')!=='';
    $setupToken=$installed?null:gv_setup_token();
    $admin=defined('GV_STREAM_ENTRY')?false:gv_admin($db);
}catch(Throwable $e){
    http_response_code(503);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>Setup required</title><h1>VOD Studio</h1><p>'.gv_e($e instanceof GvError?$e->getMessage():'Private database or PHP session could not be initialized. Check server permissions and extensions.').'</p></html>';exit;
}

$speed=gc_speed($db);
if($installed&&!defined('GV_ADMIN_ENTRY')&&!defined('GV_STREAM_ENTRY')&&($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??'')==='source_feedback'){
    try{
        gv_check_csrf();gv_rate($db,'source-feedback',60,60);
        $token=gv_scalar($_POST['token']??'',40);
        if(!preg_match('/^[a-f0-9]{40}$/D',$token))throw new GvError('Invalid source.');
        gc_signal($db,$token,gc_choice('result',['played','failed'])==='played');
        http_response_code(204);
    }catch(Throwable $e){http_response_code(403);}
    exit;
}
$policy=gc_settings($db);
$memberSid=isset($_SESSION['member'])?hash('sha256',$_SESSION['member']):'';
$customer=gc_member($db,$memberSid);
if(!$customer){unset($_SESSION['member']);$memberSid='';}
elseif(!defined('GV_STREAM_ENTRY'))$db->prepare('UPDATE customer_sessions SET seen=? WHERE sid=? AND seen<?')->execute([time(),$memberSid,time()-60]);
$canDownload=gc_right($policy,$customer,'download');$canCast=gc_right($policy,$customer,'cast');
$ads=$policy;
if(!empty($customer['adfree'])||defined('GV_ADMIN_ENTRY'))$ads['web']=$ads['player']=0;
$showAccount=$policy['signup']||$policy['access']!=='open'||$policy['download']==='members'||$policy['cast']==='members'||$customer||$db->query('SELECT 1 FROM customers LIMIT 1')->fetchColumn();
if(!defined('GV_STREAM_ENTRY')&&!defined('GV_ADMIN_ENTRY')&&$installed){
    $route=gv_scalar($_GET['view']??'catalog',30);
    if($route==='account_state'){
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json');
        echo json_encode(['uid'=>(int)($customer['id']??0),'access'=>$policy['access'],'cast'=>$canCast,'download'=>$canDownload,'free'=>!empty($customer['adfree'])]);exit;
    }
    if($showAccount||$policy['access']!=='open')header('Cache-Control: private, no-store');
    if($route==='account'&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        $op=gv_scalar($_POST['action']??'',32);
        try{
            if(!gv_https()&&!gv_local())throw new GvError('Open the site over HTTPS to sign in.');gv_check_csrf();
            if($op==='sync'){
                if(!$customer||($_POST['uid']??'')!==(string)$customer['id'])throw new GvError('Sign in again.');
                gv_rate($db,'sync-'.$customer['id'],120,60);
                gc_sync($db,(int)$customer['id']);http_response_code(204);exit;
            }
            if($op==='signout'){
                $db->prepare('DELETE FROM customer_sessions WHERE sid=?')->execute([$memberSid]);unset($_SESSION['member']);
                session_regenerate_id(true);$_SESSION['gv_csrf']=bin2hex(random_bytes(32));
            }elseif(!$customer&&$op==='signin'){
                if(!$showAccount)throw new GvError('Sign-in unavailable.');
                gc_login($db,$memberSid);
                $next=gv_scalar($_POST['next']??'',4096);
                if(str_starts_with($next,gv_url().'?')&&!str_starts_with($next,'//')&&!str_contains($next,chr(92))){
                    parse_str((string)parse_url($next,PHP_URL_QUERY),$dest);
                    if(in_array($dest['view']??'',['watch','title','addon_title','catalogs','addon_catalog','list','catalog'],true))gv_redirect($dest);
                }
                gv_redirect();
            }elseif(!$customer&&$op==='signup'&&$policy['signup']){
                gv_rate($db,'signup',8,3600);
                if(($_POST['password']??null)!==($_POST['repeat']??''))throw new GvError('Passwords do not match.');
                gc_customer_write($db,$policy,false);gv_flash($policy['approval']?'Registration received. Awaiting approval.':'Account created. Sign in below.');
            }elseif($customer&&$op==='profile'){
                $display=gv_scalar($_POST['display']??'',80)?:$customer['username'];
                if(($_POST['password']??'')!==''){
                    gv_rate($db,'profile-password',10,300);
                    if(!password_verify((string)($_POST['current']??''),$customer['pass']))throw new GvError('Current password is incorrect.');
                    if($_POST['password']!==($_POST['repeat']??''))throw new GvError('Passwords do not match.');
                    $hash=gc_password();
                    $db->beginTransaction();
                    $q=$db->prepare('UPDATE customers SET pass=? WHERE id=? AND pass=?');$q->execute([$hash,$customer['id'],$customer['pass']]);
                    if(!$q->rowCount())throw new GvError('Sign in again.');
                    $db->prepare('DELETE FROM customer_sessions WHERE uid=? AND sid<>?')->execute([$customer['id'],$memberSid]);$db->commit();
                }
                $db->prepare('UPDATE customers SET display=? WHERE id=?')->execute([$display,$customer['id']]);gv_flash('Profile saved.');
            }else throw new GvError('This action is unavailable.');
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            if($op==='sync'){http_response_code(403);exit;}
            gv_flash($e instanceof GvError?$e->getMessage():'Unable to update your account.',true);
        }
        gv_redirect(['view'=>'account']+($op==='signin'?['next'=>gv_scalar($_POST['next']??'',4096)]:[]));
    }
    if($route==='ad_art'){
        if(!$ads['uploaded']||(!$ads['web']&&!$ads['player'])){http_response_code(404);exit;}
        [$mime,$data]=explode('|',gv_get($db,'ad_art'),2);header('Content-Type: '.$mime);header('Cache-Control: private, no-store');echo base64_decode($data);exit;
    }
    if(!$customer&&!in_array($route,['account','admin'],true)&&($policy['access']==='private'||($policy['access']==='watch'&&in_array($route,['watch','media','captions'],true)))){
        if(in_array($route,['media','captions','home_feed','addon_feed','recommendations'],true)||isset($_GET['gc_sources'])){http_response_code(401);exit;}
        gv_redirect(['view'=>'account','next'=>gv_url($_GET)]);
    }
}
if(!defined('GV_ADMIN_ENTRY')&&(defined('GV_STREAM_ENTRY')||($_GET['view']??'')==='media')){
    if(!$installed)gv_media_fail(503,'Complete first-run setup before using the media gateway.');
    if(defined('GV_STREAM_ENTRY')){
        if(isset($_GET['vod'])&&$policy['access']!=='open')gv_media_fail(403,'Sign-in required.');
        if(isset($_GET['vod']))gv_export_resolve($db,$key);
        try{$externalPayload=gv_media_ticket_open(gv_scalar($_GET['ticket']??'',8000),$key);if(($externalPayload['x']??false)!==true)throw new GvError('External ticket required.');}catch(Throwable $e){gv_media_fail(403,'Invalid or expired external playback ticket.');}
    }
    gv_media_serve($key);
}

if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&($_POST['action']??'')==='vod_sync')gv_sync_api($db,$key,$dbPath,$admin,$installed);

if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    try{
        gv_secure_admin();gv_check_csrf();
        $action=gv_scalar($_POST['action']??'',40);
        if($action==='setup'){
            if(!defined('GV_ADMIN_ENTRY'))throw new GvError('Open /admin/ to complete setup.');
            if($installed)throw new GvError('Administrator setup is already complete.');
            gv_rate($db,'setup',8,900);
            if($setupToken!==null){
                $provided=$_POST['setup_token']??null;
                if(!is_string($provided)||!hash_equals($setupToken,trim($provided)))throw new GvError('Incorrect setup token.');
            }
            $pw=gv_password($_POST['password']??null);
            if($pw!==($_POST['confirm_password']??null))throw new GvError('Passwords do not match.');
            $hash=password_hash($pw,PASSWORD_DEFAULT);
            $s=$db->prepare('INSERT OR IGNORE INTO settings(k,v) VALUES(?,?)');$s->execute(['admin_hash',$hash]);
            if($s->rowCount()!==1)throw new GvError('Setup is already complete.');
            @unlink($dir.'/setup-token.txt');gv_signin($hash);gv_flash('Setup complete. Add your TMDB credentials and approved add-ons.');gv_redirect(['view'=>'admin']);
        }
        if(!$installed)throw new GvError('Complete first-run setup.');
        if($action==='login'){
            gv_rate($db,'login',8,900);
            $pw=$_POST['password']??'';$hash=gv_get($db,'admin_hash');
            if(!is_string($pw)||strlen($pw)>1024||!password_verify($pw,$hash))throw new GvError('Incorrect password.');
            gv_signin($hash);gv_redirect(['view'=>'admin']);
        }
        if($action==='logout'){
            unset($_SESSION['gv_auth'],$_SESSION['gv_seen']);session_regenerate_id(true);$_SESSION['gv_csrf']=bin2hex(random_bytes(32));gv_redirect();
        }
        if(!$admin)throw new GvError('Administrator sign-in required.');
        if($action==='search_settings'&&defined('GV_ADMIN_ENTRY')){
            $clear=gc_choice('cmd',['save','clear'])==='clear';
            $db->beginTransaction();
            try{
                if(!$clear){
                    gv_set($db,'search_mode',gc_choice('mode',['balanced','fast','deep','custom']));
                    gv_set($db,'search_parallel',(string)gv_int($_POST['parallel']??'',1,16,8));
                    gv_set($db,'search_timeout',(string)gv_int($_POST['timeout']??'',5,45,15));
                    gv_set($db,'source_minutes',(string)gv_int($_POST['minutes']??'',0,60,5));
                    gv_set($db,'source_prefetch',isset($_POST['prefetch'])?'1':'0');
                }
                gv_set($db,'source_revision',bin2hex(random_bytes(12)));
                $db->exec('DELETE FROM source_cache');$db->commit();
            }catch(Throwable $e){$db->rollBack();throw $e;}
            gv_flash($clear?'Source cache cleared.':'Search settings saved.');gv_redirect(['view'=>'admin']);
        }
        if(in_array($action,['access_settings','ads_settings','manage_customer'],true)){
            if(!defined('GV_ADMIN_ENTRY'))throw new GvError('Open the admin dashboard.');
            if($action==='manage_customer')gc_customer_write($db,$policy,true);else gc_save_config($db,$policy);
            gv_flash('Changes saved.');gv_redirect(['view'=>'admin']);
        }
        if($action==='export_m3u')gv_export_m3u($db,$key);
        if($action==='settings'){
            $branding=gv_scalar($_POST['site_name']??'',80);if($branding==='')throw new GvError('Enter a site name.');
            $language=gv_scalar($_POST['language']??'',12);if(!preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/D',$language))throw new GvError('Use a TMDB language such as en-US.');
            $quality=gv_scalar($_POST['quality']??'',5);if(!in_array($quality,['auto','720','1080','2160'],true))throw new GvError('Invalid quality preference.');
            $token=gv_scalar($_POST['tmdb_key']??'',2048);
            if($token===''&&($_POST['tmdb_key']??'')!=='')throw new GvError('Invalid TMDB credential input.');
            if($token!==''){
                $query=[];$headers=gv_tmdb_auth($token,$query);
                gv_http_json(GV_TMDB.'/configuration'.($query?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):''),$headers);
            }
            $db->beginTransaction();
            try{
                gv_set($db,'site_name',$branding);gv_set($db,'language',$language);gv_set($db,'quality',$quality);gv_set($db,'public_playback','1');
                if($token!=='')gv_set($db,'tmdb_key',gv_seal($token,$key));
                if(($_POST['clear_tmdb']??'')==='1')gv_set($db,'tmdb_key','');
                $db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
            gv_flash('Settings saved.');
        }elseif($action==='addon_save'){
            $id=gv_int($_POST['addon_id']??0,0,2147483647,0);$existing=null;
            if($id){
                $s=$db->prepare('SELECT * FROM addons WHERE id=?');$s->execute([$id]);$existing=$s->fetch();
                if(!$existing)throw new GvError('Add-on no longer exists.');
            }
            $manifest=gv_scalar($_POST['manifest']??'',null);
            if($manifest===''&&($_POST['manifest']??'')!=='')throw new GvError('Invalid manifest URL input.');
            if($manifest===''&&!$existing)throw new GvError('Enter an add-on manifest URL.');
            // An unchanged existing manifest remains encrypted and need not be fetched again.
            if($manifest!==''&&$existing){try{if(hash_equals(gv_open($existing['manifest_enc'],$key),$manifest))$manifest='';}catch(GvError $e){/* A replacement may repair an unreadable credential. */}}
            if($manifest!==''){
                $manifest=gv_manifest_url($manifest);
                $data=gv_http_json($manifest,[],30,null);
                $types=gv_manifest_types($data);
                $enc=gv_seal($manifest,$key);$defaultName=gv_text($data['name']??'Stremio add-on',120);
            }else{
                $types=json_decode($existing['types'],true);$enc=$existing['manifest_enc'];$defaultName=$existing['name'];
            }
            $name=gv_scalar($_POST['name']??'',120)?:$defaultName;
            $enabled=($_POST['enabled']??'')==='1'?1:0;$order=gv_int($_POST['sort_order']??0,0,9999,0);
            $values=[$name,$enc,json_encode($types,JSON_THROW_ON_ERROR),($existing['hosts']??'[]'),$enabled,$order];
            $db->beginTransaction();
            try{
                if($id)$db->prepare('UPDATE addons SET name=?,manifest_enc=?,types=?,hosts=?,enabled=?,sort_order=? WHERE id=?')->execute([...$values,$id]);
                else{$db->prepare('INSERT INTO addons(name,manifest_enc,types,hosts,enabled,sort_order,created_at) VALUES(?,?,?,?,?,?,?)')->execute([...$values,time()]);$id=(int)$db->lastInsertId();}
                $db->prepare('UPDATE addons SET menu_name=? WHERE id=?')->execute([gv_scalar($_POST['menu_name']??'',60),$id]);
                if($manifest!=='')gv_store_catalog_info($db,$id,gv_manifest_catalog_info($data));
                $db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
            gv_flash('Add-on saved.');
        }elseif($action==='addon_bulk'){
            gv_flash(gv_bulk_addons($db,$_POST));
        }elseif($action==='addon_delete'){
            if(($_POST['confirm_delete']??'')!=='1')throw new GvError('Confirm add-on removal.');
            $id=gv_int($_POST['addon_id']??0,1,2147483647,0);if(!$id)throw new GvError('Invalid add-on.');
            $db->prepare('DELETE FROM addons WHERE id=?')->execute([$id]);gv_flash('Add-on removed.');
        }elseif($action==='password'){
            $old=$_POST['old_password']??null;
            if(!is_string($old)||!password_verify($old,gv_get($db,'admin_hash')))throw new GvError('Current password is incorrect.');
            $pw=gv_password($_POST['password']??null);
            if($pw!==($_POST['confirm_password']??null))throw new GvError('Passwords do not match.');
            $hash=password_hash($pw,PASSWORD_DEFAULT);gv_set($db,'admin_hash',$hash);gv_signin($hash);gv_flash('Administrator password changed.');
        }else throw new GvError('Unknown action.');
    }catch(Throwable $e){gv_flash($e instanceof GvError?$e->getMessage():'Unable to complete the operation. Check server permissions and PHP error logs.',true);}
    gv_redirect(['view'=>'admin']);
}

$view=defined('GV_ADMIN_ENTRY')?'admin':gv_scalar($_GET['view']??'catalog',30);
if(!in_array($view,['catalog','title','watch','admin','account','list','catalogs','addon_catalog','addon_title'],true))$view='catalog';
if(!defined('GV_ADMIN_ENTRY')&&$view==='admin'){
    $edit=gv_int($_GET['edit']??0,1,2147483647,0);$target=['view'=>'admin'];if($edit)$target['edit']=$edit;gv_redirect($target);
}
if(!$installed&&!defined('GV_ADMIN_ENTRY')){
    http_response_code(503);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>Setup pending</title><h1>Site setup pending</h1><p>The administrator has not completed setup yet.</p></html>';
    exit;
}
if($installed&&!defined('GV_ADMIN_ENTRY')&&($_GET['view']??'')==='captions'){
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
    try{
        gv_rate($db,'captions',90,60);
        [$mime,$body]=gv_caption_request($db,$key,gv_scalar($_GET['ticket']??'',7600));
        header('Content-Type: '.$mime.'; charset=utf-8');echo $body;
    }catch(Throwable $ignored){http_response_code(404);}
    exit;
}
if($installed&&!defined('GV_ADMIN_ENTRY')&&($_GET['view']??'')==='addon_feed'){
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    try{
        gv_rate($db,'addon-feed',240,60);
        $aid=gv_int($_GET['addon']??0,1,2147483647,0);
        $ck=gv_scalar($_GET['catalog']??'',32);
        $selected=gv_catalog_selected(gv_catalog_groups($db,$key,false),$aid,$ck);
        if(!$selected)throw new GvError('Catalog unavailable.');
        [$a,$c]=$selected;
        $term=gv_scalar($_GET['addon_q']??'',140);
        [$filters,$missing]=gv_catalog_extras($c,$term!==''?['search'=>$term]:[],0);
        if($missing){echo json_encode(['required'=>true]);exit;}
        $result=gv_catalog_items($db,$key,$a,$c,$filters);
        $tiles=[];foreach(array_slice($result['tiles'],0,24) as $t){
            $tiles[]=['title'=>$t['title'],'poster'=>$t['poster'],'year'=>$t['year'],'url'=>gv_url(gv_native_target($aid,$t['native_type']??$c['type'],$t['id'],$ck,$filters))];
        }
        echo json_encode(['tiles'=>$tiles],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    }catch(Throwable $e){http_response_code(502);echo json_encode(['error'=>'Catalog temporarily unavailable.']);}
    exit;
}
// Supplemental rows load after the initial page. Only public catalog metadata is returned.
if($installed&&!defined('GV_ADMIN_ENTRY')&&($_GET['view']??'')==='home_feed'){
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $result=[];
    try{
        gv_rate($db,'home-feed',120,60);
        $kind=gv_scalar($_GET['feed']??'');
        if($kind==='feature'){
            $mid=gv_int($_GET['id']??0,1,2147483647,0);
            if(!$mid)throw new GvError('Missing title.');
            $lang=substr(gv_get($db,'language','en-US'),0,2);
            $feature=gv_tmdb($db,$key,'/movie/'.$mid,['append_to_response'=>'images','include_image_language'=>$lang.',en,null'],86400);
            if(empty($feature['adult'])){
                $result=['minutes'=>(int)($feature['runtime']??0)];
                foreach($feature['images']['logos']??[] as $logo){
                    $img=gv_image($logo['file_path']??'','w500');
                    if($img!==''&&($logo['aspect_ratio']??0)>1.35){$result['logo']=$img;break;}
                }
            }
        }elseif($kind==='watch_recommendations'){
            $mid=gv_int($_GET['id']??0,1,2147483647,0);$mt=($_GET['type']??'')==='tv'?'tv':'movie';
            if(!$mid)throw new GvError('Missing title.');
            $heading='Recommended';$items=[];$seen=[$mid=>true];
            foreach(['/'.$mt.'/'.$mid.'/recommendations','/'.$mt.'/popular'] as $i=>$path){
                try{$feed=gv_tmdb($db,$key,$path,['page'=>1],$i?1800:3600);}catch(Throwable $e){continue;}
                foreach($feed['results']??[] as $entry){
                    if(!is_array($entry)||!empty($entry['adult'])||(isset($entry['media_type'])&&$entry['media_type']!==$mt))continue;
                    $rid=gv_int($entry['id']??0,1,2147483647,0);if(!$rid||isset($seen[$rid]))continue;$seen[$rid]=true;
                    $art=gv_image($entry['backdrop_path']??null,'w500');$poster=$art==='';
                    if($poster)$art=gv_image($entry['poster_path']??null,'w342');
                    $items[]=['title'=>gv_title($entry),'year'=>gv_year($entry),'image'=>$art,'poster'=>$poster,'url'=>gv_url(['view'=>'title','type'=>$mt,'id'=>$rid])];
                    if(count($items)>=10)break;
                }
                if($items){if($i)$heading=$mt==='tv'?'More series':'More movies';break;}
            }
            $result=['heading'=>$heading,'items'=>$items,'type'=>$mt];
        }elseif($kind==='trending'){
            $feed=gv_tmdb($db,$key,'/trending/all/week',['page'=>1],3600);
            foreach($feed['results']??[] as $entry){
                $media=$entry['media_type']??'';
                if(!empty($entry['adult'])||!in_array($media,['movie','tv'],true)||empty($entry['id']))continue;
                $result[]=['title'=>gv_title($entry),'year'=>gv_year($entry),'image'=>gv_image($entry['poster_path']??null),'url'=>gv_url(['view'=>'title','type'=>$media,'id'=>(int)$entry['id']]),'summary'=>gv_text($entry['overview']??'',350)];
            }
        }
    }catch(Throwable $e){$result=[];}
    echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES);exit;
}
if(!$installed)$view='admin';
$browserWatch=$view==='watch'&&!gv_android_bot();
$sourceRequest=$browserWatch&&($_GET['gc_sources']??'')==='1';
// The ordinary web player opens immediately. The existing synchronous
// route remains available for legacy/embedded clients and automatic recovery.
$fullSearch=$browserWatch&&($_GET['full_search']??'')==='1';
$asyncMode=$_GET['gc_async']??'';
$watchShell=$browserWatch&&!$sourceRequest&&!$fullSearch&&$asyncMode!=='0';
$preferredAddonId=$sourceRequest?gv_int($_GET['gc_provider']??0,0,2147483647,0):0;
$fastWatch=$browserWatch&&!$fullSearch;
$warming=$sourceRequest&&($_GET['gc_warm']??'')==='1';
if($warming&&(!$speed['prefetch']||!isset($_SESSION['gv_csrf'])||!hash_equals($_SESSION['gv_csrf'],(string)($_SERVER['HTTP_X_GC_WARM']??'')))){http_response_code(403);exit;}
$searchScope='';$cachedWire=[];$warmReady=false;
$metadataPending=false;
if($sourceRequest){
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('X-Accel-Buffering: no');
    header('Cache-Control: no-store, private');
    @ini_set('zlib.output_compression','0');
    while(ob_get_level()>0){if(!@ob_end_flush())break;}
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    gv_watch_emit(['event'=>'start']);
}
$site=gv_get($db,'site_name','GameChanger OTT');
if(in_array(strtolower(trim($site)),['vod studio','gamechanger vod studio','gamechanger ott'],true))$site='GameChanger OTT';
$type=($_GET['type']??'')==='tv'?'tv':'movie';
$id=gv_int($_GET['id']??0,1,2147483647,0);
$page=gv_int($_GET['page']??1,1,500,1);
$q=gv_scalar($_GET['q']??'',140);
$season=$type==='tv'?gv_int($_GET['season']??1,0,999,1):1;
$episode=$type==='tv'?gv_int($_GET['episode']??1,1,9999,1):1;
$isHome=$view==='catalog'&&$q===''&&!isset($_GET['type'])&&$page===1;
$multiSearch=$view==='catalog'&&$q!==''&&!isset($_GET['type']);
$error='';$details=[];$catalog=[];$homeSeries=[];$homeSeriesError='';$recommendations=[];$recommendationHeading='Recommended';$deferRecommendations=false;$seasons=[];$episodes=[];$streams=[];$warnings=[];$selectedEpisode=[];$totalPages=1;$configured=gv_get($db,'tmdb_key')!=='';
// Windows PHP counts blocking network time toward max_execution_time.
if($view==='watch'&&function_exists('set_time_limit'))@set_time_limit(110);
$catalogGroups=[];$selectedCatalog=null;$catalogTiles=[];$catalogFilter=[];$catalogMissing=false;$catalogCanSkip=false;$catalogCount=0;
$catalogAddonId=gv_int($_GET['addon']??0,0,2147483647,0);
$catalogKey=gv_scalar($_GET['catalog']??'',32);
$catalogSkip=gv_int($_GET['skip']??0,0,50000,0);
$catalogStep=gv_int($_GET['step']??100,1,1000,100);
$catalogKind=gv_scalar($_GET['kind']??'',20);
if(!preg_match('/^[A-Za-z0-9_-]{0,20}$/D',$catalogKind))$catalogKind='';
$addonQuery=gv_scalar($_GET['addon_q']??'',140);$addonResults=[];$addonErrors=[];
$catalogSearch=gv_scalar($_GET['catalog_search']??'',140);
$nativeType=gv_scalar($_GET['native_type']??($_GET['type']??''),64);

$nativeMetaId=gv_scalar($_GET['meta']??'',512);
$nativeVideo=gv_scalar($_GET['video']??'',512);
$nativeRoute=$catalogAddonId>0&&in_array($view,['addon_title','watch'],true);
$liveChannel=$nativeRoute&&gv_live_type($nativeType);
$searchKind=$nativeRoute?$nativeType:($type==='tv'?'series':'movie');
if(($watchShell||$sourceRequest)&&$speed['ttl']&&!$liveChannel&&!$fullSearch){
    try{
        $target=$nativeRoute?['addon',$catalogAddonId,$nativeType,$nativeMetaId,$nativeVideo]:[$type,$id,$type==='tv'?$season:0,$type==='tv'?$episode:0];
        $searchScope=gc_scope($db,$target,$speed);
        if($sourceRequest&&random_int(1,12)===1)$db->exec('DELETE FROM source_cache WHERE expires<='.time());
        if($warming&&gc_hits($db,$key,$searchScope)){http_response_code(204);exit;}
    }catch(Throwable $ignored){$searchScope='';}
}
$nativeExtra=is_array($_GET['extra']??null)?$_GET['extra']:[];unset($nativeExtra['skip']);
$nativeTarget=gv_native_target($catalogAddonId,$nativeType,$nativeMetaId,$catalogKey,$nativeExtra);
$nativeBack=['view'=>'catalogs','addon'=>$catalogAddonId];$nativeRecommendations=[];$nativeCachedPoster='';
$nativeVideos=[];
if($nativeRoute){
    try{
        gv_rate($db,'browse',120,60);
        if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$nativeType)||$nativeMetaId===''||in_array($nativeMetaId,['.','..'],true))throw new GvError('Invalid add-on content identifier.');
        if(gv_collection_card($nativeMetaId)){
            if(!$catalogKey||$sourceRequest)throw new GvError('Open this list from its catalog.');
            header('Location: '.gv_url($nativeTarget));exit;
        }
        $discovery=in_array($nativeType,['movie','series'],true)&&gv_catalog_only(gv_catalog_profile($db,$catalogAddonId));
        if($discovery&&$view==='addon_title'&&$configured){
            [$canonical,$resolved]=gv_catalog_identity($db,$key,$nativeType,$nativeMetaId);
            if($resolved){header('Location: '.gv_url(['view'=>'title','type'=>$canonical,'id'=>$resolved]));exit;}
        }
        $meta=gv_native_meta($db,$key,$catalogAddonId,$nativeType,$nativeMetaId,$watchShell);
        if($discovery&&$view==='addon_title'&&$configured&&!empty($meta)&&!preg_match('/^tt[0-9]{5,15}$/D',$nativeMetaId)){
            [$canonical,$resolved]=gv_catalog_identity($db,$key,$nativeType,$nativeMetaId,$meta);
            if($resolved){header('Location: '.gv_url(['view'=>'title','type'=>$canonical,'id'=>$resolved]));exit;}
        }
        if($watchShell&&!$meta)$metadataPending=true;
        $details=['title'=>gv_text($meta['name']??$meta['title']??$nativeMetaId,220),'overview'=>gv_text($meta['description']??'',1200)];
        foreach(is_array($meta['videos']??null)?$meta['videos']:[] as $video){
            if(!is_array($video)||!empty($video['adult'])||!empty($video['isAdult']))continue;
            $vid=gv_scalar($video['id']??'',512);if($vid===''||in_array($vid,['.','..'],true))continue;
            if($discovery&&$nativeType==='series'&&isset($video['season'],$video['episode'])){
                $sn=gv_int($video['season'],0,999,-1);$en=gv_int($video['episode'],1,9999,0);
                if($sn<0||!$en)continue;
                $vid=$nativeMetaId.':'.$sn.':'.$en;
                $nativeVideos[$vid]=sprintf('S%02dE%02d · ',$sn,$en).gv_text($video['title']??$video['name']??$vid,220);
                continue;
            }
            $nativeVideos[$vid]=gv_text($video['title']??$video['name']??$vid,220);
        }
        if($discovery&&$nativeType==='series'&&!$nativeVideos&&!$watchShell)throw new GvError('No episodes available for this series.');
        if($view==='addon_title'&&count($nativeVideos)<=1&&!($discovery&&$nativeType==='series')){header('Location: '.gv_url(array_replace($nativeTarget,['view'=>'watch'],$nativeVideos?['video'=>(string)array_key_first($nativeVideos)]:[])));exit;}
        if((!$playerOnly||gv_title($details)===$nativeMetaId||gv_title($details)==='')&&$catalogKey!==''){
            try{
                $group=gv_catalog_selected(gv_catalog_groups($db,$key,false),$catalogAddonId,$catalogKey);
                if($group&&$group[1]['type']===$nativeType){
                    [$a,$d]=$group;[$filters,$missing]=gv_catalog_extras($d,$nativeExtra,0);
                    $nativeBack=['view'=>'addon_catalog','addon'=>$catalogAddonId,'catalog'=>$catalogKey,'extra'=>$filters];
                    if(!$missing){$result=gv_catalog_items($db,$key,$a,$d,$filters,$view==='watch');foreach($result['tiles'] as $tile){if($tile['id']===$nativeMetaId){$nativeCachedPoster=$tile['poster']??'';if(gv_title($details)===$nativeMetaId||gv_title($details)==='')$details['title']=$tile['title'];}elseif(count($nativeRecommendations)<18)$nativeRecommendations[]=$tile;}}
                }
            }catch(Throwable $e){}
        }
        if($view==='watch'){
            if(!gv_https()&&!gv_local())throw new GvError('Open this site using HTTPS for playback.');
            if(!$watchShell)gv_rate($db,$warming?'prefetch':'play',$warming?15:12,60);
            if(!$watchShell&&$nativeVideo!==''&&!isset($nativeVideos[$nativeVideo]))throw new GvError('Video not found in add-on metadata.');
            $playId=$nativeVideo!==''?$nativeVideo:($nativeVideos?(string)array_key_first($nativeVideos):$nativeMetaId);
            $mediaTitle=gv_title($details);$episodeTitle=$nativeVideos[$playId]??'';if($episodeTitle!==''&&$episodeTitle!==$playId&&$episodeTitle!==$mediaTitle)$mediaTitle.=' - '.$episodeTitle;
            if($sourceRequest)gv_watch_emit(gv_watch_metadata($details,$meta,[],true,$catalogAddonId,$nativeType,$nativeMetaId,$playId,$nativeTarget,$nativeBack,$nativeVideos,$type,$id,$season,$episode,$mediaTitle,$episodeTitle));
            if(!$watchShell)[$streams,$warnings]=gv_streams($db,$key,$type,'',0,1,1,$admin,$catalogAddonId,$nativeType,$playId,$mediaTitle,gv_android_bot(),$fastWatch,$sourceRequest?(static fn($batch)=>gc_push($batch)):null,$preferredAddonId);
            elseif($metadataPending&&gv_title($details)===$nativeMetaId){$details['title']='Loading title…';$mediaTitle=gv_title($details);}
            if(!$admin)$warnings=[];
        }
    }catch(Throwable $e){$ref=gv_catalog_diagnostic($db,$e,(int)$catalogAddonId,'native-playback:'.$catalogKey);$error=($e instanceof GvError?$e->getMessage():'The add-on playback source is temporarily unavailable.').' Error reference: '.$ref;}
}

if(!$nativeRoute&&in_array($view,['catalogs','addon_catalog','addon_title'],true)){
    if(function_exists('set_time_limit'))@set_time_limit(100);
    try{
        gv_rate($db,'browse',120,60);
        $catalogGroups=gv_catalog_groups($db,$key,true);
        if($view==='catalogs'&&$catalogAddonId){
            if(!isset($catalogGroups[$catalogAddonId]))throw new GvError('Add-on unavailable.');
            $catalogGroups=[$catalogAddonId=>$catalogGroups[$catalogAddonId]];
        }
        if($view==='addon_catalog'){
            $selectedCatalog=gv_catalog_selected($catalogGroups,$catalogAddonId,$catalogKey);
            if(!$selectedCatalog)throw new GvError('This catalog is not available or its add-on is disabled.');
            [$catalogAddon,$descriptor]=$selectedCatalog;
            $requested=is_array($_GET['extra']??null)?$_GET['extra']:[];
            [$catalogFilter,$catalogMissing,$catalogCanSkip]=gv_catalog_extras($descriptor,$requested,$catalogSkip);
            if(!$catalogMissing){
                $result=gv_catalog_items($db,$key,$catalogAddon,$descriptor,$catalogFilter);
                $catalogCount=(int)$result['count'];
                foreach($result['tiles'] as $tile){
                    if(gv_collection_card($tile['id'])){$selectedCatalog[1]['name']=$tile['title'];continue;}
                    $catalogTiles[]=$tile;
                }
            }
        }
    }catch(Throwable $e){
        $ref=gv_catalog_diagnostic($db,$e,(int)$catalogAddonId,(string)$catalogKey);
        $error=$e instanceof GvError?$e->getMessage():'The add-on catalog is temporarily unavailable. Error reference: '.$ref;
    }
}
if(!$nativeRoute&&$view!=='admin'&&$view!=='account'&&$view!=='list'&&!in_array($view,['catalogs','addon_catalog','addon_title'],true)){
    try{
        gv_rate($db,'browse',120,60);
        if(!$configured)throw new GvError('The catalog is not configured yet. Add a TMDB credential in Admin.');
        if($view==='catalog'){
            $path=$q!==''?'/search/'.($multiSearch?'multi':$type):'/'.$type.'/popular';
            $params=['page'=>$page];if($q!=='')$params+=['query'=>$q,'include_adult'=>'false'];
            $res=gv_tmdb($db,$key,$path,$params,900);
            $results=is_array($res['results']??null)?$res['results']:[];
            if($multiSearch){
                $seenCatalog=[];
                foreach($results as $item){
                    if(!is_array($item)||!empty($item['adult']))continue;
                    $media=$item['media_type']??'';
                    $entries=$media==='person'&&is_array($item['known_for']??null)?$item['known_for']:[$item];
                    foreach($entries as $entry){
                        if(!is_array($entry)||!empty($entry['adult'])||!is_numeric($entry['id']??null)||!in_array($entry['media_type']??'',['movie','tv'],true))continue;
                        $k=$entry['media_type'].':'.$entry['id'];if(isset($seenCatalog[$k]))continue;
                        $seenCatalog[$k]=true;$catalog[]=$entry;
                    }
                }
            }else{
                $catalog=array_values(array_filter($results,static fn($i)=>is_array($i)&&empty($i['adult'])&&is_numeric($i['id']??null)));
            }
            $totalPages=max(1,min(500,(int)($res['total_pages']??1)));
            if($isHome){
                try{
                    $seriesResult=gv_tmdb($db,$key,'/tv/popular',['page'=>1],1800);
                    $homeSeries=array_values(array_filter(is_array($seriesResult['results']??null)?$seriesResult['results']:[],static fn($i)=>is_array($i)&&empty($i['adult'])&&is_numeric($i['id']??null)));
                }catch(Throwable $e){$homeSeriesError='Popular series are temporarily unavailable.';}
            }
        }else{
            if(!$id)throw new GvError('Title not found.');
            if($view==='watch'&&!gv_https()&&!gv_local())throw new GvError('Open this site using HTTPS for playback.');
            $details=gv_tmdb($db,$key,'/'.$type.'/'.$id,['append_to_response'=>'external_ids'],3600,$watchShell);
            if($watchShell&&!$details){$metadataPending=true;$details=['id'=>$id,'title'=>'Loading title…'];}
            if(!empty($details['adult']))throw new GvError('This catalog does not support adult-only titles.');
            if($type==='tv'&&!$metadataPending){
                $seasons=array_values(array_filter(is_array($details['seasons']??null)?$details['seasons']:[],static fn($s)=>is_array($s)&&isset($s['season_number'])&&(int)$s['season_number']>=0&&$s['season_number']<=999));
                $valid=array_map(static fn($s)=>(int)$s['season_number'],$seasons);
                if(!$valid)throw new GvError('No seasons are available.');
                if(!in_array($season,$valid,true)){
                    if($view==='watch')throw new GvError('Season not found.');
                    $season=in_array(1,$valid,true)?1:$valid[0];
                }
                $sData=gv_tmdb($db,$key,'/tv/'.$id.'/season/'.$season,[],3600,$watchShell);
                $episodes=is_array($sData['episodes']??null)?$sData['episodes']:[];
                foreach($episodes as $ep)if(is_array($ep)&&(int)($ep['episode_number']??0)===$episode){$selectedEpisode=$ep;break;}
                if($view==='watch'&&!$watchShell&&!$selectedEpisode)throw new GvError('Episode not found.');
                if($view==='title'&&!$selectedEpisode){
                    foreach($episodes as $ep)if(is_array($ep)&&(int)($ep['episode_number']??0)>0){$selectedEpisode=$ep;$episode=(int)$ep['episode_number'];break;}
                }
            }
            if($view==='watch'){
                if(!$watchShell)gv_rate($db,$warming?'prefetch':'play',$warming?15:12,60);
                $imdb='';if(!$watchShell)try{$imdb=gv_imdb($db,$key,$type,$id,$details);}catch(GvError $e){$imdb='';}
                $mediaTitle=gv_title($details).($type==='tv'?sprintf(' - S%02dE%02d',$season,$episode).(!empty($selectedEpisode['name'])?' - '.$selectedEpisode['name']:''):'');
                if($sourceRequest)gv_watch_emit(gv_watch_metadata($details,[],$selectedEpisode,false,0,'','','',[],[],[],$type,$id,$season,$episode,$mediaTitle));
                if(!$watchShell)[$streams,$warnings]=gv_streams($db,$key,$type,$imdb,$id,$season,$episode,$admin,0,'','',$mediaTitle,gv_android_bot(),$fastWatch,$sourceRequest?(static fn($batch)=>gc_push($batch)):null,$preferredAddonId,gv_content_expected($details,$type,$id,$imdb,$season,$episode,$selectedEpisode));
                if(!$admin)$warnings=[];
            }
        }
    }catch(Throwable $e){$ref=gv_catalog_diagnostic($db,$e,0,'tmdb:'.$view.':'.$type.':'.$id.':'.$season.':'.$episode);$error=($e instanceof GvError?$e->getMessage():'The catalog or playback source is temporarily unavailable.').' Error reference: '.$ref;}
}
if($sourceRequest){
    if(!$nativeRoute&&$type==='movie'&&!$streams&&$error==='')$error='No source with matching movie title and release year was confirmed. Retry playback to search again.';
    if($warming){http_response_code(204);exit;}
    gv_watch_emit(['event'=>'complete','sources'=>gc_wire($streams),'error'=>$error]);exit;
}
if($watchShell&&!$error&&!$metadataPending&&$searchScope&&(!$nativeRoute||$nativeVideo===''||isset($nativeVideos[$nativeVideo])))$cachedWire=gc_hits($db,$key,$searchScope);
// Recommendations are only fetched for the ordinary Watch page; standalone playback stays lean.
if($view==='watch'&&!$playerOnly&&$details&&!empty($details['id'])&&empty($details['adult'])){
    $collectRecommendations=static function(array $response) use($id,$type):array{
        $result=[];$seen=[$id=>true];
        foreach(is_array($response['results']??null)?$response['results']:[] as $entry){
            if(!is_array($entry)||!empty($entry['adult']))continue;
            if(isset($entry['media_type'])&&$entry['media_type']!==$type)continue;
            $entryId=gv_int($entry['id']??0,1,2147483647,0);
            if(!$entryId||isset($seen[$entryId]))continue;
            $seen[$entryId]=true;$entry['id']=$entryId;$result[]=$entry;
            if(count($result)>=10)break;
        }
        return $result;
    };
    try{$recommendations=$collectRecommendations(gv_tmdb($db,$key,'/'.$type.'/'.$id.'/recommendations',['page'=>1],3600,true));}catch(Throwable $e){}
    if(!$recommendations){
        $deferRecommendations=true;
        $recommendationHeading=$type==='tv'?'More series':'More movies';
        try{$recommendations=$collectRecommendations(gv_tmdb($db,$key,'/'.$type.'/popular',['page'=>1],1800,true));}catch(Throwable $e){}
    }
}
$library=$customer&&$view!=='admin'?gc_data($db,(int)$customer['id']):null;
$flash=$_SESSION['gv_flash']??null;unset($_SESSION['gv_flash']);
$homeEnabled=$isHome?$db->query('SELECT id FROM addons WHERE enabled=1')->fetchAll(PDO::FETCH_COLUMN):[];
$menuAddons=$db->query("SELECT id,menu_name FROM addons WHERE enabled=1 AND menu_name<>'' ORDER BY sort_order,id")->fetchAll();
$editing=null;$editingManifest='';$allAddons=[];
if($view==='admin'&&$admin){
    $allAddons=gv_addons($db);
    $profiles=gv_catalog_groups($db,$key,false);
    foreach($allAddons as $i=>$row){
        $supported=$profiles[$row['id']]['info']['mediaTypes']??[];
        if($supported)$allAddons[$i]['types']=json_encode(array_map(static fn($t)=>gv_live_type($t)?'Live TV':$t,$supported));
    }
    $editId=gv_int($_GET['edit']??0,1,2147483647,0);
    foreach($allAddons as $a)if((int)$a['id']===$editId){$editing=$a;break;}
    if($editing){try{$editingManifest=gv_open($editing['manifest_enc'],$key);}catch(GvError $e){$error='The saved manifest could not be opened. Enter a replacement URL.';}}
}
$posterCard=static function(array $item,string $type,bool $landscape=false):void{
    $poster=$landscape?gv_image($item['backdrop_path']??null,'w780'):gv_image($item['poster_path']??null);
    if($poster==='')$poster=gv_image($item['poster_path']??null);
    $title=gv_title($item);$year=gv_year($item);
?>
<a class="poster-card" data-key="<?=gv_e($type)?>:<?=(int)$item['id']?>" data-genres="<?=gv_e(implode(',',array_filter((array)($item['genre_ids']??[]),'is_int')))?>" href="<?=gv_link(['view'=>'title','type'=>$type,'id'=>(int)$item['id']])?>">
    <div class="poster-image"><?php if($poster!==''):?><img loading="lazy" src="<?=gv_e($poster)?>" alt="<?=gv_e($title)?>"><?php else:?><span class="no-poster"><?=gv_e($title)?></span><?php endif;?><?php if(!empty($item['overview'])):?><span class="gc-summary"><?=gv_e(gv_text($item['overview'],350))?></span><?php endif;?></div>
    <span class="poster-title"><?=gv_e($title)?></span><span class="poster-year"><?=gv_e($year?:($type==='tv'?'Series':'Movie'))?></span>
</a>
<?php };
$recommendationPanel=static function() use($recommendations,$recommendationHeading,$type,$nativeRoute,$nativeRecommendations,$catalogAddonId,$catalogKey,$nativeExtra,$deferRecommendations,$id):void{
if($nativeRoute){?>
<aside class="card recommendations-panel" aria-labelledby="recommendations-heading">
    <div class="recommendations-heading"><h2 id="recommendations-heading">More from this category</h2></div>
    <?php if($nativeRecommendations):?><div class="recommendations-list">
        <?php foreach($nativeRecommendations as $tile):?>
        <a class="recommendation-card" href="<?=gv_link(gv_native_target($catalogAddonId,$tile['native_type'],$tile['id'],$catalogKey,$nativeExtra))?>">
            <div class="recommendation-art poster-fallback"><?php if($tile['poster']):?><img loading="lazy" decoding="async" referrerpolicy="no-referrer" src="<?=gv_e($tile['poster'])?>" alt=""><?php else:?><span class="recommendation-placeholder" aria-hidden="true">▶</span><?php endif;?></div>
            <div class="recommendation-info"><strong><?=gv_e($tile['title'])?></strong></div>
            <span class="recommendation-arrow" aria-hidden="true">›</span>
        </a><?php endforeach;?>
    </div><?php else:?><p class="muted small">No additional items available from this category.</p><?php endif;?>
</aside>
<?php return;}
?>
<aside class="card recommendations-panel" aria-labelledby="recommendations-heading"<?php if($deferRecommendations):?> data-gc-recommendations="<?=gv_link(['view'=>'home_feed','feed'=>'watch_recommendations','type'=>$type,'id'=>$id])?>"<?php endif;?>>
    <div class="recommendations-heading"><h2 id="recommendations-heading"><?=gv_e($recommendationHeading)?></h2></div>
    <?php if($recommendations):?>
    <div class="recommendations-list">
        <?php foreach($recommendations as $item):
            $title=gv_title($item);$year=gv_year($item);
            $art=gv_image($item['backdrop_path']??null,'w500');
            $posterFallback=$art==='';
            if($posterFallback)$art=gv_image($item['poster_path']??null,'w342');
        ?>
        <a class="recommendation-card" href="<?=gv_link(['view'=>'title','type'=>$type,'id'=>(int)$item['id']])?>">
            <div class="recommendation-art<?=$posterFallback?' poster-fallback':''?>">
                <?php if($art!==''):?><img src="<?=gv_e($art)?>" alt="" loading="lazy" decoding="async"><?php else:?><span class="recommendation-placeholder" aria-hidden="true">▶</span><?php endif;?>
            </div>
            <div class="recommendation-info"><strong><?=gv_e($title)?></strong><span><?=gv_e($year?:($type==='tv'?'Series':'Movie'))?><?php if($year):?> · <?=$type==='tv'?'Series':'Movie'?><?php endif;?></span></div>
            <span class="recommendation-arrow" aria-hidden="true">›</span>
        </a>
        <?php endforeach;?>
    </div>
    <?php else:?><p class="muted small" id="gc-rec-empty"><?=$deferRecommendations?'Loading recommendations…':'No recommendations available right now.'?></p><?php endif;?>
</aside>
<?php }; ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover,interactive-widget=resizes-content">
<title><?=gv_e($site)?><?=isset($details['id'])?' — '.gv_e(gv_title($details)):''?></title>
<style nonce="<?=gv_e($nonce)?>">
:root {
    color-scheme: dark;
    --bg:#0b0c12;--surface:#13151f;--surface2:#1b1e2b;--line:#282b3a;
    --fg:#f5f6fa;--muted:#aeb1c3;--accent:#ad7bff;--accent2:#7c3aed;
    --ok:#9dceaa;--danger:#f4a9a1;--serif:Georgia,"Times New Roman",serif;
    --sans:system-ui,-apple-system,"Segoe UI",Arial,sans-serif;--gutter:clamp(20px,3.12vw,64px);
}
*{box-sizing:border-box}html{min-height:100%;scrollbar-color:#514b41 var(--bg)}
body{margin:0;min-height:100vh;background:var(--bg);font:16px/1.48 var(--sans);color:var(--fg)}
a{color:inherit;text-decoration:none}button,input,select,textarea{font:inherit}
button,a,input,select,textarea,summary{touch-action:manipulation}button,summary{cursor:pointer}
button:focus-visible,a:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible,summary:focus-visible{outline:2px solid var(--accent);outline-offset:4px}
.top{position:sticky;top:0;z-index:20;display:flex;align-items:center;gap:clamp(18px,2.65vw,44px);min-height:60px;padding:8px var(--gutter);background:#1b1b19f5;border-bottom:1px solid #383631;backdrop-filter:blur(16px)}
.brand{display:flex;align-items:center;gap:14px;min-width:0;flex:none;font-family:var(--sans);font-weight:350;font-size:clamp(17px,1.5vw,25px);letter-spacing:.20em;text-transform:uppercase;white-space:nowrap}
.brand>span:last-child{max-width:280px;overflow:hidden;text-overflow:ellipsis}
.brand-mark{display:block;position:relative;width:36px;height:30px;flex:none}
.brand-mark:before,.brand-mark:after{content:"";position:absolute;width:22px;height:20px;border:1.6px solid #e2cba6;transform:rotate(-10deg);top:5px}
.brand-mark:before{left:1px}.brand-mark:after{left:12px;top:2px;transform:rotate(-8deg)}
.nav{display:flex;align-items:center;gap:clamp(16px,2.65vw,44px);padding-left:clamp(18px,2.4vw,40px);border-left:1px solid #6d6558;flex:none;white-space:nowrap;font:clamp(16px,1.26vw,22px)/1.2 var(--serif)}
.nav a{position:relative;padding:8px 1px;color:#e5dfd5}
.nav a:after{content:"";position:absolute;bottom:0;left:0;right:0;height:2px;background:transparent}
.nav a.active:after,.nav a:hover:after{background:var(--accent)}
.nav a.active{color:#f9edd9}.spacer{flex:1;min-width:0}
.search{display:flex;align-items:center;gap:9px;border:1px solid #514d45;border-radius:14px;padding:0 13px;min-width:150px;width:min(320px,23vw);flex:0 1 328px;background:#242421}
.search input[type=search]{border:0;background:transparent;padding:8px 0;font:clamp(13px,1.05vw,17px)/1.3 var(--serif);width:100%;min-width:0;outline:none}
.search input::placeholder{color:#a69e91}.search:focus-within{border-color:var(--accent)}
.search-icon{display:block;position:relative;background:none;border:0;width:24px;height:27px;flex:none;padding:0}
.search-icon:before{content:"";position:absolute;left:4px;top:4px;width:14px;height:14px;border:1.5px solid var(--fg);border-radius:100%}
.search-icon:after{content:"";position:absolute;left:17px;top:18px;width:8px;height:1.5px;background:var(--fg);transform:rotate(45deg)}
.account-menu{position:relative;flex:none;padding-left:clamp(14px,1.8vw,30px);border-left:1px solid #6d6558}
.account-menu summary{display:flex;align-items:center;gap:12px;list-style:none;font:clamp(15px,1.2vw,20px)/1 var(--serif)}
.account-menu summary::-webkit-details-marker{display:none}
.account-avatar{position:relative;display:flex;align-items:center;justify-content:center;overflow:hidden;width:39px;height:39px;border:1px solid #a69374;background:#302d27;border-radius:50%;flex:none}
.account-avatar:before{content:"";width:12px;height:12px;position:absolute;top:7px;background:#a69374;border-radius:50%}
.account-avatar:after{content:"";width:27px;height:22px;position:absolute;top:21px;background:#a69374;border-radius:50% 50% 0 0}
.account-caret{font-family:var(--sans);font-size:14px;color:var(--muted)}
.account-dropdown{position:absolute;top:calc(100% + 12px);right:0;min-width:190px;background:#25231f;border:1px solid #605444;border-radius:5px;padding:6px;box-shadow:0 12px 25px #0007}
.account-dropdown a{display:block;padding:11px 13px;font:14px var(--sans);border-radius:4px}
.account-dropdown a:hover{background:#383127;color:var(--accent)}
.wrap{width:100%;max-width:1920px;margin:0 auto;padding:36px var(--gutter) 56px}
.home-wrap{padding:0 0 42px;max-width:none}
.home-wrap>.alert{margin:20px var(--gutter)}
.hero{position:relative;display:flex;align-items:center;isolation:isolate;overflow:hidden;min-height:clamp(350px,32vw,565px);background:#1b1a18;margin:0 0 28px}
.hero-art{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:center 43%;z-index:-2}
.hero:after{content:"";position:absolute;inset:0;z-index:-1;pointer-events:none;background:linear-gradient(90deg,#0b0c12 0%,#0b0c12f5 7%,#0b0c12c9 27%,#0b0c1248 56%,#0b0c1200 82%),linear-gradient(0deg,#0b0c12 0%,#0b0c1200 42%)}
.hero-home{min-height:clamp(330px,23.2vw,465px);margin:0;align-items:center}
.hero-home .hero-art{left:auto;right:0;width:77%;object-position:center 38%}
.hero-home:after{background:linear-gradient(90deg,#0b0c12 0%,#0b0c12f2 8%,#0b0c12c2 27%,#0b0c1228 56%,transparent 87%),linear-gradient(0deg,#0b0c12 0%,#0b0c1200 30%)}
.hero-body{padding:clamp(30px,3.2vw,60px) clamp(28px,4.3vw,86px);position:relative;width:min(100%,900px);max-width:65%}
.hero-home .hero-body{padding-top:28px;padding-bottom:45px;width:min(100%,950px);max-width:72%}
.title-meta{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0 0 10px;font:500 clamp(12px,.92vw,16px) var(--sans);letter-spacing:.18em;text-transform:uppercase;color:#efe4d4}
.meta-dot{font-size:12px;color:var(--accent)}
.hero h1,.hero h2{margin:0 0 12px;font-family:var(--serif);font-weight:400;text-transform:uppercase;font-size:clamp(33px,3.8vw,76px);line-height:1.05;letter-spacing:-.018em;overflow-wrap:break-word}
.hero p{font:clamp(17px,1.39vw,24px)/1.32 var(--serif);color:#e1e3ed;margin:0 0 24px;max-width:645px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.hero-home p{-webkit-line-clamp:2;margin-bottom:26px}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:9px;background:var(--accent2);border:1px solid var(--accent2);color:#17140f;padding:10px 18px;border-radius:4px;font:600 14px/1.3 var(--sans);transition:background .16s,border-color .16s}
.btn:hover{background:#f3d6ae;border-color:#f3d6ae}
.btn.secondary{background:transparent;border-color:#8d8171;color:var(--fg)}.btn.secondary:hover{border-color:var(--accent);background:#ad7bff12}
.btn.danger{background:#3b2622;border-color:#7d4d43;color:#ffd0c4}.btn:disabled{opacity:.47;cursor:not-allowed}
.btn-row{display:flex;align-items:center;flex-wrap:wrap;gap:12px}
.hero .btn-row{gap:23px}.hero .btn{font:400 clamp(17px,1.22vw,22px)/1.2 var(--serif);min-height:50px;padding:12px clamp(20px,2.25vw,38px)}
.hero-watch{min-width:190px}.hero-info{min-width:150px}
.shelf{padding:0 var(--gutter);margin:0 0 30px;position:relative;z-index:1}
.movie-shelf{margin-top:-10px}
.section-title{display:flex;justify-content:space-between;align-items:baseline;gap:15px;margin:0 0 17px}
.section-title h1,.section-title h2{font:400 clamp(25px,2.02vw,36px)/1.15 var(--serif);letter-spacing:-.015em;margin:0}
.catalog-title{margin-bottom:27px}.catalog-title h1{font-size:clamp(32px,3.1vw,52px)}
.view-all{display:inline-flex;gap:11px;align-items:center;white-space:nowrap;color:var(--accent);font:400 clamp(15px,1.13vw,20px)/1.2 var(--serif)}
.view-all span{font-size:30px;line-height:.65}.view-all:hover{text-decoration:underline}
.grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:26px 16px}
.shelf .grid{gap:18px 16px}
.poster-card{min-width:0;display:flex;flex-direction:column;gap:3px}
.poster-image{position:relative;aspect-ratio:2/3;background:#1b1d28;border-radius:3px;overflow:hidden;display:grid;place-items:center;transition:filter .18s,box-shadow .18s}
.poster-image img{width:100%;height:100%;object-fit:cover;object-position:center 45%}
.poster-card:hover .poster-image{filter:brightness(1.1);box-shadow:0 0 0 1.5px #ad7bff}
.poster-card:focus-visible{outline:2px solid var(--accent)}
.movie-shelf .poster-image{aspect-ratio:6/7}
.poster-title{font:400 clamp(15px,1.13vw,20px)/1.22 var(--serif);text-transform:uppercase;margin-top:5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.poster-year{font:400 clamp(14px,1.03vw,18px)/1.2 var(--serif);color:#a4a8b9}
.series-shelf .grid{grid-template-columns:repeat(4,minmax(0,1fr))}
.series-shelf .poster-image{aspect-ratio:16/9}
.no-poster{padding:14px;text-align:center;font:400 18px var(--serif);color:var(--muted)}
.catalog-grid{grid-template-columns:repeat(6,minmax(0,1fr))}
.narrow{width:min(620px,100%);margin:35px auto}
.muted{color:var(--muted)}.small{font-size:13px}.help{font-size:13px;color:var(--muted);font-weight:400}
.card{background:var(--surface);border:1px solid var(--line);border-radius:6px;padding:24px;margin:0 0 20px}
.card h2,.card h3{font-family:var(--serif);font-weight:400;margin:0 0 13px}.card h2{font-size:25px}
.card p{margin:7px 0 13px}.empty{padding:36px;text-align:center;color:var(--muted)}
.alert{background:#362c21;border:1px solid #7b654a;color:#e9d1ac;padding:13px 16px;border-radius:5px;margin:0 0 19px;white-space:pre-wrap}
.alert.error{background:#382521;border-color:#864c41;color:#ffd1c6}.alert.ok{background:#253429;border-color:#49674d;color:#d1efcc}
.genres{display:flex;gap:8px;flex-wrap:wrap;margin:13px 0}.chip{border:1px solid #685a49;background:#241f19;border-radius:3px;padding:4px 10px;color:#e7d6bd;font-size:12px}
.pagination{display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:16px;margin:35px 0 0}
.layout{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:24px}
.watch-wrap .layout{grid-template-columns:minmax(0,2.15fr) minmax(260px,1fr);align-items:start}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.form-grid .wide{grid-column:1/-1}
label.field{display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:600;color:#e8e9f3}
input:not([type=checkbox]):not([type=range]),select,textarea{background:#10121b;color:var(--fg);border:1px solid #373949;border-radius:5px;padding:10px 12px;width:100%;min-width:0}
textarea{min-height:80px;resize:vertical}.check{display:flex;gap:9px;align-items:flex-start;line-height:1.4;color:#ced1df;font-size:14px;margin:13px 0}
.check input{accent-color:var(--accent);margin:3px 0 0;flex:none}.form-actions{margin-top:17px;display:flex;gap:10px;flex-wrap:wrap}
.source-row,.addon-row{border-top:1px solid var(--line);padding:14px 0;display:flex;align-items:center;justify-content:space-between;gap:12px}
.source-row:first-of-type,.addon-row:first-of-type{border-top:0}
.source-row strong,.addon-row strong{overflow-wrap:anywhere}.source-row>div,.addon-row>div{min-width:0}
.source-detail{font-size:13px;color:var(--muted);white-space:pre-line;overflow-wrap:anywhere}
.source-list{max-height:60vh;overflow:auto;padding-right:6px}.state{font-size:12px;font-weight:700;color:var(--ok)}.off{color:var(--muted)}
.player{position:relative;border:1px solid var(--line);border-radius:5px;background:black;aspect-ratio:16/9;overflow:hidden}
.player video{width:100%;height:100%;object-fit:contain}.player-toolbar{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;padding-top:14px}
.player-toolbar .btn{min-height:42px}.player-setting{display:flex;flex-direction:column;gap:4px;font-size:12px;color:var(--muted)}
.player-setting select{min-height:42px;width:auto;max-width:100%;padding:8px 10px}.player-toolbar .check{flex-direction:row;align-items:center;margin:0 0 12px;gap:6px}
#player-status{min-height:20px;margin-top:10px;overflow-wrap:anywhere}
.episode{display:grid;grid-template-columns:140px minmax(0,1fr) auto;gap:16px;align-items:center;padding:13px 0;border-top:1px solid var(--line)}
.episode:first-of-type{border-top:0}.episode img,.episode-still{width:140px;aspect-ratio:16/9;object-fit:cover;background:var(--surface2);border-radius:4px}
.episode h3{margin:0 0 4px;font-size:17px}.episode p{margin:0;color:var(--muted);font-size:13px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.season-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:13px}
.footer{color:var(--muted);font-size:12px;text-align:center;padding:20px 16px;border-top:1px solid var(--line)}.footer a{color:var(--accent)}
code{overflow-wrap:anywhere;color:var(--accent)}.mini{margin:0}.mini button{margin:0}.admin-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 0 18px}
.admin-heading h1{font:400 34px var(--serif);margin:0}.setup-step{padding:13px;background:#231e17;border:1px solid var(--line);border-radius:5px;margin-bottom:15px}.warning{color:#edc593}
@media(max-width:1280px){
    .top{gap:18px}.nav{gap:22px;padding-left:20px}.brand{font-size:18px;letter-spacing:.16em;gap:10px}.brand-mark{width:32px}
    .search{width:25vw;max-width:260px}.account-menu{padding-left:15px}.account-menu summary{gap:9px}
    .hero-home .hero-body{max-width:80%}.hero h1{font-size:clamp(34px,4.2vw,62px)}
}
@media(max-width:1100px){
    .top{flex-wrap:wrap;gap:8px 16px;padding:10px var(--gutter)}.brand{flex:1}.top .spacer{display:none}
    .account-menu{order:2;border-left:0;padding-left:0}.nav{order:3;width:100%;border-left:0;padding:0;justify-content:space-between;gap:16px;font-size:18px}
    .search{order:4;width:100%;max-width:none;flex:1 0 100%}.hero-home .hero-body{max-width:90%}
    .hero-home{min-height:350px}.hero-home:after{background:linear-gradient(90deg,#0b0c12 0%,#0b0c12a8 42%,#0b0c1225 100%),linear-gradient(0deg,#0b0c12 0%,transparent 35%)}
    .layout,.watch-wrap .layout{grid-template-columns:1fr}.grid,.catalog-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:20px 14px}
    .series-shelf .grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:560px){
    :root{--gutter:18px}.top{position:relative}.brand{font-size:17px}.account-menu summary{font-size:15px;gap:7px}.account-avatar{width:33px;height:33px}.account-avatar:before{top:5px}.account-avatar:after{top:18px}
    .nav{font-size:17px;gap:8px}.search{border-radius:8px}
    .hero,.hero-home{min-height:430px;align-items:flex-end}.hero .hero-art,.hero-home .hero-art{width:100%;object-position:65% top}
    .hero:after,.hero-home:after{background:linear-gradient(0deg,#0b0c12 0%,#0b0c12 12%,#0b0c12d9 39%,#0b0c1208 88%),linear-gradient(90deg,#0b0c1255,transparent)}
    .hero .hero-body,.hero-home .hero-body{padding:36px var(--gutter) 42px;width:100%;max-width:none}
    .hero h1,.hero h2{font-size:clamp(30px,8.6vw,43px)}.hero p{font-size:17px}.hero-home p{-webkit-line-clamp:3}
    .hero .btn{min-height:45px;font-size:17px;padding:10px 16px}.hero-watch,.hero-info{min-width:0}
    .hero .btn-row{gap:10px}.movie-shelf{margin-top:-4px}.shelf{margin-bottom:26px}.section-title{margin-bottom:12px}
    .grid,.catalog-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 12px}.shelf .grid{gap:16px 12px}
    .form-grid{grid-template-columns:1fr}.card{padding:17px}.source-row,.addon-row{flex-wrap:wrap}
    .episode{grid-template-columns:95px minmax(0,1fr);gap:12px}.episode img,.episode-still{width:95px}.episode .btn{grid-column:2;justify-self:start}
}
@media(prefers-reduced-motion:reduce){*{transition:none!important}}

/* Dedicated player-only routes: silent server cycling, edge-to-edge video. */
.player-only{background:#000;min-height:100vh;min-height:100dvh;height:100vh;height:100dvh;overflow:hidden;color:#eee}
.player-only .wrap{max-width:none;width:100%;padding:0;min-height:100vh;min-height:100dvh}
.player-only .standalone-layout{display:block;position:relative;height:100vh;height:100dvh;overflow:hidden}
.player-only .playback-area{position:relative;width:100%;height:100%;background:#000}
.player-only .player{width:100%;height:100%;aspect-ratio:auto;border:0;border-radius:0;overflow:hidden}
.player-only .player video{display:block;width:100%;height:100%;object-fit:contain}
.standalone-source-data{display:none!important}
.player-only #player-status{position:absolute;width:1px;height:1px;min-height:0;overflow:hidden;clip-path:inset(50%);white-space:nowrap;margin:-1px;padding:0;border:0}
.player-only #player-status.playback-failed{width:auto;height:auto;min-height:0;clip-path:none;overflow:visible;white-space:normal;position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);margin:0;padding:14px 20px;text-align:center;color:#e8e8e8;background:#111d;border-radius:6px;max-width:min(480px,90vw);pointer-events:none}
.player-only .card.empty,.player-only .alert{max-width:560px;margin:24px auto;text-align:center}
@media(max-width:560px){.player-only .card.empty,.player-only .alert{margin:20px 12px}}
/* Standalone playback chrome. Keep normal catalog and admin pages untouched. */
.gc-embed-ui[hidden],.gc-embed-ui [hidden]{display:none!important}
.gc-embed-ui{position:absolute;inset:0;z-index:3;pointer-events:none;color:#f4f0e9;font-family:var(--sans);font-size:13px}
.gc-embed-ready video{cursor:pointer}
.gc-embed-ready.gc-controls-hidden video{cursor:none}
.player-only .gc-embed-ready ~ #player-status.playback-failed{width:1px;height:1px;min-height:0;clip-path:inset(50%);overflow:hidden;white-space:nowrap;margin:-1px;padding:0;border:0}
.gc-embed-center{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);display:flex;flex-direction:column;align-items:center;gap:13px;text-align:center;width:min(90%,340px);pointer-events:none;text-shadow:0 1px 5px #000}
/* The source wheel advances on actual failover, never on a fake timer. */
.gc-embed-spinner{--wheel-progress:0%;position:relative;display:grid;place-items:center;width:clamp(84px,13vw,104px);aspect-ratio:1;border-radius:50%;background:conic-gradient(#ad7bff 0 var(--wheel-progress),#ffffff2a var(--wheel-progress) 100%);box-shadow:0 3px 30px #0005}
.gc-embed-spinner::before{content:"";position:absolute;inset:5px;border-radius:50%;background:#101110}
.gc-embed-spinner::after{content:"";position:absolute;inset:-5px;border:2px solid transparent;border-top-color:#ad7bff;border-right-color:#ad7bff45;border-radius:50%;animation:gc-player-spin 1.05s linear infinite}
.gc-embed-wheel-number{position:relative;z-index:1;display:flex;flex-direction:column;gap:2px;text-shadow:none;line-height:1.05;color:#f5ede2}
.gc-embed-wheel-number strong{font-size:clamp(20px,4vw,26px);font-weight:650;font-variant-numeric:tabular-nums;letter-spacing:.015em}
.gc-embed-wheel-number small{font-size:10px;color:#bfb4a5;font-weight:500;letter-spacing:.07em;text-transform:uppercase}
.gc-embed-message{font-variant-numeric:tabular-nums}
@keyframes gc-player-spin{to{transform:rotate(360deg)}}
.gc-embed-message{font-size:13px;color:#e8e4dc;line-height:1.5}
.gc-embed-center button{pointer-events:auto;background:#ad7bff;border:0;border-radius:999px;color:#1c1914;min-width:76px;min-height:48px;padding:12px 22px;font-weight:650;box-shadow:0 5px 35px #0007}
.gc-embed-center button:hover{background:#f5ddb9}
.gc-embed-chrome{position:absolute;bottom:0;left:0;right:0;padding:44px clamp(12px,2.5vw,42px) max(13px,env(safe-area-inset-bottom));background:linear-gradient(transparent,#0009 36%,#000e);transition:opacity .22s ease-out;pointer-events:auto}
.gc-controls-hidden .gc-embed-chrome{opacity:0;pointer-events:none}
.gc-embed-progress{width:100%;display:block;accent-color:#ad7bff;cursor:pointer;height:16px;margin:0 0 7px;padding:0;border:0;background:transparent;box-shadow:none}
.gc-embed-progress:disabled{opacity:.5;cursor:default}
.gc-embed-row{display:flex;align-items:center;gap:7px;flex-wrap:wrap}
.gc-embed-row button,.gc-embed-settings button{background:transparent;border:0;color:#faf7f2;border-radius:6px;min-height:40px;min-width:40px;padding:6px 9px;font:600 14px/1.1 var(--sans);text-shadow:0 1px 5px #000;white-space:nowrap}
.gc-embed-row button:hover,.gc-embed-row button[aria-expanded=true]{background:#ffffff20}
.gc-embed-row button:disabled{opacity:.35;cursor:default;background:transparent}
.gc-embed-row button.gc-embed-track-button{font-size:12px;letter-spacing:.01em}
.gc-embed-row button:focus-visible,.gc-embed-center button:focus-visible{outline:2px solid #ad7bff;outline-offset:2px}
.gc-embed-row button.gc-embed-play{font-size:19px}
.gc-embed-time{font-size:12px;font-variant-numeric:tabular-nums;white-space:nowrap;line-height:1.2;color:#f1e9da}
.gc-embed-volume{width:76px;max-width:12vw;accent-color:#ad7bff;height:16px}
.gc-embed-spacer{flex:1}
.gc-embed-settings{position:absolute;bottom:80px;right:clamp(12px,2.5vw,42px);width:min(290px,calc(100vw - 24px));max-height:calc(100dvh - 100px);overflow:auto;pointer-events:auto;display:grid;gap:12px;padding:16px;background:#181817f5;border:1px solid #ffffff24;border-radius:10px;box-shadow:0 10px 32px #0007}
.gc-embed-settings label{display:grid;grid-template-columns:1fr minmax(95px,1fr);gap:10px;align-items:center;font-size:13px;color:#e5ded2}
.gc-embed-settings select{width:100%;min-width:0;padding:7px 8px;background:#2d2a26;border:1px solid #54504a;border-radius:5px;color:white;font-size:12px}
.gc-embed-settings .gc-embed-settings-heading{display:flex;align-items:center;justify-content:space-between;font-weight:650;font-size:14px}
.gc-embed-settings-heading button{min-height:28px;min-width:28px;padding:4px}
@media(max-width:540px){.gc-embed-row{gap:2px}.gc-embed-row button{min-width:33px;min-height:38px;font-size:12px;padding:4px 6px}.gc-embed-volume{display:none}.gc-embed-time{font-size:11px}.gc-embed-chrome{padding-left:8px;padding-right:8px}.gc-embed-settings{bottom:73px}}
@media(max-width:440px){.gc-embed-row{flex-wrap:wrap}.gc-embed-time{order:-1;flex-basis:100%;padding:1px 0 3px}.gc-embed-settings{bottom:94px}}
@media(max-width:340px){.gc-embed-row button{min-width:29px;padding:3px 4px}.gc-embed-time{font-size:10px}.gc-embed-row{gap:1px}}
@media(max-height:290px){.gc-embed-chrome{padding-top:22px;padding-bottom:5px}.gc-embed-row button{min-height:30px}.gc-embed-settings{bottom:57px}}
@media(prefers-reduced-motion:reduce){.gc-embed-chrome{transition:none}.gc-embed-spinner::after{animation:none}}


.addon-catalog-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}
.catalog-tile{display:flex;flex-direction:column;justify-content:center;gap:8px;min-height:91px;padding:19px;background:#13151f;border:1px solid #282b3a;border-radius:4px}
.catalog-tile:hover{border-color:var(--accent);background:#1b1b2c}
.catalog-tile strong{font:400 21px/1.2 var(--serif);overflow-wrap:anywhere}
.catalog-tile span{font-size:13px;color:var(--muted)}
.catalog-group{margin:0 0 35px}
.catalog-filter{display:flex;align-items:flex-end;flex-wrap:wrap;gap:12px;margin:0 0 28px}
.catalog-filter label{min-width:160px;flex:0 1 280px}.catalog-filter .btn{min-height:43px}
@media(min-width:1101px) and (max-width:1440px){.top{gap:14px}.nav{gap:17px;padding-left:16px}.brand{font-size:17px}.search{flex:0 1 240px}.account-menu{padding-left:12px}.account-menu summary{gap:6px}}
@media(max-width:1100px){.nav{gap:10px;flex-wrap:wrap}.addon-catalog-grid{grid-template-columns:repeat(auto-fit,minmax(180px,1fr))}}
@media(max-width:560px){.nav{font-size:15px;gap:7px}.addon-catalog-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.catalog-tile{padding:13px;min-height:82px}.catalog-tile strong{font-size:17px}.catalog-filter label{flex:1 1 140px;min-width:0}}


/* GameChanger OTT — consistent cinematic theme across catalog, details, admin and player. */
:root{--bg:#0b0c12;--surface:#13151f;--surface2:#1b1e2b;--line:#282b3a;--fg:#f5f6fa;--muted:#aeb1c3;--accent:#ad7bff;--accent2:#7c3aed;--ok:#70d7a8;--danger:#f9a8a8;--gutter:clamp(20px,2.1vw,42px);--serif:var(--sans)}
html{scrollbar-color:#38354a var(--bg);scroll-behavior:smooth}
body:not(.player-only){background:var(--bg);color:var(--fg)}
.top{min-height:70px;padding:10px clamp(22px,2.5vw,48px);background:#10111af7;border-bottom:1px solid #232534;gap:clamp(16px,2.15vw,36px);backdrop-filter:blur(18px)}
.brand{font-family:var(--sans);font-weight:750;font-size:clamp(15px,1.25vw,23px);letter-spacing:-.035em;gap:12px;text-transform:uppercase}
.brand-mark{width:34px;height:34px;isolation:isolate}
.brand-mark:before,.brand-mark:after{width:100%;height:100%;left:0;top:0;border:0;transform:none;position:absolute}
.brand-mark:before{background:linear-gradient(140deg,#c084fc 0%,#8b5cf6 40%,#6d28d9 85%);clip-path:polygon(5% 2%,97% 50%,5% 98%,5% 2%)}
.brand-mark:after{background:#10111a;width:58%;height:58%;top:21%;left:24%;clip-path:polygon(0 0,100% 50%,0 100%)}
.nav{font:500 clamp(14px,1.12vw,18px)/1.2 var(--sans);gap:clamp(14px,2.52vw,44px);padding-left:clamp(16px,2.65vw,45px);border-left:1px solid #363849}
.nav a{color:#c6c8d3;padding:12px 0 15px;transition:color .16s}
.nav a.active{font-weight:680;color:#fff}.nav a:hover{color:#fff}
.nav a:after{height:3px;border-radius:2px}
.search{background:#191b26;border:1px solid #3e4254;border-radius:100px;flex:0 1 340px;width:min(320px,22vw);padding:0 12px;gap:7px}
.search input[type=search]{font:400 15px/1.3 var(--sans);padding:10px 0;color:var(--fg)}
.search input::placeholder{color:#999daf}
.search-icon:before{border-color:#e3e4ed}.search-icon:after{background:#e3e4ed}
.admin-link{border-left:1px solid #363849;padding-left:clamp(15px,2vw,30px);font-size:15px;white-space:nowrap;color:#e4e4ed;flex:none}
.admin-link:hover,.admin-link.active{color:var(--accent)}
.wrap{max-width:1920px;padding-top:32px}.home-wrap{max-width:none;padding-top:0}
.hero-carousel{position:relative;isolation:isolate}
.hero-carousel .hero[hidden]{display:none!important}
.hero{background:#0d0f18;border-radius:12px;min-height:clamp(320px,28vw,530px);margin:0 0 24px}
.hero-art{object-position:center 44%;width:100%;height:100%}
.hero:after{background:linear-gradient(90deg,#0b0c12f2 0%,#0b0c12c7 28%,#0b0c1263 56%,#0b0c1200 100%),linear-gradient(0deg,#0b0c12 0%,#0b0c1200 43%)}
.hero-home{min-height:0;height:clamp(350px,26.7vw,520px);border-radius:0;margin:0}
.hero-home .hero-art{width:100%;object-position:center 40%}
.hero-home:after{background:linear-gradient(90deg,#0b0c12f3 0%,#0b0c12bf 27%,#0b0c1240 58%,transparent 100%),linear-gradient(0deg,#0b0c12 0%,#0b0c12b0 10%,transparent 40%)}
.hero-home .hero-body,.hero .hero-body{position:relative;padding:clamp(26px,3vw,52px) clamp(24px,3.4vw,64px);width:min(100%,970px);max-width:68%}
.hero-home .hero-body{padding-top:24px;padding-bottom:44px}
.hero h1,.hero h2{font-family:var(--sans);font-size:clamp(34px,3.5vw,66px);font-weight:800;line-height:1.04;letter-spacing:-.035em;text-transform:uppercase;margin:0 0 14px;max-width:900px}
.hero-home h1{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.title-meta{font:500 clamp(13px,1.12vw,19px)/1.3 var(--sans);letter-spacing:0;text-transform:none;color:#e0e2ef;gap:9px;margin:0 0 12px}
.meta-dot{color:#bcbdd0}
.hero p{font:400 clamp(14px,1.15vw,20px)/1.5 var(--sans);color:#e1e3ed;max-width:640px;margin:0 0 24px}
.hero-home p{-webkit-line-clamp:2}
.btn{background:var(--accent2);border-color:var(--accent2);color:#fff;border-radius:7px;font-family:var(--sans);font-weight:650;min-height:42px}
.btn:hover{background:#9253fa;border-color:#9253fa}
.btn.secondary{background:#11131b66;border-color:#727589;color:#f3f4fb}.btn.secondary:hover{background:#252037;border-color:var(--accent)}
.btn.danger{background:#39212b;border-color:#7c394a;color:#ffd5da}
.hero .btn{font:650 clamp(14px,1.13vw,18px)/1.2 var(--sans);min-height:49px;padding:12px clamp(17px,1.65vw,30px);border-radius:8px}
.hero .btn-row{gap:18px}.hero-watch{min-width:175px;background:linear-gradient(120deg,#8b46ef,#7431db);box-shadow:0 5px 22px #6d28d92a}.hero-info{min-width:135px}
.hero-pagination{position:absolute;z-index:3;right:var(--gutter);bottom:25px;display:flex;align-items:center;gap:12px}
.hero-pagination button{border:0;background:transparent;color:#fff;min-width:36px;min-height:36px;padding:3px;line-height:1;font-size:25px;border-radius:5px}
.hero-pagination button:hover{background:#ffffff14}
.hero-pagination .hero-dot{min-width:22px;min-height:32px;display:grid;place-items:center;padding:0}
.hero-dot:before{content:"";width:8px;height:8px;background:#888b9a;border-radius:50%;transition:background .15s}
.hero-dot[aria-current=true]:before{background:var(--accent);box-shadow:0 0 8px #a855f766}
.shelf{margin:0 0 38px;padding:0 var(--gutter)}.movie-shelf{margin-top:-5px}
.section-title{margin-bottom:16px;align-items:center}.section-title h1,.section-title h2{font-family:var(--sans);font-weight:720;font-size:clamp(23px,1.93vw,34px);letter-spacing:-.035em}
.catalog-title h1{font-size:clamp(30px,2.8vw,48px)}
.view-all{font-family:var(--sans);font-size:clamp(14px,1vw,17px);font-weight:550;color:var(--accent)}
.view-all span{font-size:23px;line-height:.8}
.grid,.catalog-grid,.movie-shelf .grid,.series-shelf .grid{grid-template-columns:repeat(8,minmax(0,1fr));gap:22px 13px}
.shelf .grid{gap:20px 12px}
.poster-image,.movie-shelf .poster-image,.series-shelf .poster-image{aspect-ratio:2/3;border-radius:8px;background:#1b1d28;box-shadow:0 1px 4px #0002}
.poster-image img{object-position:center;display:block}
.poster-card{gap:2px;transition:transform .2s ease}
.poster-card:hover{transform:translateY(-3px)}.poster-card:hover .poster-image{box-shadow:0 0 0 2px #9660ff;filter:brightness(1.06)}
.poster-title{font-family:var(--sans);font-size:clamp(13px,1.04vw,17px);font-weight:650;text-transform:none;letter-spacing:-.012em;margin-top:6px}
.poster-year{font-family:var(--sans);font-size:12px;line-height:1.35;color:#a4a8b9}
.home-wrap .poster-year{display:none}
.no-poster{font-family:var(--sans);font-weight:650;color:#c9cadd}
.card,.catalog-tile{background:var(--surface);border:1px solid var(--line);border-radius:10px;box-shadow:0 3px 15px #0001}
.card h2,.card h3{font-family:var(--sans);font-weight:700;letter-spacing:-.025em}
.catalog-tile strong{font-family:var(--sans);font-weight:650;font-size:17px}
.catalog-tile:hover{background:#1b1b2c;border-color:#6749a8}
.alert{background:#242039;border-color:#59469a;color:#e6dcff}
.alert.error{background:#331e2a;border-color:#794657;color:#ffd5df}.alert.ok{background:#163329;border-color:#387a5f;color:#d5f5e7}
.chip{background:#1b192b;border-color:#39304f;color:#ded8ed;border-radius:5px}
label.field{color:#e8e9f3}
input:not([type=checkbox]):not([type=range]),select,textarea{background:#10121b;border:1px solid #373949;border-radius:7px;color:#f2f2f8}
.search input[type=search]{background:transparent;border:0;border-radius:0}
.check{color:#ced1df}
.footer{border-color:#262839;color:#9194a8}
.admin-heading h1{font-family:var(--sans);font-weight:720;letter-spacing:-.035em}
.admin-wrap{max-width:1510px}
.detail-wrap{max-width:1480px}.detail-wrap .hero{min-height:clamp(310px,29vw,490px)}







.episode.is-selected{background:#1e1931;border-radius:6px;padding-left:9px;padding-right:9px}
.episode.is-selected .btn{background:#7c3aed;border-color:#7c3aed;color:#fff}
.gc-embed-brand{position:absolute;top:clamp(12px,2.8vw,32px);left:clamp(14px,2.7vw,42px);display:flex;align-items:center;gap:9px;color:#fff;font-size:clamp(12px,1.3vw,22px);font-weight:750;letter-spacing:-.025em;text-transform:uppercase;opacity:1;pointer-events:none;text-shadow:0 2px 8px #0009;transition:opacity .22s ease}
.gc-embed-brand .brand-mark{width:clamp(21px,2.55vw,36px);height:clamp(21px,2.55vw,36px)}
.gc-embed-brand .brand-mark:after{background:#10111a}
.gc-controls-hidden .gc-embed-brand{opacity:0}
.gc-embed-ready.gc-loading video{filter:brightness(.48)}
.gc-embed-center{gap:14px;width:min(90%,460px)}
/* Premium player connection indicator: one continuous, animated accent ring. */
.gc-embed-spinner{--loader-size:clamp(104px,13vw,144px);width:var(--loader-size);aspect-ratio:1;background:radial-gradient(circle at 45% 35%,#171327e8,#0a0913e8 75%);box-shadow:0 6px 24px #0005,inset 0 0 22px #0b061960}
.gc-embed-spinner::before,.gc-embed-spinner::after{content:none}
.gc-embed-wheel-track{position:absolute;inset:0;display:block;width:100%;height:100%;overflow:visible;pointer-events:none}
.gc-embed-wheel-arc{transform-origin:center;transform-box:view-box;animation:gc-premium-ring 1.65s linear infinite;filter:drop-shadow(0 0 3px #a855f788)}
@keyframes gc-premium-ring{from{transform:rotate(-90deg)}to{transform:rotate(270deg)}}
.gc-embed-wheel-number{z-index:3;gap:5px;align-items:center;justify-content:center;line-height:1.15;max-width:88%}
.gc-embed-wheel-number strong{font-size:clamp(16px,calc(var(--loader-size)*.19),27px);font-weight:700;color:#fff;letter-spacing:.015em;font-variant-numeric:tabular-nums;white-space:nowrap}
.gc-embed-wheel-number small{color:#dcd7e7;font-size:clamp(8px,calc(var(--loader-size)*.075),11px);font-weight:400;letter-spacing:-.01em;text-transform:none;white-space:nowrap}
#gc-embed-spinner:not([hidden]) + #gc-embed-message{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap;margin:0;padding:0}
#gc-embed-center:has(#gc-embed-spinner:not([hidden])){top:50%;left:50%}
@media(prefers-reduced-motion:reduce){.gc-embed-wheel-arc{animation:none;transform:rotate(-90deg)}}
.gc-embed-message{font-size:clamp(12px,1.1vw,18px);color:#e4daf6}
.gc-embed-center button{background:#7c3aed;color:white;box-shadow:0 4px 30px #6d28d955}
.gc-embed-center button:hover{background:#9253fa}
.gc-embed-chrome{padding-bottom:max(16px,env(safe-area-inset-bottom));background:linear-gradient(transparent,#05040c99 36%,#05040cee)}
.gc-embed-progress,.gc-embed-volume{accent-color:#a855f7;background:transparent;border:0;box-shadow:none;padding:0}
.gc-embed-row button:focus-visible,.gc-embed-center button:focus-visible{outline-color:#b57aff}
.gc-embed-row button.gc-embed-play{min-width:48px;min-height:48px;border:1.5px solid #ad63ff;border-radius:50%;box-shadow:0 0 12px #7c3aed48}
.gc-embed-row button.gc-embed-track-button{border:1px solid #555367;border-radius:6px;padding:6px 12px;font-size:12px}
.gc-embed-row button:hover,.gc-embed-row button[aria-expanded=true]{background:#7c3aed2e}
.gc-embed-settings{background:#141521fa;border-color:#3b3451;border-radius:10px}
.gc-embed-settings select{background:#202131;border-color:#49465c}
@media(max-width:1320px) and (min-width:1101px){.top{gap:17px}.nav{gap:18px;padding-left:18px;font-size:14px}.brand{font-size:17px}.search{width:210px;flex:0 1 220px}.admin-link{padding-left:15px}}
@media(max-width:1100px){.top{min-height:0;gap:12px 18px;padding:12px var(--gutter)}.brand{flex:1;font-size:19px}.admin-link{order:2;padding:0;border-left:0}.nav{order:3;justify-content:flex-start;gap:24px;width:100%;padding:0;border:0;font-size:15px}.search{order:4;width:100%;flex:1 0 100%;max-width:none}.hero-home{height:390px}.hero-home .hero-body{max-width:85%}.hero h1{font-size:clamp(32px,5vw,54px)}.grid,.catalog-grid,.movie-shelf .grid,.series-shelf .grid{grid-template-columns:repeat(4,minmax(0,1fr))}.poster-title{font-size:15px}}
@media(max-width:560px){:root{--gutter:14px}.top{padding:10px var(--gutter);gap:4px 9px;position:relative}.brand{font-size:16px;gap:8px}.brand-mark{width:27px;height:27px}.nav{display:flex;overflow-x:auto;flex-wrap:nowrap;gap:21px;font-size:13px;padding:2px 0;scrollbar-width:none}.nav a{padding:8px 0 11px}.search{border-radius:8px}.search input[type=search]{font-size:13px;padding:9px 0}.admin-link{font-size:13px}.hero-home,.hero{height:430px;min-height:0;align-items:flex-end}.hero-home .hero-art,.hero .hero-art{object-position:65% center;max-width:none;width:100%}.hero-home:after,.hero:after{background:linear-gradient(0deg,#0b0c12 0%,#0b0c12ed 27%,#0b0c1270 61%,#0b0c1210 100%)}.hero .hero-body,.hero-home .hero-body{padding:24px var(--gutter) 62px;max-width:none;width:100%}.hero h1{font-size:33px;line-height:1.08}.hero .btn{min-height:43px;padding:10px 15px;font-size:14px}.hero-watch,.hero-info{min-width:0}.hero .btn-row{gap:10px}.hero p{font-size:14px;-webkit-line-clamp:3;margin-bottom:17px}.hero-pagination{bottom:15px;right:var(--gutter);gap:4px}.hero-pagination button{min-width:30px;min-height:28px}.grid,.catalog-grid,.movie-shelf .grid,.series-shelf .grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 12px}.shelf{margin-bottom:28px}.movie-shelf{margin-top:0}.section-title h2{font-size:23px}.poster-title{font-size:14px}.detail-wrap .hero{min-height:0;height:430px}.detail-wrap .hero-body{padding:20px 16px 24px}.detail-wrap .hero p{-webkit-line-clamp:4}.gc-embed-row button.gc-embed-play{min-height:35px;min-width:35px}.gc-embed-row button.gc-embed-track-button{padding:5px 7px;font-size:10px}}
@media(max-height:330px){.gc-embed-spinner{--loader-size:88px}.gc-embed-center{top:42%;gap:5px}.gc-embed-message{font-size:10px}.gc-embed-brand{top:7px!important;left:9px!important;font-size:10px!important}.gc-embed-brand .brand-mark{width:17px!important;height:17px!important}.gc-embed-chrome{padding-bottom:5px!important;padding-top:18px!important}.gc-embed-row button.gc-embed-play{min-width:29px;min-height:29px}.gc-embed-settings{bottom:56px;max-height:calc(100dvh - 65px);padding:9px;gap:8px}}
@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}}

/* Watch and standalone routes share playback chrome, with compact sizing in the Watch layout. */
.player video{display:block}
.player:fullscreen{width:100%;height:100%;aspect-ratio:auto;border:0;border-radius:0;background:#000}
.player:-webkit-full-screen{width:100%;height:100%;aspect-ratio:auto;border:0;border-radius:0;background:#000}
.player:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
body:not(.player-only) .watch-wrap .player{container-type:inline-size}
body:not(.player-only) .watch-wrap .player:not(:fullscreen) .gc-embed-spinner{--loader-size:clamp(88px,15cqw,144px)}
body:not(.player-only) .watch-wrap .player:not(:fullscreen) .gc-embed-settings{max-height:min(calc(100dvh - 100px),calc(56.25cqw - 65px));width:min(290px,calc(100cqw - 24px))}
@container(max-width:600px){
    .gc-embed-row{gap:2px}.gc-embed-row button{min-width:33px;min-height:34px;padding:4px 6px;font-size:12px}
    .gc-embed-row button.gc-embed-play{min-width:35px;min-height:35px}
    .gc-embed-row button.gc-embed-track-button{padding:5px 7px;font-size:10px}
    .gc-embed-volume{display:none}.gc-embed-time{font-size:11px}.gc-embed-chrome{padding:22px 8px 6px}
    .gc-embed-brand{top:8px;left:10px;font-size:11px}.gc-embed-brand .brand-mark{width:20px;height:20px}
    .gc-embed-center{top:44%;gap:5px}.gc-embed-message{font-size:11px}
    .gc-embed-settings{bottom:55px;right:8px;padding:10px;gap:7px}
}
@container(max-width:440px){
    .gc-embed-row{flex-wrap:wrap;gap:1px}
    .gc-embed-time{order:-1;flex-basis:100%;padding:0}
    .gc-embed-row button{min-width:28px;min-height:30px;padding:3px 4px}
    .gc-embed-row button.gc-embed-play{min-width:29px;min-height:29px}
    .gc-embed-settings{bottom:66px}
}

/* Related title cards on the regular Watch page. The full-screen routes are unchanged. */
.recommendations-panel{padding:20px;min-width:0;align-self:start}
.recommendations-heading{margin:0 0 15px}
.recommendations-heading h2{font-size:22px;line-height:1.15;margin:0;letter-spacing:-.035em}
.recommendations-list{display:grid;gap:9px;max-height:64vh;overflow:auto;padding:2px 5px 3px 2px;scrollbar-width:thin;scrollbar-color:#4b425f transparent}
.recommendation-card{position:relative;display:grid;grid-template-columns:minmax(92px,42%) minmax(0,1fr) 12px;align-items:center;gap:12px;padding:7px;border:1px solid #303044;background:#171925;border-radius:9px;transition:background .18s ease,border-color .18s ease}
.recommendation-card:hover,.recommendation-card:focus-visible{background:#242039;border-color:#9560ee}
.recommendation-art{width:100%;aspect-ratio:16/9;border-radius:6px;overflow:hidden;background:#222538;display:grid;place-items:center}
.recommendation-art img{width:100%;height:100%;object-fit:cover;display:block}
.recommendation-art.poster-fallback img{object-position:center 32%}
.recommendation-placeholder{font-size:20px;color:#a98bd7}
.recommendation-info{display:flex;flex-direction:column;min-width:0;gap:5px}
.recommendation-info strong{font-size:14px;line-height:1.27;font-weight:680;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:3;overflow:hidden;overflow-wrap:anywhere}
.recommendation-info span{font-size:11px;color:#a7a9bb;line-height:1.2}
.recommendation-arrow{font-size:21px;color:#a4a0b9;justify-self:center}
@media(max-width:1100px){.recommendations-list{grid-template-columns:repeat(2,minmax(0,1fr));max-height:none;overflow:visible;padding-right:2px}}
@media(max-width:610px){.recommendations-panel{padding:15px}.recommendations-list{grid-template-columns:1fr}.recommendation-card{grid-template-columns:minmax(96px,38%) minmax(0,1fr) 12px}.recommendations-heading h2{font-size:20px}}

/* Android phones and WebViews: stable viewport, touch-safe navigation and player chrome. */
html{width:100%;overflow-x:hidden;-webkit-text-size-adjust:100%;text-size-adjust:100%}
body{width:100%;overflow-x:hidden;overscroll-behavior-x:none}
@media(max-width:560px){
    .top{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:"brand admin" "nav nav" "search search";align-items:center;gap:5px 10px;padding-top:max(9px,env(safe-area-inset-top));padding-left:max(var(--gutter),env(safe-area-inset-left));padding-right:max(var(--gutter),env(safe-area-inset-right));position:sticky;top:0}
    .brand{grid-area:brand;min-width:0;max-width:100%}.brand>span:last-child{min-width:0;max-width:calc(100vw - 126px);overflow:hidden;text-overflow:ellipsis}
    .admin-link{grid-area:admin;justify-self:end}.top .spacer{display:none}
    .nav{grid-area:nav;width:100%;min-width:0;max-width:100%;overflow-x:auto;overflow-y:hidden;overscroll-behavior-x:contain;-webkit-overflow-scrolling:touch;scrollbar-width:none;justify-content:flex-start;flex-wrap:nowrap;padding-bottom:1px}
    .nav::-webkit-scrollbar{display:none}.nav a{flex:0 0 auto;min-height:42px;display:flex;align-items:center}
    .search{grid-area:search;width:100%;max-width:none;min-width:0;flex:none}.search input[type=search]{font-size:16px;min-height:42px}
    .wrap:not(.home-wrap){padding:24px var(--gutter) 44px}.card{max-width:100%;overflow-wrap:anywhere}
    .hero-home,.hero{height:clamp(370px,58svh,430px)}
    .btn,.hero .btn{min-height:44px}.pagination .btn{flex:1 1 120px}
    .player-toolbar{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));align-items:end}
    .player-toolbar .player-setting,.player-toolbar .btn{width:100%;min-width:0}.player-toolbar .check{grid-column:1/-1;margin-bottom:0;min-height:44px;align-items:center}
}
@media(max-width:380px){
    :root{--gutter:12px}.brand{font-size:14px}.brand-mark{width:25px;height:25px}.admin-link{font-size:12px}
    .nav{gap:17px}.hero-home,.hero{height:390px}.hero h1{font-size:29px}.hero .hero-body,.hero-home .hero-body{padding-left:12px;padding-right:12px}
}
.player-only{position:fixed;inset:0;width:100%;max-width:100%;height:100%;min-height:0;overflow:hidden;overscroll-behavior:none;background:#000}
@supports(height:100dvh){.player-only{height:100dvh}}
.player-only .wrap,.player-only .standalone-layout,.player-only .playback-area,.player-only .player{width:100%;height:100%;min-height:0;max-width:none}
.player-only .player video{position:absolute;inset:0;width:100%;height:100%;touch-action:manipulation}
.player-only .gc-embed-ui{padding-top:env(safe-area-inset-top);padding-left:env(safe-area-inset-left);padding-right:env(safe-area-inset-right)}
.player-only .gc-embed-chrome{padding-left:max(8px,env(safe-area-inset-left));padding-right:max(8px,env(safe-area-inset-right));padding-bottom:max(8px,env(safe-area-inset-bottom))}
@media(max-width:560px) and (orientation:portrait){
    .player-only .gc-embed-row{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:2px;width:100%}
    .player-only .gc-embed-time{grid-column:1/-1;grid-row:1;padding:0 2px 3px}
    .player-only .gc-embed-spacer,.player-only .gc-embed-volume{display:none}
    .player-only .gc-embed-row button{width:100%;min-width:0;min-height:42px;padding:5px 3px;font-size:11px;overflow:hidden;text-overflow:ellipsis}
    .player-only .gc-embed-row button.gc-embed-play{min-width:0;min-height:42px}
    .player-only .gc-embed-row button.gc-embed-track-button{padding:5px 2px;font-size:10px}
    .player-only .gc-embed-chrome{padding-top:30px}
    .player-only .gc-embed-settings{left:10px;right:10px;bottom:132px;width:auto;max-height:calc(100dvh - 154px);padding:13px}
}
@media(max-height:330px) and (orientation:landscape){
    .player-only .gc-embed-brand{top:max(5px,env(safe-area-inset-top));left:max(8px,env(safe-area-inset-left))}
    .player-only .gc-embed-chrome{padding-top:17px;padding-bottom:max(4px,env(safe-area-inset-bottom))}
    .player-only .gc-embed-row button{min-height:32px}.player-only .gc-embed-settings{bottom:51px;max-height:calc(100dvh - 60px)}
}

/* Center the paused/ready action label and keep its overlay at the video midpoint. */
#gc-embed-action{display:inline-flex;align-items:center;justify-content:center;align-self:center;box-sizing:border-box;text-align:center;line-height:1;padding:0 22px;min-height:48px;margin:0;white-space:nowrap}
#gc-embed-center:has(#gc-embed-spinner[hidden]):has(#gc-embed-message[hidden]){top:50%;left:50%;transform:translate(-50%,-50%)}
#gc-embed-play{display:inline-flex;align-items:center;justify-content:center;position:relative;box-sizing:border-box;flex-shrink:0;line-height:1;padding:0;aspect-ratio:1;width:auto;justify-self:center;color:#fff}
#gc-embed-play svg{display:block;width:50%;height:50%;max-width:26px;max-height:26px;flex:none;position:absolute;inset:0;margin:auto;pointer-events:none}
#gc-embed-play[aria-label="Play"] .gc-pause-icon,#gc-embed-play[aria-label="Pause"] .gc-play-icon{display:none}

/* Standalone customer frontend facelift. Admin and embedded playback are excluded. */
.gc-front{--bg:#09080e;--surface:#15101e;--surface2:#21172e;--line:#352641;--accent:#b88aff;--gutter:clamp(16px,2.8vw,48px);background:var(--bg)!important}
.gc-front .top{background:#0d0b15;border-bottom:1px solid #32233e;gap:18px;padding:12px var(--gutter)}
.gc-front .nav{border:0;padding-left:0;gap:8px;min-width:0;overflow-x:auto;scrollbar-width:thin;flex-wrap:nowrap}
.gc-front .nav a{padding:10px 13px;border-radius:7px;white-space:nowrap;font-size:14px}.gc-front .nav a.active{background:#34204f;color:white}.gc-front .nav a:after{display:none}
.gc-front .search{background:#21182e;border-color:#3e2c53;border-radius:8px}.gc-front .admin-link{border-color:#352641;color:#b8a8cc}
.gc-front .hero-home{height:clamp(340px,34vw,560px);min-height:0;background:#17102d}.gc-front .hero-home:after{background:linear-gradient(90deg,#09080ef5 0%,#17102dbb 38%,transparent 85%),linear-gradient(0deg,#09080e 0%,transparent 52%)}
.gc-front .hero .hero-body{padding:32px var(--gutter) 50px;max-width:68%}.gc-front .hero h1{font-size:clamp(32px,4.3vw,72px);letter-spacing:-.035em}.gc-front .hero p{color:#d1c5df;max-width:570px}.gc-front .hero-watch{background:#8a4bdd;box-shadow:0 0 22px #8a4bdd44}.gc-front .hero .secondary{background:#ffffff16;border:1px solid #ffffff26}
.gc-front .featured-label{display:block;color:#d3b4ff;font-size:11px;font-weight:750;letter-spacing:2px;margin-bottom:12px}
.gc-front .hero-pagination{bottom:16px;right:var(--gutter);align-items:center}.gc-front .hero-pagination button{display:grid;place-items:center;width:36px;height:36px;padding:0;line-height:1}.gc-front .hero-pagination .hero-dot{width:22px}
.gc-front .shelf{margin:0 0 30px;padding:0 var(--gutter)}.gc-front .section-title h2{font-size:clamp(19px,1.7vw,29px)}
.gc-front .home-wrap .shelf .grid{display:grid;grid-auto-flow:column;grid-template-columns:none;grid-auto-columns:clamp(112px,13vw,205px);gap:14px;overflow-x:auto;padding:5px 3px 14px;scroll-snap-type:x proximity;scrollbar-width:thin;scrollbar-color:#4d3566 transparent}
.gc-front .home-wrap .poster-card{scroll-snap-align:start}.gc-front .poster-image{border-radius:9px;border:1px solid #ffffff12;box-shadow:0 5px 14px #0005}.gc-front .poster-title{font-size:14px;color:#e7e1ef}.gc-front .home-wrap .poster-year{display:block;color:#91889f;font-size:12px}.gc-front .poster-card:hover .poster-image{box-shadow:0 0 0 2px #b280ff}
.gc-front .watch-wrap .player{border:1px solid #3c2a4e;border-radius:10px;overflow:hidden}.gc-front .recommendations-panel,.gc-front .watch-wrap .card{background:#15101e;border-color:#352641}.gc-front .recommendation-card{background:#191222;border-color:#3c294f}.gc-front .gc-embed-chrome{background:linear-gradient(transparent,#14101dcc 40%,#09080ef5)}
@media(max-width:1100px){.gc-front .top{gap:8px 12px}.gc-front .nav{width:100%;justify-content:flex-start}.gc-front .hero .hero-body{max-width:85%}}
@media(max-width:560px){.gc-front .top{padding:10px var(--gutter)}.gc-front .nav a{font-size:13px;padding:9px 11px}.gc-front .hero-home{height:420px}.gc-front .hero-home:after{background:linear-gradient(0deg,#09080e 0%,#09080edb 35%,transparent 90%)}.gc-front .hero .hero-body{max-width:100%;width:100%;padding:24px var(--gutter) 55px}.gc-front .hero h1{font-size:32px}.gc-front .hero .btn-row{gap:8px}.gc-front .hero .btn{min-width:0;padding:10px 13px;font-size:14px}.gc-front .home-wrap .shelf .grid{grid-auto-columns:125px;gap:10px}.gc-front .hero-pagination{bottom:8px}}


/* Standalone admin reconstruction; customer and playback styles are unchanged. */
.gc-admin{background:#09080e}.gc-admin .admin-wrap{max-width:1550px;padding-top:24px}.gc-admin-shell{display:grid;grid-template-columns:220px minmax(0,1fr);gap:24px;align-items:start}.gc-admin-side{position:sticky;top:90px;background:#15101e;border:1px solid #352641;border-radius:12px;padding:14px;display:flex;flex-direction:column;gap:6px}.gc-admin-kicker{font-size:11px;letter-spacing:1.5px;color:#b88aff;padding:10px}.gc-admin-side a{display:block;padding:12px;border-radius:7px;color:#d6c9e8;text-decoration:none}.gc-admin-side a:hover,.gc-admin-side a:focus-visible{background:#34204f;color:white}.gc-admin-content{min-width:0}.gc-admin-section{scroll-margin-top:110px;margin-bottom:24px}.gc-admin .card{background:#15101e;border:1px solid #352641;border-radius:12px;padding:22px;box-shadow:none;min-width:0}.gc-admin .card h2{font-size:20px;margin-bottom:16px}.gc-admin-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:20px 0}.gc-admin-stats span{display:block;color:#b6a7c9;font-size:13px}.gc-admin-stats strong{display:block;font-size:clamp(19px,2.5vw,30px);color:#d9baff;margin-top:10px;overflow-wrap:anywhere}.gc-admin-addon-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px;align-items:start}.gc-admin .addon-row{overflow-wrap:anywhere}.gc-admin #admin-diagnostics .card{max-height:520px;overflow:auto}.gc-admin .btn{border-radius:7px}.gc-admin .form-grid{gap:16px}.gc-admin .admin-heading{margin-bottom:8px}.gc-admin .admin-heading h1{font-size:30px}.gc-admin .top{background:#100d18;border-bottom:1px solid #352641}.gc-admin .narrow{margin:40px auto}.gc-admin input:not([type=checkbox]):not([type=range]),.gc-admin textarea,.gc-admin select{background:#100c18;border-color:#49345e}.gc-admin .search input[type=search]{background:transparent;border:0}
@media(max-width:1000px){.gc-admin-shell{grid-template-columns:1fr}.gc-admin-side{position:static;flex-direction:row;overflow:auto;align-items:center}.gc-admin-side a{white-space:nowrap}.gc-admin-kicker{display:none}.gc-admin-addon-grid{grid-template-columns:1fr}}@media(max-width:560px){.gc-admin-stats{grid-template-columns:1fr}.gc-admin .card{padding:16px}.gc-admin .admin-heading h1{font-size:23px}.gc-admin-shell{gap:12px}.gc-admin-section{scroll-margin-top:20px}}
/* Cinematic controls scale with the video, including the inline watch page. */
#gc-embed-ui{container-type:size;font-family:Inter,"Segoe UI",Arial,sans-serif;color:white;--edge:3.2%;--ink:#b45bff}
#gc-embed-ui:before{content:"";position:absolute;inset:0;background:linear-gradient(#01060db5,transparent 24%,transparent 51%,#01060d59 68%,#010409eb 100%);transition:opacity .25s}
#gc-embed-ui svg{display:block;pointer-events:none;width:100%;height:100%}
#gc-embed-ui .gc-embed-brand{left:max(var(--edge),env(safe-area-inset-left));right:max(var(--edge),env(safe-area-inset-right));top:max(3.5%,env(safe-area-inset-top));font:700 clamp(12px,1.36cqw,25px)/1.2 "Segoe UI",Arial,sans-serif;gap:1cqw;text-shadow:0 2px 7px #0008}
.gc-return{display:grid;place-items:center;color:white;pointer-events:auto;background:#ffffff13;border:1px solid #ffffff18;border-radius:50%;box-shadow:0 2px 10px #0005;margin:0 .15cqw 0 0;padding:0;width:clamp(28px,2.65cqw,50px);height:clamp(28px,2.65cqw,50px);flex:none;transition:background .16s}.gc-return:hover{background:#ffffff30}#gc-embed-ui .gc-return svg{width:53%;height:53%}
.gc-logo{color:#ab54f5;width:clamp(24px,2.7cqw,48px);aspect-ratio:1;flex:none;filter:drop-shadow(0 0 8px #a855f760)}
.gc-word,.gc-title{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.gc-word{display:flex;flex-direction:column;justify-content:center;min-width:0;line-height:1.05}
#gc-embed-ui .gc-premium-lockup{width:clamp(166px,26cqw,372px);height:auto;max-width:calc(100% - 84px);flex:0 1 auto;min-width:0;filter:drop-shadow(0 2px 4px #000a)}
@container(max-width:430px){#gc-embed-ui .gc-premium-lockup{width:clamp(146px,46cqw,194px);max-width:calc(100% - 88px)}}
@media(max-height:330px){#gc-embed-ui .gc-premium-lockup{width:clamp(156px,23cqw,246px);max-height:46px}}
#gc-embed-clock{margin-left:auto;font-weight:400;white-space:nowrap;letter-spacing:0}
#gc-transport{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);display:flex;align-items:center;gap:clamp(14px,4.2cqw,90px);transition:opacity .24s}
#gc-transport button,#gc-embed-ui .gc-embed-row button{display:grid;place-items:center;pointer-events:auto;background:none;color:white;margin:0;padding:0;border:0;min-width:0;min-height:0;box-shadow:none;aspect-ratio:1;border-radius:50%;transition:background .16s,transform .16s}
#gc-transport button{width:clamp(38px,5cqw,108px);padding:.4cqw;filter:drop-shadow(0 2px 5px #0008)}
#gc-transport #gc-embed-play{width:clamp(54px,8.6cqw,171px);border:1.5px solid #ffffffd9;background:linear-gradient(150deg,#ffffff24,#07101b61),#070b1460;backdrop-filter:blur(13px);box-shadow:inset 0 0 14px #fff1,0 5px 24px #0003;filter:none}
#gc-transport #gc-embed-play svg{width:39%;height:39%;max-width:none;max-height:none}
#gc-transport #gc-embed-play[aria-label="Play"] .gc-pause-icon,#gc-transport #gc-embed-play[aria-label="Pause"] .gc-play-icon,#gc-embed-ui #gc-embed-mute[aria-label="Mute"] .silent,#gc-embed-ui #gc-embed-mute[aria-label="Unmute"] .sound{display:none}
#gc-embed-ui :is(button,a,input):focus-visible{outline:2px solid #cb91ff;outline-offset:2px}
#gc-transport button:hover,#gc-transport #gc-embed-play:hover,#gc-embed-ui .gc-embed-row button:is(:hover,[aria-expanded=true]){background:#ffffff24;transform:scale(1.06)}
.gc-now{position:absolute;left:max(var(--edge),env(safe-area-inset-left));right:var(--edge);bottom:max(19%,94px);text-shadow:0 2px 9px #000a;transition:opacity .24s}
.gc-kicker{text-transform:uppercase;font-size:clamp(10px,1.05cqw,21px);font-weight:650;color:#d4adff;letter-spacing:.33em}
.gc-title{font-size:clamp(19px,2.65cqw,56px);font-weight:550;letter-spacing:-.024em;line-height:1.18;margin:.55cqw 0}
.gc-facts{display:flex;align-items:center;gap:.92em;font-size:clamp(11px,1.29cqw,26px)}
.gc-facts span+span:before{content:"•";margin-right:.92em}
.gc-facts b{font-size:.78em;border:1px solid #fffc;border-radius:.34em;padding:.16em .46em;font-weight:600}
#gc-embed-chrome{background:none;padding:0 max(var(--edge),env(safe-area-inset-right)) max(2.4cqh,env(safe-area-inset-bottom)) max(var(--edge),env(safe-area-inset-left))}
#gc-embed-ui .gc-embed-row{display:flex;flex-wrap:nowrap;gap:clamp(0px,2.35cqw,64px);margin:0 -0.56cqw}
#gc-embed-ui .gc-embed-row button{width:clamp(33px,3.22cqw,68px);flex:none;padding:0}
#gc-embed-ui .gc-embed-row button svg{width:66%;height:66%}
#gc-embed-ui .gc-embed-time{order:0;flex:none;font-weight:500;color:#fafafa;font-size:clamp(11px,1.32cqw,27px);padding:0}
#gc-embed-ui .gc-embed-spacer{display:block;flex:1}
#gc-embed-ui input[type=range]{--fill:0%;--buffer:0%;--thumb:clamp(11px,1.3cqw,22px);--bar:linear-gradient(90deg,var(--ink) var(--fill),#ffffffbf var(--fill) var(--buffer),#fff4 var(--buffer));appearance:none;-webkit-appearance:none;cursor:pointer;border:none;border-radius:0;box-shadow:none;height:clamp(24px,2.65cqw,54px);background:transparent;padding:0;margin:0;min-width:0}
#gc-embed-ui #gc-embed-progress{margin:0 0 .35cqw}
#gc-embed-ui #gc-embed-volume{display:block;width:9.2cqw;--thumb:clamp(9px,1cqw,17px);margin-left:-1.3cqw}
#gc-embed-ui input[type=range]::-webkit-slider-runnable-track{background:var(--bar);height:clamp(3px,.34cqw,7px);border-radius:10px}
#gc-embed-ui input[type=range]::-webkit-slider-thumb{appearance:none;background:white;border-radius:50%;width:var(--thumb);height:var(--thumb);margin-top:calc((clamp(3px,.34cqw,7px) - var(--thumb))/2);box-shadow:0 1px 5px #0005}
#gc-embed-ui input[type=range]::-moz-range-track{background:var(--bar);height:clamp(3px,.34cqw,7px);border-radius:10px}
#gc-embed-ui input[type=range]::-moz-range-thumb{background:white;border:0;border-radius:50%;width:var(--thumb);height:var(--thumb)}
#gc-embed-settings{left:auto;right:var(--edge);bottom:clamp(48px,7cqw,136px);width:min(340px,94cqw);max-height:calc(96cqh - clamp(48px,7cqw,136px));border:1px solid #fff3;background:#090e19eb;backdrop-filter:blur(22px);border-radius:16px;z-index:5}
#gc-embed-settings button:hover{background:#ffffff1f}
#gc-embed-external-row{min-width:0}
.gc-controls-hidden #gc-embed-ui :is(.gc-now,#gc-transport),.gc-controls-hidden #gc-embed-ui:before,#gc-embed-ui.gc-menu :is(.gc-now,#gc-transport),#gc-embed-ui.gc-busy .gc-now{opacity:0}
.gc-controls-hidden #gc-embed-ui :is(.gc-return,button,input),#gc-embed-ui.gc-menu #gc-transport button{pointer-events:none}
#gc-embed-ui.gc-menu #gc-transport{visibility:hidden}
@container (max-width:850px){
 #gc-embed-ui .gc-embed-row{gap:1.1cqw}
 #gc-embed-ui #gc-embed-volume{margin-left:0}
}
@container (max-width:600px){
 #gc-embed-ui .gc-embed-row{gap:0;justify-content:space-between}
 #gc-embed-ui #gc-embed-volume,#gc-embed-ui .gc-embed-spacer{display:none}
 #gc-embed-ui .gc-embed-time{position:absolute;right:var(--edge);bottom:calc(100% + 3px)}
 #gc-embed-ui .gc-embed-row button{width:min(10cqw,40px)}
 .gc-now{bottom:max(20%,93px)}
}
@container (max-height:370px){
 .gc-kicker{display:none}.gc-now{bottom:76px}
 #gc-embed-chrome{padding-bottom:3px}
 #gc-embed-ui .gc-embed-brand{top:2%}
 #gc-embed-settings{gap:6px;padding:9px}
}
@container (max-height:310px){
 .gc-facts{display:none}.gc-title{font-size:15px;margin:0}.gc-now{bottom:67px;right:36%}
 #gc-embed-center{gap:2px;top:43%}
 #gc-embed-center .gc-embed-spinner{--loader-size:88px}
}
@container (max-height:235px){.gc-now{display:none}#gc-embed-center .gc-embed-message{font-size:10px}}
@media(prefers-reduced-motion:reduce){#gc-embed-ui *{transition:none!important}}
body.player-only main.wrap.watch-wrap{padding:0;margin:0}
#gc-embed-ui .gc-embed-row{width:auto}
@container (max-height:260px){
 #gc-embed-ui .gc-embed-row button{width:min(10cqw,33px)}
 #gc-embed-ui input[type=range]{height:18px}
 #gc-embed-ui #gc-embed-progress{margin:0}
 #gc-embed-ui .gc-embed-time{bottom:calc(100% + 1px)}
 #gc-transport #gc-embed-play{width:clamp(40px,23cqh,54px)}
}
@container (max-height:190px){
 #gc-embed-ui .gc-embed-row button{width:min(10cqw,28px)}
 #gc-embed-ui .gc-embed-time{display:none}
}

.gc-summary{display:none}
.gc-shell{--gutter:clamp(18px,3.3vw,84px);--navh:clamp(70px,5vw,94px);background:#07080c;color:#fff;font-family:"Segoe UI",Arial,sans-serif}
.gc-shell .top{position:sticky;top:0;display:flex;align-items:center;flex-wrap:nowrap;height:var(--navh);gap:2.7vw;z-index:30;padding:0 var(--gutter);background:linear-gradient(#05070cdb,transparent);border:none;transition:background .25s}
.gc-shell .top.scrolled{background:#08090fef;backdrop-filter:blur(18px)}
.gc-shell .brand{font:800 clamp(16px,1.52vw,30px)/1 "Segoe UI",Arial,sans-serif;letter-spacing:-.025em;gap:.7em;white-space:nowrap}
.gc-shell .brand-mark{width:1.37em;height:1.37em}
.gc-shell .nav{flex:0 1 auto;width:auto;gap:2.4vw;scrollbar-width:none}
.gc-shell .nav a{font-size:clamp(14px,1.2vw,21px);padding:12px 0;border-radius:0;color:#e5e5ed}
.gc-shell .nav a.active{background:none}
.gc-shell .nav a:after{display:block;bottom:1px}
.gc-shell .nav a:is(.active,:hover):after{background:#b973ff}
.gc-shell .top details{position:relative;flex:none}
.gc-shell .top summary{display:flex;align-items:center;gap:10px;list-style:none;font-size:clamp(15px,1.17vw,21px);cursor:pointer}
.gc-shell .top summary::-webkit-details-marker{display:none}
.gc-profile summary span{display:grid;place-items:center;background:linear-gradient(140deg,#7233bf,#ba90ef);box-shadow:inset 0 0 0 1px #ffffff40;width:2.15em;height:2.15em;font-weight:650;border-radius:50%}
.gc-profile div,.gc-shell .gc-find .search{position:absolute;top:calc(100% + 14px);right:0;background:#141420fa;border:1px solid #ffffff2e;border-radius:12px;box-shadow:0 12px 30px #0006}
.gc-shell .gc-find .search{width:min(355px,70vw);display:flex}
.gc-profile div{display:grid;width:180px;padding:6px}
.gc-profile a{padding:12px;border-radius:7px}
.gc-profile a:hover,.gc-profile a:focus-visible{background:#ffffff17}
.gc-shell .home-wrap{margin:0;padding:0;max-width:none;width:100%}
.gc-shell #gc-home-hero:first-child{margin-top:calc(-1 * var(--navh))}
.gc-shell #gc-home-hero{margin-bottom:0}
.gc-shell .hero-home{height:clamp(475px,33vw,735px);border:none;display:flex;align-items:center;padding:0;margin:0;background:#07080c}
.gc-shell .hero-home .hero-art{object-position:58% 38%;height:100%;width:100%}
.gc-shell .hero-home:after{background:linear-gradient(90deg,#07080cf7 0%,#07080cbb 23%,#07080c40 51%,transparent 79%),linear-gradient(0deg,#07080c 0%,#07080c66 14%,transparent 45%)}
.gc-shell .hero-home .hero-body{padding:var(--navh) var(--gutter) 3.3vw;width:62%;max-width:none;min-width:0}
.gc-shell .featured-label{display:flex;align-items:center;gap:14px;color:#cc95ff;font-size:clamp(11px,.94vw,18px);letter-spacing:.25em;font-weight:600}
.gc-shell .featured-label:before{content:"";width:2em;height:2px;background:#bc70ff}
.gc-home .hero h1{font:750 clamp(38px,3.72vw,76px)/1.02 "Segoe UI",Arial,sans-serif;letter-spacing:-.035em;overflow-wrap:anywhere;text-wrap:balance}
.gc-home .hero h1.gc-wordmark{display:block;width:min(37vw,600px);height:clamp(78px,7vw,142px)}
.gc-wordmark img{display:block;width:100%;height:100%;object-fit:contain;object-position:left center;filter:drop-shadow(0 2px 6px #0008)}
.gc-home .hero p{color:#eeeef4;max-width:32em;line-height:1.42;font-size:clamp(15px,1.17vw,23px);display:-webkit-box;-webkit-box-orient:vertical;overflow:hidden}
.gc-home .hero .btn-row{display:flex;align-items:center;gap:1.3vw;flex-wrap:nowrap}
.gc-home .hero .btn{min-height:clamp(44px,3.15vw,65px);font-size:clamp(15px,1.2vw,22px);padding:0 1.7em;white-space:nowrap}
.gc-home .hero-watch{background:linear-gradient(110deg,#8636ff,#a044fd);min-width:0;border:none}
.gc-home .hero .secondary{border-color:#ffffff55;backdrop-filter:blur(12px);background:#ffffff17}
.gc-home .hero .hero-info{display:grid;place-items:center;min-width:0;padding:0;min-height:0;width:1.7em;height:1.7em;background:transparent;border:2px solid white;border-radius:50%;font:600 clamp(20px,1.4vw,28px)/1 Georgia,serif}
.gc-home .hero .btn:hover{filter:brightness(1.2);box-shadow:0 0 0 2px #fff9}
.gc-shell .hero-pagination{bottom:15%;font-variant-numeric:tabular-nums;gap:8px;font-size:clamp(14px,1.17vw,22px)}
.gc-shell .hero-pagination button{font:300 32px/1 Arial;padding-bottom:4px}
.gc-shell .shelf{margin:0 0 clamp(22px,2.1vw,50px)}
.gc-shell .shelf .section-title{margin:0 0 12px;display:flex;align-items:center;justify-content:space-between}
.gc-shell .section-title h2{font:650 clamp(20px,1.8vw,36px)/1.25 "Segoe UI",Arial,sans-serif;letter-spacing:-.025em}
.gc-shell .view-all{background:transparent;border:0;min-height:0;padding:5px 0;color:#c98bff;font:500 clamp(14px,1vw,19px)/1.2 "Segoe UI",Arial,sans-serif;white-space:nowrap}
.gc-shell .home-wrap .shelf .grid{gap:1vw;grid-auto-columns:calc((100% - 6vw)/7);scroll-snap-type:x proximity;padding:2px 0 6px;scrollbar-width:thin;scrollbar-color:#ffffff18 transparent}
.gc-shell .grid>*{scroll-snap-align:start;min-width:0}
.gc-shell .poster-image,.gc-still{position:relative;border-radius:10px;overflow:hidden;background:linear-gradient(145deg,#282339,#11121c)}
.gc-shell .poster-image img,.gc-still img{display:block;width:100%;height:100%;object-fit:cover;transition:transform .32s}
.gc-shell .poster-card:is(:hover,:focus-visible) img,.gc-continue:is(:hover,:focus-visible) img{transform:scale(1.055)}
.gc-shell .gc-summary{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:5;overflow:hidden;position:absolute;inset:auto 0 0;padding:12px;background:#090914e8;line-height:1.4;font-size:14px;opacity:0;transition:opacity .2s;pointer-events:none}
.gc-shell .poster-card:is(:hover,:focus-visible) .gc-summary{opacity:1}
#gc-resume .grid{grid-auto-columns:calc((100% - 3vw)/4)}
#gc-resume .expanded{grid-auto-flow:row;grid-template-columns:repeat(4,minmax(0,1fr))}
.gc-item{position:relative}
.gc-continue{display:block}
.gc-still{aspect-ratio:1.97}
.gc-still:after{content:"";position:absolute;inset:0;background:linear-gradient(transparent 54%,#030409b0)}
.gc-go,.gc-remove{position:absolute;display:grid;place-items:center;width:clamp(28px,2.25vw,46px);aspect-ratio:1;border-radius:50%;border:1px solid #fff9;background:#08081088;color:white;z-index:2}
.gc-go{left:3%;bottom:11%;padding-left:3px;font-size:clamp(11px,.95vw,18px)}
.gc-remove{right:8px;top:8px;appearance:none;padding:0;line-height:0;opacity:0;transition:opacity .15s}
.gc-remove::before,.gc-remove::after{content:"";position:absolute;left:50%;top:50%;width:52%;height:2px;border-radius:2px;background:currentColor;transform:translate(-50%,-50%) rotate(45deg);pointer-events:none}
.gc-remove::after{transform:translate(-50%,-50%) rotate(-45deg)}
.gc-item:is(:hover,:focus-within) .gc-remove{opacity:1}
.gc-still progress{position:absolute;bottom:4%;left:3%;width:94%;height:4px;border:0;border-radius:8px;overflow:hidden;appearance:none;background:#ffffff50;z-index:2}
.gc-still progress::-webkit-progress-bar{background:transparent}
.gc-still progress::-webkit-progress-value{background:#b85bff}
.gc-still progress::-moz-progress-bar{background:#b85bff}
.gc-continue strong,.gc-continue small{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;line-height:1.25}
.gc-continue strong{font-size:clamp(16px,1.27vw,26px);margin:8px 0 3px}
.gc-continue small{font-size:clamp(13px,1.05vw,20px);color:#b9bac4}
.gc-shell [hidden]{display:none!important}
.gc-fetch:empty{height:1px}
@media(hover:none){.gc-remove{opacity:1}}
@media(max-width:1100px){
.gc-shell{--navh:98px}.gc-shell .top{display:grid;grid-template-columns:1fr auto auto;grid-template-rows:52px 40px;gap:0 20px}
.gc-shell .spacer{display:none}.gc-shell .nav{grid-row:2;grid-column:1/-1;width:100%;gap:24px}
.gc-shell .hero-home .hero-body{width:80%}
.gc-shell .home-wrap .shelf .grid{grid-auto-columns:19%}
#gc-resume .grid{grid-auto-columns:32%}
#gc-resume .expanded{grid-template-columns:repeat(3,minmax(0,1fr))}
.gc-shell .gc-find,.gc-shell .gc-profile{z-index:2}
}
@media(max-width:720px){
.gc-shell .hero-home{height:535px;align-items:flex-end}
.gc-shell .hero-home:after{background:linear-gradient(0deg,#07080c 0%,#07080cde 29%,#07080c33 70%,#08091180)}
.gc-shell .hero-home .hero-body{width:100%;max-width:none;padding:0 var(--gutter) 55px}
.gc-home .hero h1{font-size:clamp(28px,7.2vw,42px)}
.gc-home .hero h1.gc-wordmark{width:65vw;height:74px}
.gc-home .hero .btn{display:inline-flex;font-size:14px;min-height:42px;padding:0 16px}
.gc-home .hero .hero-info{display:grid;font-size:19px;padding:0;min-height:0}
.gc-home .hero .btn-row{gap:12px}
.gc-home .hero p{font-size:14px;margin-bottom:16px}
.gc-shell .hero-pagination{bottom:10px;right:var(--gutter)}
.gc-shell .hero-home .hero-art{object-position:63% 30%}
.gc-shell .home-wrap .shelf .grid{grid-auto-columns:29%;gap:10px}
#gc-resume .grid{grid-auto-columns:61%}
#gc-resume .expanded{grid-template-columns:repeat(2,minmax(0,1fr))}
.gc-shell .gc-find summary span+span{display:none}
.gc-shell .gc-find .search{position:fixed;top:54px;right:var(--gutter);width:calc(100vw - 2 * var(--gutter))}
.gc-shell .brand{font-size:clamp(13px,3.8vw,18px);min-width:0}
.gc-shell .brand span:last-child{overflow:hidden;text-overflow:ellipsis}
.gc-shell .top{column-gap:12px}.gc-shell .nav a{font-size:13px}
.gc-shell .title-meta{flex-wrap:wrap;gap:6px;font-size:13px}
}
@media(prefers-reduced-motion:reduce){.gc-shell *{transition:none!important}}
.gc-home .hero-watch span,.gc-go{font-size:0}
.gc-home .hero-watch span:before,.gc-go:before{content:"";display:block;width:15px;height:17px;background:currentColor;clip-path:polygon(4% 0,100% 50%,4% 100%)}
.gc-go:before{width:40%;height:47%}
.gc-home .hero-watch span{display:grid;place-items:center}
.gc-shell .gc-continue small{overflow:hidden;text-overflow:ellipsis}
.gc-shell .hero-home h1.gc-wordmark{margin:0 0 14px}
.gc-shell .gc-still .gc-go{font-size:0}
@media(max-width:360px){.gc-home .hero .btn:not(.hero-info){padding:0 10px}.gc-home .hero .btn-row{gap:9px}}
.gc-shell .gc-go{display:flex;align-items:center;justify-content:center;padding:0}.gc-shell .gc-go:before{width:38%;height:43%;margin-left:9%}

/* Shared catalog, detail, library, playback and control center surfaces. */
.gc-shell{--sans:"Segoe UI",Arial,sans-serif;--accent:#bd83ff;--accent2:#8b3df0;--line:#ffffff1c;--muted:#b7b5c5}
.gc-shell:not(.gc-home){background:radial-gradient(ellipse 72% 370px at 22% 0,#25163788,transparent),#07080c;min-height:100dvh}
.gc-shell .top{border-bottom:1px solid transparent}
.gc-shell .top.scrolled{border-bottom-color:#ffffff12}
.gc-shell .top .brand{min-width:0;flex:0 0 auto;max-width:34vw}
.gc-shell .brand span:last-child{overflow:hidden;text-overflow:ellipsis}
.gc-shell .top .nav{min-width:0;flex-wrap:nowrap;justify-content:flex-start;overflow-x:auto;border:0;padding:0}
.gc-shell .top .nav a{white-space:nowrap;flex:none}
.gc-admin .gc-profile summary span{outline:2px solid #dabbff;outline-offset:3px}
.gc-shell .gc-find .search input{border:none;background:none;color:white}
.gc-shell .top .search-icon{background:none}
.gc-shell .wrap:not(.home-wrap){padding:clamp(18px,2.2vw,46px) var(--gutter) 64px;width:100%;max-width:1900px;margin:auto}
.gc-shell .wrap :is(h1,h2,h3){font-family:var(--sans);letter-spacing:-.025em;overflow-wrap:anywhere}
.gc-shell .catalog-title,.gc-inner .watch-wrap .section-title{margin:6px 0 26px;gap:14px;align-items:center}
.gc-shell .catalog-title h1,.gc-admin .admin-heading h1,.gc-inner #gc-watch-title{font-size:clamp(26px,2.55vw,52px);font-weight:680;color:white;margin:0;line-height:1.14}
.gc-shell .catalog-title h1:before,.gc-inner #gc-watch-title:before{content:"";display:block;height:3px;width:45px;margin-bottom:14px;background:linear-gradient(90deg,#8e3afd,#d69fff);border-radius:4px}
.gc-shell .wrap:not(.home-wrap) :is(.card,.catalog-filter,.catalog-group){border:1px solid var(--line);background:linear-gradient(128deg,#171621,#101018);border-radius:16px;box-shadow:0 8px 28px #0002}
.gc-inner .catalog-group,.gc-inner .catalog-filter{padding:clamp(15px,1.6vw,28px);margin-bottom:22px}
.gc-inner .catalog-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(165px,100%),1fr));gap:26px 16px}
.gc-inner .poster-card{min-width:0}.gc-inner .poster-title{font-size:clamp(15px,1.08vw,21px);font-weight:600;color:white}
.gc-inner .poster-year,.gc-shell .muted,.gc-shell .help{color:#b9b6c7}
.gc-shell .wrap:not(.home-wrap) .btn{background:linear-gradient(115deg,#8033ea,#9b44fa);border:1px solid #b376ff66;border-radius:9px;color:white;min-height:42px;transition:filter .18s,border-color .18s;white-space:normal;text-align:center}
.gc-shell .wrap:not(.home-wrap) .btn.secondary{border-color:#ffffff30;background:#ffffff0e}
.gc-shell .wrap:not(.home-wrap) .btn.danger{background:#4e202f;border-color:#ff779055;color:#ffd9e3}
.gc-shell .wrap:not(.home-wrap) .btn:hover{filter:brightness(1.17);border-color:#c69aff}
.gc-shell .wrap .btn-row{flex-wrap:wrap}
.gc-inner .wrap.detail-wrap{max-width:none;padding-top:0}
.gc-inner .detail-wrap .gc-feature{height:auto;margin:0 calc(-1 * var(--gutter)) 28px;border:0;border-radius:0;min-height:clamp(410px,34vw,690px);background:#07080c}
.gc-inner .detail-wrap .gc-feature:first-child{margin-top:calc(-1 * var(--navh))}
.gc-inner .gc-feature .hero-art{width:100%;height:100%;object-position:center 36%}
.gc-inner .detail-wrap .gc-feature:after{background:linear-gradient(90deg,#07080cf5,#07080cc9 34%,transparent 87%),linear-gradient(0deg,#07080c,transparent 46%)}
.gc-inner .gc-feature .hero-body{padding:calc(var(--navh) + 32px) var(--gutter) 35px;max-width:min(850px,72%);width:100%}
.gc-inner .gc-feature h1{font-size:clamp(34px,4vw,74px);line-height:1.02}
.gc-inner .gc-feature p{font-size:clamp(15px,1.14vw,20px);color:#e1dfeb;line-height:1.55}
.gc-label,.gc-admin .gc-admin-kicker{display:flex;align-items:center;gap:10px;text-transform:uppercase;color:#cea1ff;font-size:11px;font-weight:700;letter-spacing:.19em;margin-bottom:12px}
.gc-label:before,.gc-admin-kicker:before{content:"";width:22px;height:2px;background:#bb72ff}
.gc-triangle{width:13px;height:15px;background:white;clip-path:polygon(0 0,100% 50%,0 100%)}
.gc-inner .episode{border-color:#ffffff14;border-radius:10px;transition:background .15s}
.gc-inner .episode:hover,.gc-inner .episode.is-selected{background:#a678ff10}
.gc-inner .watch-wrap .player{border-radius:15px;border:1px solid #ffffff1a}
.gc-inner .recommendation-card:hover{background:#ffffff0d}
.gc-shell .footer{border-color:#ffffff13;background:transparent;color:#aaa6b7}
.gc-admin .wrap.admin-wrap{max-width:1600px}
.gc-admin-shell{grid-template-columns:235px minmax(0,1fr);gap:clamp(20px,2.3vw,42px)}
.gc-admin .gc-admin-side{top:calc(var(--navh) + 18px);padding:12px;background:#101019e8;backdrop-filter:blur(20px);border:1px solid #ffffff15;border-radius:17px;max-height:calc(100dvh - var(--navh) - 36px);overflow:auto}
.gc-admin .gc-admin-side a{font:500 15px/1.35 var(--sans);padding:13px 15px;color:#c8c6d4;border-radius:9px}
.gc-admin-side a[aria-current]{box-shadow:inset 3px 0 #bf7aff;background:linear-gradient(90deg,#994afa40,#9147df14);color:#fff!important}
.gc-admin .gc-admin-side a:last-child{border-top:1px solid #ffffff14;color:#d3afff}
.gc-admin .gc-admin-section{scroll-margin-top:calc(var(--navh) + 20px)}
.gc-admin .admin-heading{display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap}
.gc-admin .gc-admin-stats{gap:15px;margin:24px 0 0}
.gc-admin .gc-admin-stats .card{background:radial-gradient(ellipse 100% 170% at 105% -55%,#9344f951,transparent),#14131e;padding:clamp(15px,1.7vw,29px)}
.gc-admin .gc-admin-stats span{color:#cecad9;font-weight:500;font-size:14px}
.gc-admin .gc-admin-stats strong{color:white;font-weight:650;letter-spacing:-.025em;font-variant-numeric:tabular-nums}
.gc-admin .card{padding:clamp(18px,2vw,34px);overflow-wrap:anywhere}
.gc-admin .card h2{font-size:clamp(20px,1.45vw,27px);font-weight:650;margin:0 0 20px;color:white}
.gc-admin .narrow{max-width:510px;margin:6vh auto}
.gc-admin .field,.gc-inner .catalog-filter .field{color:#e6e3ee;font-weight:550;min-width:0}
.gc-shell .wrap .field :is(input,select,textarea),.gc-admin .wrap textarea{background:#0b0b12;color:white;border:1px solid #393546;border-radius:9px;padding:12px 13px;min-width:0;max-width:100%;min-height:43px}
.gc-shell .wrap .field :is(input,select,textarea):focus{outline:2px solid #b475ff;border-color:transparent}
.gc-admin input[type=checkbox]{accent-color:#a758ff}
.gc-admin .help,.gc-admin .check,.gc-admin .card p{line-height:1.55;font-weight:400}
.gc-admin .addon-row{border-color:#ffffff14;flex-wrap:wrap;gap:12px}
.gc-admin .addon-row>*{min-width:0}
.gc-admin .form-actions{margin-top:19px}
@media(max-width:1100px){
 .gc-shell .top .brand{max-width:100%}
 .gc-admin-shell{grid-template-columns:minmax(0,1fr);gap:18px}
 .gc-admin .gc-admin-side{position:sticky;top:var(--navh);z-index:8;flex-direction:row;overflow:auto;scrollbar-width:none;max-height:none;border-radius:12px;padding:6px}
 .gc-admin .gc-admin-side a{white-space:nowrap;font-size:14px;padding:10px 12px}
 .gc-admin .gc-admin-kicker{display:none}
 .gc-admin .gc-admin-section{scroll-margin-top:calc(var(--navh) + 70px)}
 .gc-admin-addon-grid{grid-template-columns:minmax(0,1fr)}
}
@media(max-width:720px){
 .gc-shell .top{grid-template-columns:minmax(0,1fr) auto auto}
 .gc-inner .catalog-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:18px 10px}
 .gc-inner .gc-feature .hero-body{max-width:none;padding-top:230px}
 .gc-inner .detail-wrap .gc-feature:after{background:linear-gradient(0deg,#07080c 0%,#07080cec 48%,#07080c26 84%,#07080c93)}
 .gc-inner .gc-feature .hero-art{height:335px;mask-image:linear-gradient(black 54%,transparent)}
 .gc-admin .gc-admin-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
 .gc-admin .gc-admin-stats .card:last-child{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between}
 .gc-admin .gc-admin-stats strong{font-size:23px;margin-top:6px}
 .gc-admin .gc-admin-stats .card:last-child strong{font-size:18px;margin:0}
 .gc-admin .gc-admin-stats .card{margin:0;padding:14px}
 .gc-admin .form-grid{grid-template-columns:minmax(0,1fr)}
 .gc-admin .form-grid>*{min-width:0}
 .gc-shell .wrap .btn-row{gap:8px}
}
@media(max-width:480px){.gc-inner .catalog-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
/* Episode browser only: compact, responsive rows and a single season selector. */
.gc-shell .wrap:not(.home-wrap) .gc-episodes{background:linear-gradient(145deg,#17151f,#13121b 75%);padding:clamp(16px,2vw,30px);scroll-margin-top:calc(var(--navh,76px) + 18px)}
.gc-episodes .gc-episodes-header{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:0 0 18px}
.gc-episodes .gc-episodes-header h2{font-size:clamp(22px,1.65vw,30px);font-weight:680;letter-spacing:-.035em;line-height:1.2;color:#f6f4fa;margin:0}
.gc-episode-season-form{display:flex;align-items:center;gap:9px;min-width:0;margin:0}
.gc-episode-season{position:relative;min-width:0;width:clamp(140px,14vw,220px)}
.gc-episode-season select{width:100%;min-width:0;appearance:none;cursor:pointer;color-scheme:dark;background:#211e2e;color:#f0edf7;border:1px solid #ffffff25;border-radius:10px;min-height:44px;padding:10px 38px 10px 15px;font:600 14px/1.3 var(--sans);text-overflow:ellipsis}
.gc-episode-season:after{content:"";position:absolute;right:16px;top:calc(50% - 5px);width:8px;height:8px;border:solid #c6b9dc;border-width:0 2px 2px 0;transform:rotate(45deg);pointer-events:none}
.gc-episode-season select:hover{border-color:#a46af1}
.gc-episode-season select:focus-visible{outline:2px solid #bb91f9;outline-offset:3px}
.gc-episode-list{display:grid;gap:8px;min-width:0}
.gc-episode-row{position:relative;display:grid;grid-template-columns:42px minmax(0,1fr) 44px;align-items:center;gap:18px;min-height:84px;padding:12px 16px;background:#1b1923;border:1px solid #ffffff0d;border-radius:11px;color:#eeebf6;text-decoration:none;transition:background .16s,border-color .16s,box-shadow .16s;min-width:0}
.gc-episode-row.has-art{grid-template-columns:42px minmax(100px,150px) minmax(0,1fr) 44px}
.gc-episode-row:hover{background:#262032;border-color:#a779de55;color:#fff}
.gc-episode-row:focus-visible{outline:2px solid #c097ff;outline-offset:3px}
.gc-episode-row.is-selected{background:linear-gradient(95deg,#332247,#211b31 75%);border-color:#a875f48c;box-shadow:inset 3px 0 #ae70ff}
.gc-episode-number{font-size:clamp(17px,1.35vw,23px);font-weight:650;font-variant-numeric:tabular-nums;letter-spacing:-.04em;color:#9f96ae;text-align:center;white-space:nowrap}
.gc-episode-row.is-selected .gc-episode-number{color:#d0a8ff}
.gc-episode-art{display:block;width:100%;aspect-ratio:16/9;border-radius:7px;object-fit:cover;background:#24202b}
.gc-episode-body{min-width:0;display:grid;gap:5px}
.gc-episodes .gc-episode-title{font:650 clamp(15px,1.06vw,18px)/1.35 var(--sans);letter-spacing:-.015em;color:#f3f0f8;margin:0;overflow-wrap:anywhere}
.gc-episodes .gc-episode-description{font-size:13px;line-height:1.45;color:#aaa4b7;margin:0;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}
.gc-episode-selected{font-size:12px;font-weight:600;line-height:1.3;color:#d6b0ff}
.gc-episode-play{display:grid;place-items:center;width:42px;height:42px;justify-self:end;border-radius:50%;border:1px solid #ffffff19;background:#332e40;color:#eee8fa;transition:background .16s,border-color .16s}
.gc-episode-play:before{content:"";display:block;width:12px;height:14px;margin-left:2px;background:currentColor;clip-path:polygon(0 0,100% 50%,0 100%)}
.gc-episode-row:hover .gc-episode-play,.gc-episode-row.is-selected .gc-episode-play{background:#873de9;border-color:#ba87ff;color:#fff}
.gc-episodes .gc-episode-empty{padding:18px 4px;color:#b4aebf;margin:0;font-size:14px}
@media(max-width:720px){
 .gc-episode-row{grid-template-columns:30px minmax(0,1fr) 40px;gap:12px;padding:11px 12px;min-height:74px}
 .gc-episode-row.has-art{grid-template-columns:30px minmax(80px,104px) minmax(0,1fr) 40px}
 .gc-episode-play{width:38px;height:38px}
 .gc-episodes .gc-episode-description{-webkit-line-clamp:1}
}
@media(max-width:460px){
 .gc-episodes .gc-episodes-header{gap:10px;margin-bottom:14px}
 .gc-episode-season{width:132px}
 .gc-episode-season select{font-size:13px;padding-left:10px;padding-right:28px}
 .gc-episode-season:after{right:11px}
 .gc-episode-row{grid-template-columns:24px minmax(0,1fr) 36px;gap:9px;padding:11px 9px;min-height:70px}
 .gc-episode-row.has-art{grid-template-columns:24px 70px minmax(0,1fr) 36px}
 .gc-episode-number{font-size:15px}
 .gc-episode-play{width:34px;height:34px}
 .gc-episodes .gc-episode-title{font-size:14px}
 .gc-episodes .gc-episode-description{display:none}
}
@media(max-width:340px){
 .gc-episodes .gc-episodes-header{flex-wrap:wrap}
 .gc-episode-row.has-art{grid-template-columns:20px 54px minmax(0,1fr) 34px;gap:7px}
}
@media(prefers-reduced-motion:reduce){.gc-episode-row,.gc-episode-play{transition:none}}

/* Small now-playing cover, inherited controls visibility. */
.gc-now{display:flex;align-items:flex-end;gap:clamp(9px,1.15cqw,18px);pointer-events:none}
.gc-now-copy{flex:1;min-width:0}
.gc-now-poster{display:block;flex:none;width:clamp(32px,5cqw,70px);height:auto;aspect-ratio:2/3;object-fit:cover;border:1px solid #ffffff38;border-radius:6px;box-shadow:0 3px 13px #0008}
@container (max-height:370px){.gc-now-poster{width:34px;border-radius:4px}}
@container (max-height:310px){.gc-now-poster{width:27px;border-radius:4px}.gc-now{gap:7px}}
@container (max-height:235px){.gc-now{display:none}}
.gc-source-searching #gc-embed-ui.gc-busy .gc-now{opacity:1}
.gc-source-searching.gc-controls-hidden #gc-embed-ui.gc-busy .gc-now{opacity:0}

/* Same premium lockup as the player, sized for the existing shared header. */
.gc-shell .top .brand>.gc-header-lockup{display:block;width:clamp(190px,18vw,345px);height:auto;max-width:100%;flex:0 1 auto;min-width:0;filter:drop-shadow(0 2px 4px #000a)}
@media(max-width:1100px){.gc-shell .top .brand>.gc-header-lockup{width:250px;max-height:48px}}
@media(max-width:720px){.gc-shell .top .brand>.gc-header-lockup{width:clamp(155px,53vw,238px);max-height:44px}}
/* Cast handoff keeps the existing player controls as the remote. */
#gc-embed-cast-state{position:absolute;left:50%;top:31%;transform:translate(-50%,-50%);width:max-content;max-width:86%;text-align:center;color:#eee4ff;font-size:clamp(12px,1.4cqw,21px);font-weight:550;text-shadow:0 2px 8px #000;pointer-events:none}
#gc-embed-ui #gc-embed-cast[aria-pressed=true]{color:#c68aff;background:#a855f729;box-shadow:0 0 0 1px #a855f780}

/* Home and individual TMDB title pages only. The sharp hero dissolves into the persistent,
   softly blurred colors of the same title instead of ending in a black rectangle. */
body.gc-cinematic{isolation:isolate}
.gc-page-ambient{position:fixed;inset:0;z-index:-1;overflow:hidden;pointer-events:none;background:radial-gradient(ellipse at 80% 12%,#382343 0%,transparent 60%),radial-gradient(ellipse at 15% 66%,#23203d 0%,transparent 65%),#080911}
.gc-page-ambient img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:center;filter:blur(44px) brightness(.85) saturate(1.05);transform:scale(1.16);opacity:0;transition:opacity .48s ease;pointer-events:none}
.gc-page-ambient img.gc-ambient-visible{opacity:1}
.gc-page-ambient:after{content:"";position:absolute;inset:0;background:linear-gradient(180deg,#08091044 0%,#08091065 43%,#080910a8 100%);pointer-events:none}
.gc-front .hero-home,.gc-front.gc-inner .detail-wrap .gc-feature{background:transparent;align-items:flex-end}
.gc-front .hero-home{height:auto;min-height:clamp(520px,80vh,880px);min-height:clamp(520px,80svh,880px)}
.gc-front.gc-inner .detail-wrap .gc-feature{min-height:clamp(520px,80vh,880px);min-height:clamp(520px,80svh,880px);margin-bottom:24px}
.gc-front .hero-home .hero-art,.gc-front.gc-inner .gc-feature .hero-art{width:100%;height:100%;object-position:center 39%;mask-image:linear-gradient(to bottom,#000 0%,#000 57%,#000d 72%,transparent 100%);-webkit-mask-image:linear-gradient(to bottom,#000 0%,#000 57%,#000d 72%,transparent 100%)}
.gc-front .hero-home:after,.gc-front.gc-inner .detail-wrap .gc-feature:after{background:linear-gradient(90deg,#080910cc 0%,#08091073 34%,#08091025 62%,transparent 90%),linear-gradient(0deg,#080910ba 0%,#08091066 30%,transparent 67%),linear-gradient(180deg,#08091038,transparent 25%);mask-image:linear-gradient(#000 0%,#000 82%,transparent 100%);-webkit-mask-image:linear-gradient(#000 0%,#000 82%,transparent 100%)}
.gc-front .hero-home .hero-body{padding-top:calc(var(--navh) + 32px);padding-bottom:clamp(74px,10vh,128px);width:min(68%,970px);max-width:none}
.gc-front.gc-inner .gc-feature .hero-body{padding-top:calc(var(--navh) + 32px);padding-bottom:clamp(64px,9vh,110px);max-width:min(76%,960px)}
.gc-front .hero-body :is(h1,p,.title-meta,.featured-label,.gc-label,.genres){text-shadow:0 2px 12px #000c}
.gc-front .hero-pagination{bottom:clamp(23px,5vh,76px)}
.gc-cinematic .home-wrap .shelf .section-title h2{text-shadow:0 2px 12px #0008}
.gc-cinematic .detail-wrap :is(.card,.catalog-filter,.catalog-group){background:linear-gradient(135deg,#141320b8,#101019a8);border-color:#ffffff18}
.gc-cinematic .footer{background:transparent}
@media(max-width:1100px){
 .gc-front .hero-home .hero-body{width:min(85%,860px)}
}
@media(max-width:720px){
 .gc-front .hero-home,.gc-front.gc-inner .detail-wrap .gc-feature{height:auto;min-height:clamp(510px,84vh,690px);min-height:clamp(510px,84svh,690px)}
 .gc-front .hero-home .hero-art,.gc-front.gc-inner .gc-feature .hero-art{height:clamp(310px,52vh,485px);height:clamp(310px,52svh,485px);object-position:57% 32%;mask-image:linear-gradient(#000 0%,#000 47%,transparent 100%);-webkit-mask-image:linear-gradient(#000 0%,#000 47%,transparent 100%)}
 .gc-front .hero-home:after,.gc-front.gc-inner .detail-wrap .gc-feature:after{background:linear-gradient(0deg,#080910c0 0%,#08091066 46%,transparent 78%),linear-gradient(90deg,#08091035,transparent);mask-image:linear-gradient(#000 0%,#000 85%,transparent 100%);-webkit-mask-image:linear-gradient(#000 0%,#000 85%,transparent 100%)}
 .gc-front .hero-home .hero-body,.gc-front.gc-inner .gc-feature .hero-body{max-width:none;width:100%;padding:clamp(225px,38vh,340px) var(--gutter) 64px}
 .gc-front .hero-pagination{bottom:12px}
 .gc-front .hero-home .hero-body .btn-row{flex-wrap:wrap}
 .gc-page-ambient img{filter:blur(30px) brightness(.77) saturate(1.05);transform:scale(1.23)}
}
@media(prefers-reduced-motion:reduce){.gc-page-ambient img{transition:none}}
/* The artwork starts below, not behind, the navigation. Keep its top visible. */
.gc-front #gc-home-hero:first-child,.gc-front.gc-inner .detail-wrap .gc-feature:first-child{margin-top:0}
.gc-front .hero-home .hero-art,.gc-front.gc-inner .gc-feature .hero-art{object-position:center top}
@media(min-width:721px){
 .gc-front .hero-home .hero-body,.gc-front.gc-inner .gc-feature .hero-body{padding-top:clamp(28px,4vw,76px)}
}
@media(max-width:720px){
 .gc-front .hero-home .hero-art,.gc-front.gc-inner .gc-feature .hero-art{object-position:57% top}
}

/* Compact native catalog layout; scoped to add-on browsing only. */
.gc-shell .wrap:has(>.gc-addon-hub){min-width:0;max-width:100%;box-sizing:border-box;overflow:hidden}
.gc-shell .wrap:has(>.gc-addon-hub)>.catalog-title{margin:0 0 12px}
.gc-shell .wrap:has(>.gc-addon-hub)>.catalog-title h1{font-size:26px;line-height:1.15}
.gc-shell .wrap:has(>.gc-addon-hub)>.catalog-title:before{display:none}
.gc-addon-hub{width:100%;min-width:0;max-width:100%;overflow:hidden}
.gc-addon-toolbar{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin:0 0 14px}
.gc-shell .gc-addon-toolbar input:not([type=hidden]),.gc-shell .gc-addon-toolbar select{box-sizing:border-box;width:auto;flex:0 1 190px;min-width:0;max-width:190px;height:34px;min-height:34px;padding:6px 10px;font-size:12px;border-radius:6px}
.gc-shell .gc-addon-toolbar .btn{min-height:34px;height:34px;padding:6px 12px;font-size:12px;border-radius:6px}
.gc-shell .wrap:not(.home-wrap) .gc-addon-hub .catalog-group{background:none;border:0;padding:0;margin:0 0 20px;box-shadow:none;min-width:0;max-width:100%;border-radius:0}
.gc-shell .gc-addon-hub .catalog-group>.section-title{margin:0 0 6px;gap:8px}
.gc-shell .gc-addon-hub .catalog-group>.section-title h2{font-size:16px;color:#b8b3c6;letter-spacing:0}
.gc-addon-tabs{display:flex;gap:6px;overflow-x:auto;padding:2px 0 8px;scrollbar-width:thin;max-width:100%}
.gc-addon-tabs a{flex:none;white-space:nowrap;border:1px solid #ffffff18;border-radius:6px;padding:6px 10px;background:#171421;color:inherit;text-decoration:none;font-size:12px;line-height:1.2}
.gc-addon-tabs a:hover,.gc-addon-tabs a:focus-visible{border-color:#a66cff;background:#352050}
.gc-addon-shelf{margin:8px 0 16px;scroll-margin-top:90px;min-width:0;max-width:100%}
.gc-addon-heading{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:7px}
.gc-addon-heading h3{margin:0;font-size:17px;line-height:1.2}.gc-addon-heading .view-all{font-size:12px;white-space:nowrap}
.gc-addon-rail{display:flex;gap:9px;overflow-x:auto;padding:2px 2px 7px;scroll-snap-type:x proximity;min-height:0;max-width:100%;scrollbar-width:thin;font-size:12px;color:#aaa5b7}
.gc-addon-rail>p{margin:0;padding:4px 0;font-size:12px}
.gc-addon-item{flex:0 0 clamp(132px,12vw,184px);min-width:0;scroll-snap-align:start;color:inherit;text-decoration:none;display:flex;flex-direction:column;gap:4px}
.gc-addon-art{aspect-ratio:16/9;position:relative;border:1px solid #ffffff19;border-radius:7px;overflow:hidden;background:#171421;display:grid;place-items:center;text-align:center;padding:6px}
.gc-addon-art img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;background:#15121c}
.gc-addon-item strong{font-size:12px;line-height:1.3;color:#eee;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.gc-addon-item small{font-size:11px;color:#a7a3b3;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.gc-addon-item:hover .gc-addon-art,.gc-addon-item:focus-visible .gc-addon-art{border-color:#a66cff;box-shadow:0 0 0 1px #a66cff55}.gc-addon-art span{overflow-wrap:anywhere}
@media(max-width:560px){.gc-shell .gc-addon-toolbar input:not([type=hidden]),.gc-shell .gc-addon-toolbar select{flex:1 1 125px;max-width:none}.gc-addon-item{flex-basis:132px}.gc-addon-heading h3{font-size:15px}}

/* Admin add-on management only */
#admin-addons .gc-admin-addon-grid{display:grid;grid-template-columns:minmax(0, 0.85fr) minmax(0,1.15fr);gap:18px;align-items:start}
#admin-addons .card{padding:22px;min-width:0}
#admin-addons .gc-addon-eyebrow{font-size:11px;letter-spacing:1.4px;color:#b99aff;font-weight:700;margin-bottom:8px}
#admin-addons .gc-addon-count{font-size:12px;color:#c8b5e8;background:#ffffff09;border:1px solid #ffffff18;padding:6px 10px;border-radius:8px;white-space:nowrap}
#admin-addons .section-title{flex-wrap:wrap;gap:8px;margin-bottom:14px}
#admin-addons .addon-row{padding:12px;margin:8px 0;border:1px solid #ffffff12;border-radius:10px;background:#ffffff03;display:flex;flex-wrap:wrap;gap:10px}
#admin-addons .addon-row>div:first-child{flex:1 1 130px}
#admin-addons .addon-row .btn-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
#admin-addons .addon-row .mini{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0}
#admin-addons .addon-row .check{margin:0;font-size:12px}
#admin-addons .addon-row .btn{min-height:36px;padding:8px 12px;font-size:13px}
#admin-addons .state{display:inline-block;padding:3px 8px;border-radius:6px;background:#54c99b12;margin-top:5px;font-size:11px}
#admin-addons .state.off{background:#ffffff0b}
#admin-addons .addon-pick{display:flex;align-items:center;gap:10px;cursor:pointer}
#admin-addons .addon-pick input{width:17px;height:17px;margin:0;flex:none;accent-color:#a66afa;cursor:pointer}
#admin-addons .addon-row:has(.addon-pick input:checked){background:#a66afa10;border-color:#a66afa80}
#admin-addons .addon-row>div:first-child{padding-left:27px}
#admin-addons .addon-pick{margin-left:-27px}
#addon-bulk{margin:16px 0 0;padding-top:14px;border-top:1px solid #ffffff1a;display:grid;gap:10px}
#addon-bulk .bulk-line{display:flex;flex-wrap:wrap;align-items:center;gap:7px}
#addon-bulk output{font-size:13px;color:#d6c6f1;margin-right:auto}
#addon-bulk .btn{font-size:12px;min-height:35px;padding:7px 11px}
#addon-bulk button:disabled{opacity:.45;cursor:default}
#addon-bulk .bulk-all{margin-left:auto}
@media(max-width:560px){#addon-bulk .bulk-actions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}#addon-bulk .bulk-all{margin:0}}
#admin-addons textarea{min-height:86px;resize:vertical}
@media(max-width:1050px){#admin-addons .gc-admin-addon-grid{grid-template-columns:1fr}}
@media(max-width:560px){#admin-addons .card{padding:15px}#admin-addons .addon-row .btn-row{width:100%}}

.gc-members{max-width:980px;margin:32px auto;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));align-items:start;gap:20px}
.gc-config{min-width:0;overflow-wrap:anywhere}
.gc-config .field,.gc-config h3,.gc-config h2{margin:12px 0}
.gc-config .field input,.gc-config .field select{width:100%;min-width:0;max-width:100%}
.gc-config .gc-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,245px),1fr));gap:0 14px}
.gc-flex{display:flex;flex-wrap:wrap;gap:12px 20px;align-items:center;margin:14px 0}
.gc-flex .check{margin:0}
.gc-person,.gc-history{border-top:1px solid #ffffff18;padding:14px 0;display:block}
.gc-person summary{cursor:pointer;font-weight:650}.gc-person[open] summary,.gc-history:hover{color:#c799ff}
.gc-banner{margin:14px auto;max-width:970px;text-align:center}
.gc-banner small{display:block;color:#aaa5b8;font-size:10px;text-transform:uppercase;letter-spacing:.1em;margin-bottom:4px}
.gc-banner img{max-width:100%;max-height:160px;object-fit:contain;border-radius:9px}
#gc-commercial,#gc-pause-ad{position:absolute;inset:0;background:#050408;z-index:999;display:grid;place-content:center;pointer-events:auto}
#gc-commercial[hidden],#gc-pause-ad[hidden],#gc-commercial [hidden]{display:none!important}
#gc-commercial video{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;opacity:1;visibility:visible}
.gc-ad-tools{position:absolute;bottom:6%;right:4%;left:4%;display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap;color:white;font-size:12px;z-index:2}
.gc-ad-tools span,.gc-ad-tools a{padding:6px;background:#000a;border-radius:6px}.gc-ad-tools span{margin-right:auto}
.gc-ad-tools .btn,#gc-pause-ad .btn{font-size:12px;padding:8px 12px;min-height:32px;justify-self:center;background:#191327ef}
#gc-pause-ad{background:#0009;inset:14% 8%;border-radius:12px}#gc-pause-ad img{max-height:min(120px,24vh)}
<?php if(!$canDownload):?>#gc-embed-download,#gc-embed-m3u,#gc-embed-vlc{display:none!important}<?php endif;?>
<?php if(!$canCast):?>#gc-embed-cast{display:none!important}<?php endif;?>
</style>
</head>
<?php
// Only pages with the cinematic hero receive the ambient artwork and its CSS scope.
// Catalogs, search, lists, add-on pages, playback and admin keep the original shell.
$gcCinematic=!$playerOnly&&($isHome||($view==='title'&&!empty($details)&&!$error));
?>
<body class="<?=$playerOnly?'player-only':($view==='admin'?'gc-shell gc-admin':($isHome?'gc-shell gc-front gc-home':'gc-shell gc-front gc-inner'))?><?=$gcCinematic?' gc-cinematic':''?>">
<?php if($gcCinematic):
    $gcAmbientSrc=$isHome?'':(gv_image($details['backdrop_path']??null,'w780')?:gv_image($details['poster_path']??null,'w342'));
?><div id="gc-page-ambient" class="gc-page-ambient" data-src="<?=gv_e($gcAmbientSrc)?>" aria-hidden="true"></div><?php endif;?>
<?php if(!$playerOnly):?>
<header class="top">
    <a class="brand" href="<?=gv_link()?>" aria-label="<?=gv_e($site)?>"><?php gv_brand_logo($site,false);?></a>
    <nav class="nav" aria-label="Catalog">
        <a class="<?=$isHome?'active':''?>" href="<?=gv_link()?>" <?=$isHome?'aria-current="page"':''?>>Home</a>
        <a class="<?=!$isHome&&!$multiSearch&&$view==='catalog'&&$type==='movie'?'active':''?>" href="<?=gv_link(['type'=>'movie'])?>">Movies</a>
        <a class="<?=!$isHome&&!$multiSearch&&$view==='catalog'&&$type==='tv'?'active':''?>" href="<?=gv_link(['type'=>'tv'])?>">Series</a>
        <?php foreach($menuAddons as $menu):?><a class="<?=$catalogAddonId===(int)$menu['id']&&in_array($view,['catalogs','addon_catalog','addon_title','watch'],true)?'active':''?>" href="<?=gv_link(['view'=>'catalogs','addon'=>(int)$menu['id']])?>"><?=gv_e($menu['menu_name'])?></a><?php endforeach;?>
        <a class="<?=$view==='list'?'active':''?>" href="<?=gv_link(['view'=>'list'])?>">My List</a>
        <?php if($showAccount&&$view!=='admin'):?><a href="<?=gv_link(['view'=>'account'])?>"><?=gv_e($customer?'Account':'Sign in')?></a><?php endif;?>
    </nav>
    <div class="spacer"></div>
    <details class="gc-find"><summary aria-label="Search titles"><span class="search-icon"></span><span>Search</span></summary>
        <form class="search" method="get" action="<?=gv_link()?>"><button class="search-icon" type="submit" aria-label="Submit search"></button><input type="search" name="q" aria-label="Search titles and people" placeholder="Search titles and people" value="<?=gv_e($q)?>" maxlength="140" required></form>
    </details>
    <details class="gc-profile"><summary aria-label="Profile menu"><span><?=gv_e(preg_match('/^./u',$site,$initial)?$initial[0]:'G')?></span><svg width="17" height="12" viewBox="0 0 18 12" aria-hidden="true"><path d="m2 2 7 7 7-7" fill="none" stroke="currentColor" stroke-width="2"/></svg></summary>
        <div><a href="<?=gv_link(['view'=>'list'])?>">My List</a><?php if($showAccount):?><a href="<?=gv_link(['view'=>'account'])?>"><?=$customer?'My account':'Sign in'?></a><?php endif;?><a href="<?=gv_link(['view'=>'admin'])?>">Admin</a></div>
    </details>
</header>
<?php endif;?>
<main class="wrap <?=$isHome?'home-wrap':''?> <?=$view==='admin'?'admin-wrap':''?> <?=$view==='title'?'detail-wrap':''?> <?=$view==='watch'?'watch-wrap':''?>">
<?php if(!$playerOnly&&$view!=='account'){gc_banner($ads,'header');if(in_array($view,['title','addon_title'],true))gc_banner($ads,'detail');}
if(is_array($flash)):?><div class="alert <?=$flash['error']?'error':'ok'?>" role="status"><?=gv_e($flash['text'])?></div><?php endif;?>
<?php if($error!==''):?><div class="alert error" role="alert"><?=gv_e($error)?></div><?php endif;?>

<?php if($view==='account'):?>
<div class="gc-members">
<?php if(!$customer):?>
<section class="card gc-config"><h2>Sign in</h2>
<?php if(isset($_GET['next'])):?><p class="muted">Sign in to continue.</p><?php endif;?>
<form method="post"><?php gc_fields('signin');?><input type="hidden" name="next" value="<?=gv_e(gv_scalar($_GET['next']??'',4096))?>">
<label class="field">Username<input name="username" autocomplete="username" required maxlength="40"></label>
<label class="field">Password<input name="password" type="password" autocomplete="current-password" required></label>
<button class="btn">Sign in</button></form></section>
<?php if($policy['signup']):?><section class="card gc-config"><h2>Create account</h2>
<?php if($policy['approval']):?><p class="muted">An administrator will review your registration.</p><?php endif;?>
<form method="post"><?php gc_fields('signup');?>
<label class="field">Username<input name="username" autocomplete="username" required minlength="3" maxlength="40" placeholder="Letters, numbers, dots, _ or -"></label>
<label class="field">Display name<input name="display" maxlength="80"></label>
<label class="field">Password<input name="password" type="password" required autocomplete="new-password" minlength="12" maxlength="72" placeholder="At least 12 characters"></label>
<label class="field">Repeat password<input name="repeat" type="password" autocomplete="new-password" required></label>
<button class="btn">Register</button></form></section><?php endif;?>
<?php else:?>
<section class="card gc-config"><div class="section-title"><h2><?=gv_e($customer['username'])?></h2><form method="post"><?php gc_fields('signout');?><button class="btn secondary">Sign out</button></form></div>
<form method="post"><?php gc_fields('profile');?>
<label class="field">Display name<input name="display" maxlength="80" value="<?=gv_e($customer['display'])?>"></label>
<details class="gc-person"><summary>Change password</summary>
<label class="field">Current password<input name="current" type="password" autocomplete="current-password"></label>
<label class="field">New password<input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72"></label>
<label class="field">Repeat password<input name="repeat" type="password" autocomplete="new-password"></label></details>
<button class="btn">Save profile</button></form></section>
<section class="card gc-config"><h2>Watch history</h2>
<?php if(!$library['history']):?><p class="muted">Your recent titles will appear here.</p><?php endif;?>
<?php foreach($library['history'] as $item):?><a class="gc-history" href="<?=gv_e($item['url'])?>"><?=gv_e($item['title'])?> <small><?=gv_e($item['episode']??'')?></small></a><?php endforeach;?>
</section>
<?php endif;?></div>
<?php elseif($view==='admin'): ?>

    <?php if(!$installed):?>
    <div class="narrow card">
        <div class="gc-label">Control center</div><h2>First-run setup</h2><p class="muted">The private SQLite database has been created. No database server is needed.</p>
        <p class="help">Create your administrator password now. After setup you will be taken to Admin to add your TMDB key and Stremio manifests.</p>
        <?php if($setupToken===null):?><p class="warning small">Complete setup immediately after uploading. The first visitor who completes this form becomes the administrator.</p><?php else:?><p class="help">Your hosting environment requires its configured setup token.</p><?php endif;?>
        <?php if(!gv_https()&&!gv_local()):?><p class="warning">Open this page over HTTPS to finish setup.</p><?php endif;?>
        <form method="post"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="setup">
            <div class="form-grid"><?php if($setupToken!==null):?><label class="field wide">Setup token<input type="password" name="setup_token" required autocomplete="off"></label><?php endif;?><label class="field wide">Administrator password<input type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password"></label><label class="field wide">Confirm password<input type="password" name="confirm_password" required minlength="12" maxlength="72" autocomplete="new-password"></label></div>
            <div class="form-actions"><button class="btn" type="submit">Create administrator</button></div>
        </form>
    </div>
    <?php elseif(!$admin):?>
    <div class="narrow card"><div class="gc-label">Control center</div><h2>Administrator sign-in</h2><p class="muted">Enter the password created during setup.</p>
    <?php if(!gv_https()&&!gv_local()):?><p class="warning">Sign in using HTTPS.</p><?php endif;?>
    <form method="post"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="login"><label class="field">Password<input type="password" name="password" autocomplete="current-password" required></label><div class="form-actions"><button class="btn">Sign in</button></div></form></div>
    <?php else:?>
<div class="gc-admin-shell"><aside class="gc-admin-side" aria-label="Admin sections"><div class="gc-admin-kicker">CONTROL CENTER</div><a href="#admin-overview">Overview</a><a href="#admin-settings">Catalog &amp; playback</a><a href="#admin-addons">Add-ons</a><a href="#gc-discovery">Sources</a><a href="#gc-access">Access</a><a href="#gc-customers">Customers</a><a href="#gc-ads">Advertising</a><a href="#admin-export">M3U export</a><a href="#admin-diagnostics">Diagnostics</a><a href="#admin-security">Security</a><a href="<?=gv_link()?>">Return to website</a></aside><div class="gc-admin-content">
<section id="admin-overview" class="gc-admin-section"><div class="admin-heading"><div><div class="gc-label">Administration</div><h1>Dashboard</h1></div><form method="post" class="mini"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="logout"><button class="btn secondary" type="submit">Sign out</button></form></div>
<p class="muted">Manage your standalone VOD website, providers and local library.</p><div class="gc-admin-stats"><div class="card"><span>Cached entries</span><strong><?= (int)$db->query("SELECT COUNT(*) FROM vod_export_index i WHERE i.addon_id=0 OR EXISTS (SELECT 1 FROM addons a WHERE a.id=i.addon_id AND a.enabled=1)")->fetchColumn() ?></strong></div><div class="card"><span>Enabled add-ons</span><strong><?=count(array_filter($allAddons,static fn($a)=>(int)$a['enabled']===1))?></strong></div><div class="card"><span>TMDB credential</span><strong><?=$configured?'Saved':'Not set'?></strong></div></div></section>
<section id="admin-settings" class="gc-admin-section">        <section class="card">
        <h2>Catalog &amp; playback</h2>
        <form method="post"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="settings">
        <div class="form-grid">
            <label class="field wide">Site name<input name="site_name" maxlength="80" required value="<?=gv_e($site)?>"></label>
            <label class="field wide">TMDB API key or Read Access Token<input type="password" name="tmdb_key" maxlength="2048" autocomplete="new-password" placeholder="<?=$configured?'Credential saved — leave blank to keep':'Enter TMDB credential'?>"><span class="help">Verified against TMDB when changed. Never sent to the browser.</span></label>
            <label class="field">Metadata language<input name="language" required pattern="[a-z]{2,3}(-[A-Z]{2})?" value="<?=gv_e(gv_get($db,'language','en-US'))?>"></label>
            <label class="field">Quality tiebreaker<select name="quality"><?php foreach(['auto'=>'Smallest file first','720'=>'720p','1080'=>'1080p','2160'=>'2160p'] as $k=>$v):?><option value="<?=gv_e($k)?>" <?=(string)$k===gv_get($db,'quality','auto')?'selected':''?>><?=gv_e($v)?></option><?php endforeach;?></select></label>
        </div>
        <label class="check"><input type="checkbox" name="clear_tmdb" value="1">Remove saved TMDB credential</label>
        <p class="help">Playback is public. Only the administrator needs to sign in.</p>
        <p class="help">Playback uses compatible HTTPS stream URLs returned by your configured add-ons. Signed media URLs are visible to the viewer's browser; add-on configuration credentials stay on the server.</p>
        <div class="form-actions"><button type="submit" class="btn">Save settings</button></div></form>
        </section>
</section><section id="admin-addons" class="gc-admin-section"><div class="gc-admin-addon-grid">        <section class="card">
        <div class="gc-addon-eyebrow">PROVIDER CONFIGURATION</div><h2><?=$editing?'Edit add-on':'Add Stremio add-on'?></h2><p class="help">Configure a source and its navigation preferences.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="addon_save"><input type="hidden" name="addon_id" value="<?=(int)($editing['id']??0)?>">
        <div class="form-grid">
            <label class="field wide">Display name<input name="name" maxlength="120" value="<?=gv_e($editing['name']??'')?>" placeholder="Use add-on name"></label>
            <label class="field wide">Configured HTTPS manifest URL<textarea name="manifest" rows="4" autocomplete="off" spellcheck="false" <?=$editing?'':'required'?> placeholder="https://addon.example/manifest.json"><?=gv_e($editingManifest)?></textarea><span class="help">Enter the full manifest URL. Enabled sources are queried for movies and series.</span></label>
            <label class="field wide">Custom navigation name<input name="menu_name" list="gc-menu-options" maxlength="60" value="<?=gv_e($editing['menu_name']??'')?>" placeholder="Live TV or Sports"><datalist id="gc-menu-options"><option value="Live TV"></option><option value="Sports"></option></datalist><span class="help">Leave blank to hide the dedicated menu.</span></label>
            <label class="field">Display order<input name="sort_order" type="number" min="0" max="9999" value="<?=(int)($editing['sort_order']??0)?>"></label>
        </div>
        <label class="check"><input type="checkbox" name="enabled" value="1" <?=!$editing||(int)$editing['enabled']?'checked':''?>>Enable this add-on</label>
        <div class="form-actions"><button class="btn" type="submit"><?=$editing?'Update add-on':'Verify &amp; add'?></button><?php if($editing):?><a class="btn secondary" href="<?=gv_link(['view'=>'admin'])?>">Cancel</a><?php endif;?></div></form>
        </section>
    <section class="card"><div class="section-title"><h2>Saved add-ons</h2><span class="gc-addon-count"><?=count($allAddons)?> total · <?=count(array_filter($allAddons,static fn($a)=>(int)$a['enabled']===1))?> enabled</span></div>
    <?php if(!$allAddons):?><p class="muted">No configured add-ons. Add a manifest using the form.</p><?php endif;?>
    <?php foreach($allAddons as $a):?>
    <div class="addon-row"><div><label class="addon-pick"><input type="checkbox" value="<?=(int)$a['id']?>" aria-label="Select <?=gv_e($a['name'])?>"><strong><?=gv_e($a['name'])?></strong></label><div class="small muted"><?=gv_e(implode(' · ',json_decode($a['types'],true)?:[]))?></div><span class="state <?=((int)$a['enabled']?'':'off')?>"><?=((int)$a['enabled']?'Enabled':'Disabled')?></span></div><div class="btn-row"><a class="btn secondary" href="<?=gv_link(['view'=>'admin','edit'=>(int)$a['id']])?>#admin-addons">Edit</a><form method="post" class="mini"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="addon_delete"><input type="hidden" name="addon_id" value="<?=(int)$a['id']?>"><label class="check"><input type="checkbox" name="confirm_delete" value="1" required>Confirm</label><button class="btn danger" type="submit">Remove</button></form></div></div>
    <?php endforeach;?>
    <?php if($allAddons):?>
    <form id="addon-bulk" method="post" aria-label="Bulk add-on actions">
        <input type="hidden" name="csrf" value="<?=gv_csrf()?>">
        <input type="hidden" name="action" value="addon_bulk">
        <input type="hidden" name="bulk_ids"><input type="hidden" name="bulk_confirm">
        <div class="bulk-line">
            <output aria-live="polite">0 selected</output>
            <button type="button" class="btn secondary" data-pick="all">Select all</button>
            <button type="button" class="btn secondary" data-pick="none" disabled>Select none</button>
        </div>
        <div class="bulk-line bulk-actions">
            <button class="btn secondary" name="bulk_op" value="enable" disabled>Enable selected</button>
            <button class="btn secondary" name="bulk_op" value="disable" disabled>Disable selected</button>
            <button class="btn danger" name="bulk_op" value="delete" disabled>Delete selected</button>
            <button class="btn danger bulk-all" name="bulk_op" value="delete_all">Delete all</button>
        </div>
    </form>
    <script nonce="<?=gv_e($nonce)?>">
    (()=>{
        const form=document.getElementById('addon-bulk');
        const boxes=[...document.querySelectorAll('#admin-addons .addon-pick input')];
        const selected=()=>boxes.filter(box=>box.checked);
        const picks=form.querySelectorAll('[data-pick]');
        const actions=form.querySelectorAll('[name="bulk_op"]');
        function update(){
            const n=selected().length;
            form.querySelector('output').textContent=n+' of '+boxes.length+' selected';
            for(const b of picks)b.disabled=b.dataset.pick==='all'?n===boxes.length:n===0;
            for(const b of actions)b.disabled=b.value!=='delete_all'&&!n;
        }
        for(const b of picks)b.addEventListener('click',()=>{
            for(const box of boxes)box.checked=b.dataset.pick==='all';
            update();
        });
        for(const box of boxes)box.addEventListener('change',update);
        form.addEventListener('submit',event=>{
            const op=event.submitter?.value;
            const targets=op==='delete_all'?boxes:selected();
            form.elements.bulk_confirm.value='';
            if(!op||!targets.length){event.preventDefault();return;}
            if(op==='delete'||op==='delete_all'){
                const label=op==='delete_all'?'ALL '+targets.length+' saved':targets.length+' selected';
                if(!confirm('Permanently delete '+label+' add-on'+(targets.length===1?'':'s')+'? This cannot be undone.')){
                    event.preventDefault();return;
                }
                form.elements.bulk_confirm.value='1';
            }
            form.elements.bulk_ids.value=JSON.stringify(targets.map(box=>Number(box.value)));
        });
        window.addEventListener('pageshow',update);update();
    })();
    </script>
    <?php endif;?></section>
</div></section><section class="gc-admin-section" id="gc-discovery"><section class="card gc-config">
<div class="section-title"><h2>Source discovery</h2><span class="muted small"><?=(int)$db->query('SELECT COUNT(*) FROM source_cache WHERE expires>'.time())->fetchColumn()?> cached links</span></div>
<form method="post"><?php gc_fields('search_settings');?>
<div class="gc-fields">
<label class="field">Search mode<select name="mode" id="gc-mode"><?php gc_options(['balanced'=>'Balanced · 8 parallel, 15s','fast'=>'Fast · 16 parallel, 10s','deep'=>'Deep search · 8 parallel, 30s','custom'=>'Custom'],$speed['mode']);?></select></label>
<label class="field">Cache minutes · 0 turns caching off<input type="number" name="minutes" min="0" max="60" required value="<?=$speed['ttl']/60?>"></label>
<label class="field">Custom parallel requests<input type="number" name="parallel" min="1" max="16" required value="<?=$speed['parallel']?>"></label>
<label class="field">Custom timeout in seconds<input type="number" name="timeout" min="5" max="45" required value="<?=$speed['timeout']?>"></label>
</div>
<label class="check"><input type="checkbox" name="prefetch" <?=$speed['prefetch']?'checked':''?>>Find sources on title pages and prepare the next episode during playback</label>
<p class="muted small">Prefetch contacts providers before Play. Shorter timeouts can miss slow providers. Cached links are private to each session.</p>
<div class="gc-flex"><button class="btn" name="cmd" value="save">Save search settings</button><button class="btn secondary" name="cmd" value="clear" formnovalidate>Clear source cache</button></div>
</form></section></section>
<section class="gc-admin-section" id="gc-access"><div class="card gc-config">
<h2>Access &amp; permissions</h2>
<form method="post"><?php gc_fields('access_settings');?>
<div class="gc-fields">
<label class="field">Guest access<select name="access"><?php gc_options(['open'=>'Browse and play','watch'=>'Browse only · sign in to play','private'=>'Require sign-in for the whole site'],$policy['access']);?></select></label>
<label class="field">Default device limit · 0 for unlimited<input name="limit" type="number" min="0" max="999" required value="<?=$policy['limit']?>"></label>
<?php foreach(['download'=>'Downloads','cast'=>'Casting'] as $k=>$label):?><label class="field"><?=$label?><select name="<?=$k?>"><?php gc_options(['all'=>'Everyone','members'=>'Signed-in customers','off'=>'Disabled'],$policy[$k]);?></select></label><?php endforeach;?>
</div><div class="gc-flex">
<?php foreach(['signup'=>'Allow public registration','approval'=>'Require administrator approval'] as $k=>$label):?><label class="check"><input type="checkbox" name="<?=$k?>" <?=$policy[$k]?'checked':''?>><?=$label?></label><?php endforeach;?></div>
<p class="muted small">With registration off, only administrators can create accounts. Each signed-in browser counts as one device. Requiring sign-in also blocks anonymous M3U playback.</p>
<button class="btn">Save access settings</button></form></div></section>
<section class="gc-admin-section" id="gc-customers"><div class="card gc-config">
<?php $users=$db->query('SELECT id,username,display,status,last_login,devices,adfree,download,"cast" FROM customers ORDER BY username')->fetchAll();
$devices=[];foreach($db->query('SELECT * FROM customer_sessions WHERE seen>'.(time()-86400).' ORDER BY seen DESC') as $sessionRow)$devices[$sessionRow['uid']][]=$sessionRow;?>
<div class="section-title"><h2>Customer accounts</h2><span class="muted"><?=count($users)?> total</span></div>
<?php foreach(array_merge([['id'=>0,'status'=>'active','devices'=>$policy['limit'],'download'=>'inherit','cast'=>'inherit']],$users) as $u):$uid=(int)$u['id'];?>
<details class="gc-person"><summary><?=$uid?gv_e($u['username']).' · '.gv_e($u['status']).' · '.count($devices[$uid]??[]).' sessions':'+ Create account'?></summary>
<form method="post" autocomplete="off"><?php gc_fields('manage_customer');?><input type="hidden" name="uid" value="<?=$uid?>">
<div class="gc-fields">
<label class="field">Username<input name="username" required minlength="3" maxlength="40" value="<?=gv_e($u['username']??'')?>"></label>
<label class="field">Display name<input name="display" maxlength="80" value="<?=gv_e($u['display']??'')?>"></label>
<label class="field"><?=$uid?'Reset password · optional':'Password'?><input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" <?=$uid?'':'required'?>></label>
<label class="field">Status<select name="status"><?php gc_options(['active'=>'Active','pending'=>'Pending approval','suspended'=>'Suspended'],$u['status']);?></select></label>
<label class="field">Device limit · 0 for unlimited<input name="devices" type="number" min="0" max="999" required value="<?=$u['devices']?>"></label>
<?php foreach(['download'=>'Downloads','cast'=>'Casting'] as $k=>$label):?><label class="field"><?=$label?><select name="<?=$k?>"><?php gc_options(['inherit'=>'Site setting','allow'=>'Allow','deny'=>'Block'],$u[$k]);?></select></label><?php endforeach;?>
</div><div class="gc-flex"><button class="btn" name="cmd" value="save"><?=$uid?'Save changes':'Create account'?></button><label class="check"><input type="checkbox" name="adfree" <?=!empty($u['adfree'])?'checked':''?>>Ad-free</label></div></form>
<?php if($uid):?><p class="muted small">Last sign-in <?=empty($u['last_login'])?'never':gmdate('Y-m-d H:i',$u['last_login']).' UTC'?></p>
<?php foreach($devices[$uid]??[] as $device):?><form method="post" class="gc-flex"><?php gc_fields('manage_customer');?><input type="hidden" name="uid" value="<?=$uid?>"><input type="hidden" name="sid" value="<?=gv_e($device['sid'])?>"><span class="small"><?=gv_e($device['agent'])?> · <?=gmdate('Y-m-d H:i',$device['seen'])?> UTC</span><button class="btn secondary" name="cmd" value="revoke">End session</button></form><?php endforeach;?>
<form method="post" class="gc-flex"><?php gc_fields('manage_customer');?><input type="hidden" name="uid" value="<?=$uid?>"><button class="btn secondary" name="cmd" value="logout_all">Sign out all devices</button><label class="check"><input name="confirm" type="checkbox" value="1">Confirm deletion</label><button class="btn danger" name="cmd" value="delete">Delete account</button></form>
<?php endif;?></details><?php endforeach;?></div></section>
<section class="gc-admin-section" id="gc-ads"><div class="card gc-config"><h2>Advertising</h2>
<form method="post" enctype="multipart/form-data"><?php gc_fields('ads_settings');?>
<h3>Website placements</h3><div class="gc-flex">
<?php foreach(['web'=>'Enable website ads','header'=>'Header','rows'=>'Between home rows','detail'=>'Title details','footer'=>'Footer'] as $k=>$label):?><label class="check"><input type="checkbox" name="<?=$k?>" <?=$policy[$k]?'checked':''?>><?=$label?></label><?php endforeach;?></div>
<div class="gc-fields">
<label class="field">Banner upload · up to 2 MB<input type="file" name="art" accept="image/jpeg,image/png,image/webp"></label>
<?php if($policy['uploaded']):?><label class="check"><input type="checkbox" name="clear_art">Remove uploaded image and use URL</label><?php endif;?>
<?php foreach(['banner'=>'Hosted banner URL','target'=>'Click destination'] as $k=>$label):?><label class="field"><?=$label?><input type="url" name="<?=$k?>" placeholder="https://" value="<?=gv_e($policy[$k])?>"></label><?php endforeach;?></div>
<p class="small muted">An uploaded image takes priority. Pause ads use the same banner.</p>
<h3>Player placements</h3><div class="gc-flex">
<?php foreach(['player'=>'Enable player ads','pre'=>'Pre-roll','mid'=>'Mid-roll','post'=>'Post-roll','pause'=>'Pause banner'] as $k=>$label):?><label class="check"><input type="checkbox" name="<?=$k?>" <?=$policy[$k]?'checked':''?>><?=$label?></label><?php endforeach;?></div>
<div class="gc-fields">
<?php foreach(['vast'=>'VAST tag URL','mp4'=>'MP4 URL or fallback'] as $k=>$label):?><label class="field"><?=$label?><input type="url" name="<?=$k?>" placeholder="https://" value="<?=gv_e($policy[$k])?>"></label><?php endforeach;?>
<label class="field">Mid-roll interval in minutes<input type="number" min="1" max="240" name="interval" value="<?=$policy['interval']?>" required></label>
<label class="field">Skip after seconds · 0 for immediate<input type="number" min="0" max="600" name="skip" value="<?=$policy['skip']?>" required></label>
</div><p class="small muted">Use HTTPS. VAST requires a CORS-enabled tag with linear MP4 media. Unavailable ads are skipped.</p>
<button class="btn">Save advertising</button></form></div></section>
<section id="admin-export" class="gc-admin-section">    <section class="card"><h2>Complete VOD M3U</h2><form method="post"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="export_m3u"><button class="btn" type="submit">Download Cached VOD M3U</button></form><p>Cached entries: <?= (int)$db->query("SELECT COUNT(*) FROM vod_export_index i WHERE i.addon_id=0 OR EXISTS (SELECT 1 FROM addons a WHERE a.id=i.addon_id AND a.enabled=1)")->fetchColumn() ?>. Use Full Catalog Sync below to populate this index without visiting titles. Export does not contact providers.</p></section>
<section class="card" id="gv-sync-panel" data-endpoint="<?=gv_link(['view'=>'admin'])?>" data-csrf="<?=gv_csrf()?>">
    <h2>Full Add-on Catalog Sync</h2>
    <p class="help">Index all discoverable titles and individual episodes from your enabled, authorized add-ons without opening their pages. No cron, VPS or video downloads required. Keep this Admin tab open while syncing; progress is saved if you close it.</p>
    <div class="form-grid">
        <label class="check"><input type="checkbox" id="gv-sync-auto" <?=gv_get($db,'vod_sync_auto','0')==='1'?'checked':''?>>Repeat synchronization automatically while Admin is open</label>
        <label class="field">Refresh interval<select id="gv-sync-interval"><?php foreach([3600=>'1 hour',21600=>'6 hours',43200=>'12 hours',86400=>'24 hours'] as $sec=>$label):?><option value="<?=$sec?>" <?=(int)gv_get($db,'vod_sync_interval','21600')===$sec?'selected':''?>><?=gv_e($label)?></option><?php endforeach;?></select></label>
    </div>
    <div class="form-actions"><button class="btn" type="button" id="gv-sync-start">Synchronize All Add-ons</button><button class="btn secondary" type="button" id="gv-sync-pause">Pause</button><button class="btn secondary" type="button" id="gv-sync-save">Save schedule</button></div>
    <div class="gc-admin-stats">
        <div class="card"><span>Cached M3U entries</span><strong id="gv-sync-indexed">—</strong></div>
        <div class="card"><span>Jobs completed</span><strong id="gv-sync-done">—</strong></div>
        <div class="card"><span>Jobs remaining</span><strong id="gv-sync-pending">—</strong></div>
        <div class="card"><span>Failed / limited</span><strong id="gv-sync-errors">—</strong></div>
    </div>
    <p><strong id="gv-sync-state" role="status" aria-live="polite">Loading synchronization status…</strong></p>
    <progress id="gv-sync-progress" max="1" value="0" aria-label="Discovered synchronization jobs completed"></progress>
    <p class="help" id="gv-sync-last"></p>
    <p class="help">Totals may increase as catalogs and episodes are discovered. Stream-only add-ons cannot enumerate a full library. Sync preserves existing cached entries; playback availability is resolved by your existing M3U gateway on demand.</p>
    <ul id="gv-sync-issues" class="help"></ul>
</section>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
    const panel=document.getElementById('gv-sync-panel');if(!panel)return;
    const el=id=>document.getElementById('gv-sync-'+id);
    let state=null,working=false,timer=null,stopped=false;
    const fmt=n=>Number(n||0).toLocaleString();
    function render(s){
        state=s;
        el('indexed').textContent=fmt(s.indexed);
        el('done').textContent=fmt(s.done);
        el('pending').textContent=fmt(s.pending);
        el('errors').textContent=fmt(s.failed)+' / '+fmt(s.limited);
        el('progress').max=Math.max(1,s.total);
        el('progress').value=s.done+s.failed+s.limited;
        el('start').textContent=s.state==='paused'?'Resume Synchronization':s.state==='running'?'Synchronization running':'Synchronize All Add-ons';
        el('start').disabled=working||s.state==='running';
        el('pause').disabled=working||s.state!=='running';
        el('state').textContent=s.state==='running'?'Synchronizing discoverable content…':s.state==='paused'?'Paused — progress saved':s.state==='complete'?(s.failed||s.limited?'Finished with reported limitations or failures':'Synchronization complete'):'Ready to synchronize';
        el('last').textContent=(s.finished?'Last completed: '+new Date(s.finished*1000).toLocaleString()+'. ':'')+(s.auto?'Automatic repeat enabled (Admin tab must remain open).':'Automatic repeat disabled.');
        const issues=el('issues');issues.replaceChildren();
        for(const r of s.recent||[]){const li=document.createElement('li');li.textContent=r.addon+' · '+r.kind+' · '+r.detail;issues.append(li);}
    }
    function schedule(){
        clearTimeout(timer);if(stopped||!state)return;
        if(state.state==='running')timer=setTimeout(()=>request('tick'),1200);
        else if(state.auto&&state.state!=='paused'){
            const wait=state.next?Math.max(1200,Math.min(60000,state.next*1000-Date.now())):1200;
            timer=setTimeout(()=>request('tick'),wait);
        }else timer=setTimeout(()=>request('status'),60000);
    }
    async function request(cmd){
        if(working||stopped)return;
        clearTimeout(timer);working=true;
        el('start').disabled=true;el('pause').disabled=true;el('save').disabled=true;
        try{
            const body=new URLSearchParams({action:'vod_sync',csrf:panel.dataset.csrf,command:cmd});
            if(cmd==='configure'){body.set('auto',el('auto').checked?'1':'0');body.set('interval',el('interval').value);}
            const res=await fetch(panel.dataset.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',body});
            const data=await res.json();
            if(!res.ok||!data.ok)throw new Error(data.error||'Request failed');
            const initial=state===null;
            working=false;render(data.status);
            if(initial){el('auto').checked=state.auto;el('interval').value=String(state.interval);}
            if(data.busy&&(cmd==='start'||cmd==='pause'||cmd==='configure')){
                el('state').textContent='Another sync batch is active. Retrying your request…';
                timer=setTimeout(()=>request(cmd),1500);return;
            }
            schedule();
        }catch(e){
            working=false;el('state').textContent='Sync request interrupted. '+(e.message||'Reload Admin to resume.');
            el('start').disabled=false;el('pause').disabled=false;
            timer=setTimeout(()=>request('status'),15000);
        }finally{el('save').disabled=false;}
    }
    el('start').addEventListener('click',()=>request('start'));
    el('pause').addEventListener('click',()=>request('pause'));
    el('save').addEventListener('click',()=>request('configure'));
    window.addEventListener('pagehide',()=>{stopped=true;clearTimeout(timer);});
    window.addEventListener('pageshow',e=>{if(e.persisted){stopped=false;request('status');}});
    request('status');
})();
</script>

</section><section id="admin-diagnostics" class="gc-admin-section">    <section class="card"><h2>Catalog Diagnostics</h2><p class="muted">Latest 100 catalog failures. Provider secrets are excluded. Reproduce a catalog error, then refresh this admin page.</p>
    <?php $diagnosticRows=$db->query('SELECT d.*,a.name AS addon_name FROM catalog_diagnostics d LEFT JOIN addons a ON a.id=d.addon_id ORDER BY d.created DESC,d.rowid DESC LIMIT 100')->fetchAll(); ?>
    <?php if(!$diagnosticRows): ?><p>No catalog failures recorded yet.</p><?php endif; ?>
    <?php foreach($diagnosticRows as $diag): ?><div class="addon-row"><div><strong><?=gv_e($diag['ref'])?> — <?=gv_e($diag['addon_name']??('Add-on #'.$diag['addon_id']))?></strong><div class="small muted"><?=gv_e(gmdate('Y-m-d H:i:s',$diag['created']))?> UTC · Catalog fingerprint <?=gv_e($diag['catalog'])?></div><div><?=gv_e($diag['kind'])?> · <?=gv_e($diag['location'])?></div><div><?=gv_e($diag['detail'])?></div></div></div><?php endforeach; ?></section>
</section><section id="admin-security" class="gc-admin-section">    <section class="card"><h2>Administrator password</h2><form method="post"><input type="hidden" name="csrf" value="<?=gv_csrf()?>"><input type="hidden" name="action" value="password"><div class="form-grid"><label class="field">Current password<input type="password" name="old_password" autocomplete="current-password" required></label><label class="field">New password<input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label><label class="field">Confirm new password<input type="password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password" required></label></div><div class="form-actions"><button class="btn secondary" type="submit">Change password</button></div></form></section>
</section></div></div>
    <?php endif;?>

<?php elseif($view==='catalog'): ?>
    <?php if($isHome&&$catalog):
        $heroItems=[];foreach($catalog as $candidate)if(gv_image($candidate['backdrop_path']??null,'w1280')!==''){$heroItems[]=$candidate;if(count($heroItems)>=3)break;}
        if(!$heroItems)$heroItems=[$catalog[0]];
        $genreNames=[28=>'Action',12=>'Adventure',16=>'Animation',35=>'Comedy',80=>'Crime',99=>'Documentary',18=>'Drama',10751=>'Family',14=>'Fantasy',36=>'History',27=>'Horror',10402=>'Music',9648=>'Mystery',10749=>'Romance',878=>'Science fiction',53=>'Thriller',10752=>'War',37=>'Western'];
    ?>
    <div class="hero-carousel" id="gc-home-hero">
        <?php foreach($heroItems as $heroIndex=>$hero):
            $background=gv_image($hero['backdrop_path']??null,'original');
            $genres=[];foreach((array)($hero['genre_ids']??[]) as $genreId)if(is_int($genreId)&&isset($genreNames[$genreId])){$genres[]=$genreNames[$genreId];if(count($genres)>=2)break;}
        ?>
        <section data-movie="<?=(int)$hero['id']?>" class="hero hero-home hero-slide" <?=$heroIndex?'hidden':''?> aria-label="<?=gv_e(gv_title($hero))?>">
            <?php if($background!==''):?><img class="hero-art" src="<?=gv_e($background)?>" alt="" <?=$heroIndex?'loading="lazy"':'fetchpriority="high"'?>><?php endif;?>
            <div class="hero-body">
                <span class="featured-label">FEATURED MOVIE</span>
                <h1><?=gv_e(gv_title($hero))?></h1>
                <div class="title-meta"><?php if(gv_year($hero)!==''):?><span><?=gv_e(gv_year($hero))?></span><?php endif;?><?php foreach($genres as $genre):?><span class="meta-dot">·</span><span><?=gv_e($genre)?></span><?php endforeach;?></div>
                <?php if(!empty($hero['overview'])):?><p><?=gv_e(gv_text($hero['overview'],500))?></p><?php endif;?>
                <div class="btn-row">
                    <a class="btn hero-watch" href="<?=gv_link(['view'=>'watch','type'=>'movie','id'=>(int)$hero['id']])?>"><span aria-hidden="true">▶</span> Play Now</a>
                    <button type="button" class="btn secondary my-list-toggle" data-id="<?=(int)$hero['id']?>" data-type="movie" data-title="<?=gv_e(gv_title($hero))?>" data-year="<?=gv_e(gv_year($hero))?>" data-image="<?=gv_e(gv_image($hero['poster_path']??null))?>" aria-pressed="false">+ My List</button>
                    <a class="btn secondary hero-info" href="<?=gv_link(['view'=>'title','type'=>'movie','id'=>(int)$hero['id']])?>" aria-label="More info" title="More info">i</a>
                </div>
            </div>
        </section>
        <?php endforeach;?>
        <?php if(count($heroItems)>1):?><div class="hero-pagination" aria-label="Featured titles">
            <button type="button" id="hero-prev" aria-label="Previous featured movie">‹</button>
            <span id="gc-count" aria-live="polite">01 / <?=sprintf('%02d',count($heroItems))?></span>
            <button type="button" id="hero-next" aria-label="Next featured movie">›</button>
        </div><?php endif;?>
    </div>
    <?php endif;?>
    <?php if($isHome):?>
    <div id="gc-hub" data-base="<?=gv_e(gv_url())?>" data-enabled="<?=gv_e(implode(',',$homeEnabled))?>">
        <section class="shelf" id="gc-resume" hidden><div class="section-title"><h2>Continue Watching</h2><button class="view-all" type="button" aria-expanded="false">View all ›</button></div><div class="grid"></div></section>

    </div>
    <?php endif;?>
    <?php if($isHome&&$catalog):?>
    <section class="shelf movie-shelf"><div class="section-title"><h2>Popular Movies</h2><a class="view-all" href="<?=gv_link(['type'=>'movie'])?>">View all <span aria-hidden="true">›</span></a></div>
        <div class="grid"><?php foreach(array_slice($catalog,0,20) as $item)$posterCard($item,'movie');?></div>
    </section>
    <section class="shelf" id="gc-picks" hidden><div class="section-title"><h2>Picked for You</h2></div><div class="grid"></div></section>
    <section class="shelf series-shelf"><div class="section-title"><h2>Popular Series</h2><a class="view-all" href="<?=gv_link(['type'=>'tv'])?>">View all <span aria-hidden="true">›</span></a></div>
        <?php if($homeSeries):?><div class="grid"><?php foreach(array_slice($homeSeries,0,20) as $item)$posterCard($item,'tv');?></div><?php else:?><p class="muted"><?=gv_e($homeSeriesError?:'No popular series available.')?></p><?php endif;?>
    </section>
    <?php endif;?>
    <?php if($isHome):?>
        <?php if($configured):?>
        <?php gc_banner($ads,'rows');?>
        <div class="gc-fetch" data-feed="trending" data-heading="Trending Now"></div>
        <?php endif;?>
    <?php endif;?>
    <?php if(!$isHome&&$catalog):
        $pageQuery=$multiSearch?['q'=>$q]:['type'=>$type,'q'=>$q];
    ?>
        <div class="section-title catalog-title"><h1><?=$q!==''?'Search results for “'.gv_e($q).'”':($type==='tv'?'Series':'Movies')?></h1></div>
        <div class="grid catalog-grid"><?php foreach($catalog as $item)$posterCard($item,$multiSearch?(string)$item['media_type']:$type);?></div>
        <div class="pagination"><?php if($page>1):?><a class="btn secondary" href="<?=gv_link($pageQuery+['page'=>$page-1])?>">Previous</a><?php endif;?><span class="muted">Page <?=$page?> of <?=$totalPages?></span><?php if($page<$totalPages):?><a class="btn secondary" href="<?=gv_link($pageQuery+['page'=>$page+1])?>">Next</a><?php endif;?></div>
    <?php elseif($isHome&&$catalog):?><?php elseif(!$error):?><div class="card empty">No titles found. Try a different search.</div><?php else:?><div class="btn-row shelf"><a class="btn secondary" href="<?=gv_link(['view'=>'admin'])?>">Open Admin</a><a class="btn secondary" href="<?=gv_link()?>">Return to catalog</a></div><?php endif;?>

<?php elseif($view==='catalogs'):?>
    <div class="section-title catalog-title"><h1><?=gv_e($catalogAddonId?(($catalogGroups[$catalogAddonId]['addon']['menu_name']??'')?:($catalogGroups[$catalogAddonId]['addon']['name']??'Add-on catalogs')):'Add-on catalogs')?></h1></div>
    <div class="gc-addon-hub">
    <?php if(!$catalogAddonId||!empty($catalogGroups[$catalogAddonId]['info']['catalogs'])):?>
    <form class="gc-addon-toolbar" method="get" action="<?=gv_link()?>">
      <input type="hidden" name="view" value="catalogs"><input type="hidden" name="addon" value="<?=$catalogAddonId?>">
      <?php if($catalogAddonId):?><input aria-label="Search add-on" name="addon_q" type="search" maxlength="140" value="<?=gv_e($addonQuery)?>" placeholder="Search this add-on"><?php endif;?>
      <input aria-label="Filter categories" name="catalog_search" type="search" maxlength="140" value="<?=gv_e($catalogSearch)?>" placeholder="Filter categories">
      <select aria-label="Content type" name="kind"><option value="">All types</option><?php $kinds=[];foreach($catalogGroups as $g)foreach($g['info']['catalogs']??[] as $c)$kinds[$c['type']]=true;foreach(array_keys($kinds) as $k):?><option value="<?=gv_e($k)?>" <?=$catalogKind===$k?'selected':''?>><?=gv_e(gv_live_type((string)$k)?'Live TV':ucfirst($k))?></option><?php endforeach;?></select>
      <button class="btn">Search</button><a class="btn secondary" href="<?=gv_link(['view'=>'catalogs','addon'=>$catalogAddonId])?>">Reset</a>
    </form>
    <?php endif;if(!$catalogAddonId)$addonQuery='';?>
    <p id="gc-query-state" role="status" class="muted" <?=$addonQuery===''?'hidden':''?>>Searching catalogs…</p>
    <?php $visibleCatalogs=0;foreach($catalogGroups as $addonId=>$group):
        $info=$group['info'];$matches=[];
        foreach($info['catalogs']??[] as $cat){
            if($catalogKind!==''&&$cat['type']!==$catalogKind)continue;
            if($catalogSearch!==''&&stripos($cat['name'].' '.$group['addon']['name'],$catalogSearch)===false)continue;
            if($addonQuery!==''&&!in_array('search',array_column($cat['extras']??[],'name'),true))continue;
            $matches[]=$cat;
        }
        if(!$matches&&($catalogKind!==''||$catalogSearch!==''))continue;
    ?>
    <section class="catalog-group">
        <div class="section-title"><h2><?=gv_e($group['addon']['name'])?></h2><span class="muted small"><?=!$matches&&!empty($info['hasStream'])?'Stream provider':count($matches).' catalogs'?></span></div>
        <?php if($matches):?><nav class="gc-addon-tabs" aria-label="Categories">
            <?php foreach($matches as $cat):?><a href="#gc-cat-<?=$addonId?>-<?=gv_e($cat['key'])?>"><?=gv_e($cat['name'])?><?php if(gv_catalog_only($info)&&in_array($cat['type'],['movie','series'],true)):?> · <?=$cat['type']==='movie'?'Movies':'Series'?><?php endif;?></a><?php endforeach;?>
        </nav>
        <?php foreach($matches as $cat):$visibleCatalogs++;$open=gv_url(['view'=>'addon_catalog','addon'=>$addonId,'catalog'=>$cat['key'],'extra'=>$addonQuery!==''?['search'=>$addonQuery]:[]]);?>
        <section class="gc-addon-shelf" data-daily="<?=str_starts_with($cat['id'],'top-streaming-random')?1:0?>" id="gc-cat-<?=$addonId?>-<?=gv_e($cat['key'])?>" data-feed="<?=gv_link(['view'=>'addon_feed','addon'=>$addonId,'catalog'=>$cat['key'],'addon_q'=>$addonQuery])?>">
          <div class="gc-addon-heading"><h3><?=gv_e($cat['name'])?><?php if(gv_catalog_only($info)&&in_array($cat['type'],['movie','series'],true)):?> · <?=$cat['type']==='movie'?'Movies':'Series'?><?php endif;?></h3><a class="view-all" href="<?=gv_e($open)?>">View all ›</a></div>
          <div class="gc-addon-rail" aria-live="polite"><p class="muted">Loading catalog…</p></div>
        </section><?php endforeach;?>
        <?php elseif($admin&&(!empty($info['configurationRequired'])||!empty($info['error']))):?><p class="muted"><?=gv_e($info['error']?:'Configure the add-on and save its generated manifest URL.')?></p>
        <?php elseif(empty($info['catalogs'])&&!empty($info['hasStream'])):
            $options=$info['mediaTypes'];if(in_array('anime',$options,true))$options=array_unique(array_merge(['anime'],$options));?>
        <?php if(array_intersect(['movie','series'],$options)):?><p class="muted">Available in matching movie and series searches. You can also open a provider ID directly.</p><?php endif;?>
        <form class="gc-addon-toolbar" method="get" action="<?=gv_link()?>">
          <input type="hidden" name="view" value="addon_title"><input type="hidden" name="addon" value="<?=$addonId?>">
          <select name="native_type" aria-label="Media type"><?php foreach($options as $opt):?><option value="<?=gv_e($opt)?>"><?=gv_e(gv_live_type($opt)?'Live TV':ucfirst($opt))?></option><?php endforeach;?></select>
          <input name="meta" required maxlength="512" aria-label="Provider ID" placeholder="<?=in_array('anime',$options,true)?'e.g. kitsu:123':'Provider ID'?>">
          <button class="btn">Open ID</button>
        </form>
        <?php else:?><p class="muted">No catalog resources declared.</p><?php endif;?>
    </section>
    <?php endforeach;?>
    <?php if(!$catalogGroups&&!$error):?><div class="card empty">No enabled add-ons. Add one in Admin.</div>
    <?php elseif(!$visibleCatalogs&&($catalogSearch!==''||$catalogKind!=='')):?><div class="card empty">No catalogs match your filter.</div><?php endif;?>

    </div>
    <script nonce="<?=gv_e($nonce)?>">
    (()=>{const shelves=[...document.querySelectorAll('.gc-addon-shelf')],queue=[];
    const state=document.getElementById('gc-query-state'),searching=!state.hidden;
    let active=0,done=0,hits=0,errors=0;
    function summary(){
        if(!searching)return;
        state.textContent=done<shelves.length?'Searching catalogs… '+done+' / '+shelves.length:
            (hits?hits+' catalogs with results':'No results')+(errors?' · '+errors+' unavailable':'');
    }
    function pump(){while(active<2&&queue.length){const shelf=queue.shift();active++;load(shelf).finally(()=>{active--;done++;summary();pump();});}}
    async function load(shelf){const rail=shelf.querySelector('.gc-addon-rail');try{const r=await fetch(shelf.dataset.feed,{credentials:'same-origin'});if(!r.ok)throw Error();const d=await r.json();rail.replaceChildren();if(!d.tiles?.length){if(searching&&!d.required){shelf.hidden=true;document.querySelector('a[href="#'+shelf.id+'"]')?.setAttribute('hidden','');return;}rail.textContent=d.required?'Choose filters using View all.':'No items currently available.';return;}hits++;for(const t of d.tiles){const a=document.createElement('a');a.className='gc-addon-item';a.href=t.url;const art=document.createElement('div');art.className='gc-addon-art';const fallback=document.createElement('span');fallback.textContent=t.title;art.append(fallback);if(t.poster){const img=document.createElement('img');img.loading='lazy';img.referrerPolicy='no-referrer';img.alt='';img.src=t.poster;img.addEventListener('error',()=>img.remove());art.append(img);}const title=document.createElement('strong');title.textContent=t.title;a.append(art,title);if(t.year){const meta=document.createElement('small');meta.textContent=t.year;a.append(meta);}rail.append(a);}}catch(e){errors++;rail.textContent='Catalog unavailable. Open View all to retry.';}}
    let catalogDay=new Date().toISOString().slice(0,10);
    function checkRotation(){
        if(document.hidden||searching)return;
        const today=new Date().toISOString().slice(0,10);if(today===catalogDay)return;
        catalogDay=today;
        for(const shelf of shelves)if(shelf.dataset.daily==='1'&&shelf.querySelector('.gc-addon-item')&&!queue.includes(shelf))queue.push(shelf);
        pump();
    }
    if(shelves.some(s=>s.dataset.daily==='1')){
        setInterval(checkRotation,60000);document.addEventListener('visibilitychange',checkRotation);
        window.addEventListener('pageshow',checkRotation);
    }
    summary();if(!searching&&'IntersectionObserver' in window){const observer=new IntersectionObserver(entries=>{for(const e of entries)if(e.isIntersecting){observer.unobserve(e.target);queue.push(e.target);}pump();},{rootMargin:'250px'});shelves.forEach(s=>observer.observe(s));}else{queue.push(...shelves);pump();}})();
    </script>

<?php elseif($view==='addon_catalog'):?>
    <?php if($selectedCatalog):[$catalogAddon,$descriptor]=$selectedCatalog;?>
    <div class="section-title catalog-title"><div><div class="muted small"><?=gv_e($catalogAddon['name'])?></div><h1><?=gv_e($descriptor['name'])?></h1></div><a class="view-all" href="<?=gv_link(['view'=>'catalogs'])?>">All catalogs <span aria-hidden="true">›</span></a></div>
    <?php $visibleExtras=array_values(array_filter($descriptor['extras']??[],static fn($e)=>$e['name']!=='skip'));?>
    <?php if($visibleExtras):?><form class="catalog-filter" method="get" action="<?=gv_link()?>">
        <input type="hidden" name="view" value="addon_catalog"><input type="hidden" name="addon" value="<?=$catalogAddonId?>"><input type="hidden" name="catalog" value="<?=gv_e($catalogKey)?>">
        <?php foreach($visibleExtras as $extra):$field=$extra['name'];$value=$catalogFilter[$field]??'';?>
        <label class="field"><?=gv_e(ucfirst(str_replace('_',' ',$field)))?>
            <?php if($extra['options']):?><select name="extra[<?=gv_e($field)?>]" <?=$extra['required']?'required':''?>><option value=""><?=$extra['required']?'Choose…':'All'?></option><?php foreach($extra['options'] as $opt):?><option value="<?=gv_e($opt)?>" <?=$value===(string)$opt?'selected':''?>><?=gv_e($opt)?></option><?php endforeach;?></select>
            <?php else:?><input type="<?=$field==='search'?'search':($field==='date'?'date':'text')?>" name="extra[<?=gv_e($field)?>]" value="<?=gv_e($value)?>" maxlength="250" <?=$extra['required']?'required':''?>><?php endif;?>
        </label>
        <?php endforeach;?><button class="btn" type="submit">Apply</button>
    </form><?php endif;?>
    <?php if($catalogMissing):?><div class="card empty">Choose the required catalog filters to browse titles.</div>
    <?php elseif($catalogTiles):?><div class="grid catalog-grid">
        <?php foreach($catalogTiles as $tile):
            $target=gv_native_target($catalogAddonId,$tile['native_type']??$descriptor['type'],$tile['id'],$catalogKey,$catalogFilter);
        ?><a class="poster-card" href="<?=gv_link($target)?>"><div class="poster-image"><?php if($tile['poster']!==''):?><img loading="lazy" referrerpolicy="no-referrer" src="<?=gv_e($tile['poster'])?>" alt="<?=gv_e($tile['title'])?>"><?php else:?><span class="no-poster"><?=gv_e($tile['title'])?></span><?php endif;?></div><span class="poster-title"><?=gv_e($tile['title'])?></span><span class="poster-year"><?=gv_e($tile['year']?:(gv_live_type($descriptor['type'])?'Live TV':ucfirst($tile['native_type']??$descriptor['type'])))?></span></a><?php endforeach;?>
    </div><?php elseif(!$error):?><div class="card empty">No titles returned by this catalog.</div><?php endif;?>
    <?php if($catalogCanSkip&&!$catalogMissing&&!$error):
        $navFilter=$catalogFilter;unset($navFilter['skip']);
        $navQuery=['view'=>'addon_catalog','addon'=>$catalogAddonId,'catalog'=>$catalogKey,'extra'=>$navFilter];
    ?><div class="pagination">
        <?php if($catalogSkip>0):?><a class="btn secondary" href="<?=gv_link($navQuery+['skip'=>max(0,$catalogSkip-$catalogStep),'step'=>$catalogStep])?>">Previous</a><?php endif;?>
        <?php if($catalogCount>0&&$catalogSkip+$catalogCount<=50000):?><a class="btn" href="<?=gv_link($navQuery+['skip'=>$catalogSkip+$catalogCount,'step'=>min(1000,$catalogCount)])?>">More titles</a><?php endif;?>
    </div><?php endif;?>
    <?php else:?><a class="btn secondary" href="<?=gv_link(['view'=>'catalogs'])?>">Back to add-on catalogs</a><?php endif;?>

<?php elseif($view==='addon_title'):?>
    <?php if($details&&!$error):?><div class="section-title catalog-title"><h1><?=gv_e(gv_title($details))?></h1></div>
    <?php if($nativeVideos):?><section class="card gc-episodes" id="gc-episodes" aria-labelledby="gc-episodes-title">
    <div class="gc-episodes-header"><h2 id="gc-episodes-title"><?=$liveChannel?'Choose a stream':'Choose an episode'?></h2></div>
    <div class="gc-episode-list"><?php $gcNativeNumber=0;foreach($nativeVideos as $vid=>$name):$gcNativeNumber++;?>
        <a class="gc-episode-row" href="<?=gv_link(array_replace($nativeTarget,['view'=>'watch','video'=>(string)$vid]))?>" aria-label="<?=gv_e('Play '.$name)?>">
            <span class="gc-episode-number"><?=gv_e(sprintf('%02d',$gcNativeNumber))?></span>
            <div class="gc-episode-body"><h3 class="gc-episode-title"><?=gv_e($name)?></h3></div>
            <span class="gc-episode-play" aria-hidden="true"></span>
        </a>
    <?php endforeach;?></div></section><?php endif;?><?php endif;?>
    <a class="btn secondary" href="<?=gv_link($nativeBack)?>">Back to category</a>

<?php elseif($view==='list'):?>
    <div class="section-title catalog-title"><h1>My List</h1></div>
    <div class="grid catalog-grid" id="my-list-grid" data-base="<?=gv_e(gv_url())?>"></div>
    <p class="muted" id="my-list-empty">Save movies and series to find them here.</p>

<?php elseif($view==='title'&&$details):?>
    <?php $bg=gv_image($details['backdrop_path']??null,'original');?>
    <section class="hero gc-feature"><?php if($bg!==''):?><img class="hero-art" src="<?=gv_e($bg)?>" alt=""><?php endif;?><div class="hero-body"><div class="gc-label"><?=$type==='tv'?'Series':'Movie'?></div><div class="title-meta"><span><?=gv_e(gv_year($details))?></span><?php if(!empty($details['vote_average'])):?><span>★ <?=gv_e(number_format((float)$details['vote_average'],1))?></span><?php endif;?></div><h1><?=gv_e(gv_title($details))?></h1><div class="genres"><?php foreach((array)($details['genres']??[]) as $g):if(is_array($g)):?><span class="chip"><?=gv_e($g['name']??'')?></span><?php endif;endforeach;?></div><p><?=gv_e(gv_text($details['overview']??'',1200))?></p><div class="btn-row"><?php if(($type==='movie'||$selectedEpisode)&&$error===''):?><a class="btn hero-watch" href="<?=gv_link(['view'=>'watch','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode])?>"><span class="gc-triangle" aria-hidden="true"></span> Watch now</a><?php endif;?><button type="button" class="btn secondary my-list-toggle" data-id="<?=$id?>" data-type="<?=gv_e($type)?>" data-title="<?=gv_e(gv_title($details))?>" data-year="<?=gv_e(gv_year($details))?>" data-image="<?=gv_e(gv_image($details['poster_path']??null))?>" aria-pressed="false">+ My List</button><a class="btn secondary" href="<?=gv_link(['type'=>$type])?>">Back to catalog</a></div></div></section>
    <?php if($type==='tv'&&$seasons):?>
    <section class="card gc-episodes" id="gc-episodes" aria-labelledby="gc-episodes-title">
        <div class="gc-episodes-header">
            <h2 id="gc-episodes-title">Episodes</h2>
            <form class="gc-episode-season-form" method="get" action="<?=gv_link()?>#gc-episodes">
                <input type="hidden" name="view" value="title"><input type="hidden" name="type" value="tv"><input type="hidden" name="id" value="<?=$id?>">
                <div class="gc-episode-season"><select id="gc-season-select" name="season" aria-label="Choose season">
                <?php foreach($seasons as $s):$n=(int)$s['season_number'];?><option value="<?=$n?>" <?=$n===$season?'selected':''?>><?=gv_e($s['name']??($n===0?'Specials':'Season '.$n))?></option><?php endforeach;?>
                </select></div>
                <noscript><button class="btn secondary" type="submit">Go</button></noscript>
            </form>
        </div>
        <div class="gc-episode-list">
        <?php $gcEpisodeRendered=0;foreach($episodes as $ep):if(!is_array($ep))continue;$n=(int)($ep['episode_number']??0);if($n<1)continue;$gcEpisodeRendered++;$still=gv_image($ep['still_path']??null,'w300');$epTitle=gv_text($ep['name']??'Episode',220)?:'Episode';$epOverview=gv_text($ep['overview']??'',400);?>
            <a class="gc-episode-row<?=$n===$episode?' is-selected':''?><?=$still!==''?' has-art':''?>" href="<?=gv_link(['view'=>'watch','type'=>'tv','id'=>$id,'season'=>$season,'episode'=>$n])?>" <?=$n===$episode?'aria-current="true"':''?> aria-label="<?=gv_e('Play episode '.$n.': '.$epTitle)?>">
                <span class="gc-episode-number"><?=gv_e(sprintf('%02d',$n))?></span>
                <?php if($still!==''):?><img class="gc-episode-art" loading="lazy" src="<?=gv_e($still)?>" alt=""><?php endif;?>
                <div class="gc-episode-body">
                    <h3 class="gc-episode-title"><?=gv_e($epTitle)?></h3>
                    <?php if($n===$episode):?><span class="gc-episode-selected">Selected episode</span><?php endif;?>
                    <?php if($epOverview!==''):?><p class="gc-episode-description"><?=gv_e($epOverview)?></p><?php endif;?>
                </div>
                <span class="gc-episode-play" aria-hidden="true"></span>
            </a>
        <?php endforeach;if(!$gcEpisodeRendered):?><p class="gc-episode-empty">No episodes available for this season.</p><?php endif;?>
        </div>
    </section><?php endif;?>

<?php elseif($view==='watch'):?>
    <?php if($liveChannel):?>
    <style nonce="<?=gv_e($nonce)?>">
    #gc-player-frame #gc-embed-ui :is(#gc-embed-back,#gc-embed-forward,#gc-embed-time,#gc-embed-progress,#gc-embed-speed-row,#gc-embed-runtime),
    #player-back,#player-forward,.player-setting:has(#player-speed){display:none!important}
    #gc-embed-ui .gc-live-label{background:#b61935;color:white;border-radius:4px;padding:3px 8px;font:bold 12px/1.3 Arial;letter-spacing:1px}
    </style>
    <?php endif;$playerControls=static function():void{?>
    <div class="player-toolbar">
        <label class="player-setting">Playback engine<select id="player-engine"><option value="auto">Auto detect</option><option value="native">Native / direct video</option><option value="hls">HLS (.m3u8)</option><option value="dash">MPEG-DASH (.mpd)</option><option value="ts">MPEG-TS (.ts / .m2ts)</option><option value="flv">FLV (.flv)</option></select></label>
        <button type="button" id="player-retry" class="btn secondary" disabled>Retry</button>
        <button type="button" id="player-back" class="btn secondary" disabled>−10s</button>
        <button type="button" id="player-forward" class="btn secondary" disabled>+10s</button>
        <label class="player-setting">Speed<select id="player-speed"><option value="0.5">0.5×</option><option value="0.75">0.75×</option><option value="1" selected>1×</option><option value="1.25">1.25×</option><option value="1.5">1.5×</option><option value="2">2×</option></select></label>
        <label class="check player-setting"><input type="checkbox" id="player-auto-failover" checked>Auto switch sources</label>
    </div>
    <?php };?>
    <?php if(!$playerOnly&&$details):?><div class="section-title"><h1 id="gc-watch-title"><?=gv_e(gv_title($details))?></h1><div class="btn-row"><a class="btn secondary" href="<?=$nativeRoute?gv_link(array_replace($nativeTarget,['view'=>'watch','video'=>$nativeVideo,'player_only'=>'1'])):gv_player_link($type,$id,$season,$episode)?>">Open fullscreen player</a><a id="gc-watch-back" class="btn secondary" href="<?=$nativeRoute?gv_link(count($nativeVideos)>1?$nativeTarget:$nativeBack):gv_link(['view'=>'title','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode])?>"><?=$nativeRoute?(count($nativeVideos)>1?(gv_live_type($nativeType)?'Back to streams':'Back to episodes'):'Back to category'):'Back to title'?></a></div></div>
    <?php if(!$nativeRoute&&$type==='tv'):?><p class="muted" id="gc-watch-episode">Season <?=$season?> · Episode <?=$episode?> <?=gv_e($selectedEpisode['name']??'')?></p><?php endif;?><?php endif;?>
    <?php
        $watchQuery=$nativeRoute?array_replace($nativeTarget,['view'=>'watch']+($nativeVideo!==''?['video'=>$nativeVideo]:[])):['view'=>'watch','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode];
        if($playerOnly)$watchQuery['player_only']='1';
        $sourceQuery=$watchQuery+['gc_sources'=>'1'];
        $resumeQuery=($_GET['resume']??'')==='1'?['resume'=>'1']:[];
        $debugQuery=($_GET['gc_debug']??'')==='1'?['gc_debug'=>'1']:[];
        $stableQuery=$watchQuery+['gc_async'=>'0']+$resumeQuery+$debugQuery;
        $retryQuery=$watchQuery+['full_search'=>'1']+$resumeQuery+$debugQuery;
    ?>
    <?php if($watchShell&&!$error):?><noscript><p class="muted">JavaScript is required for the player. <a href="<?=gv_link($stableQuery)?>">Open the standard playback page</a>.</p></noscript><?php endif;?>
    <?php if(($streams||$watchShell)&&!$error):?><div class="layout <?=$playerOnly?'standalone-layout':''?> <?=$nativeRoute?'native-layout':''?>"><section class="playback-area"><div class="player<?=$watchShell?' gc-source-searching':''?>" id="gc-player-frame" data-live="<?=$liveChannel?'1':'0'?>"  tabindex="0" <?php if($watchShell):?>data-source-url="<?=gv_link($sourceQuery)?>" data-stable-url="<?=gv_link($stableQuery)?>"<?php endif;?> <?php if($browserWatch):?>data-retry-url="<?=gv_link($retryQuery)?>" data-full-search="<?=$fullSearch?'1':'0'?>"<?php endif;?>
    data-base="<?=gv_e(gv_url())?>" data-addon="<?=(int)($nativeRoute?$catalogAddonId:0)?>"
    data-runtime-check="<?=$browserWatch&&!$nativeRoute&&$type==='movie'?'1':'0'?>" data-expected-runtime="<?=!$nativeRoute&&$type==='movie'?(int)round((gv_content_runtime($details['runtime']??null)??0)*60):0?>" data-release-year="<?=!$nativeRoute&&$type==='movie'?gv_content_year($details['release_date']??null):0?>"
    data-key="<?=gv_e($nativeRoute?'native:'.$catalogAddonId.':'.hash('sha256',json_encode([$nativeType,$nativeMetaId,$playId],JSON_INVALID_UTF8_SUBSTITUTE)):$type.':'.$id.($type==='tv'?':'.$season.':'.$episode:''))?>"
    data-watch="<?=gv_link($nativeRoute?array_replace($nativeTarget,['view'=>'watch','video'=>$playId]):['view'=>'watch','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode])?>"
    data-name="<?=gv_e(gv_title($details))?>" data-episode="<?=gv_e($nativeRoute?($episodeTitle??''):($type==='tv'?'S'.$season.' E'.$episode:''))?>"
    data-genres="<?=gv_e(implode(',',array_map('intval',array_column((array)($details['genres']??[]),'id'))))?>"
    data-image="<?=gv_e($nativeRoute?($watchShell?$nativeCachedPoster:gv_text($meta['background']??$meta['poster']??'',2048)):(gv_image($selectedEpisode['still_path']??$details['backdrop_path']??null,'w780')?:gv_image($details['poster_path']??null)))?>" aria-label="Video player"><span id="gc-page-media-title" hidden><?=gv_e($mediaTitle??gv_title($details))?></span><video id="video" <?=!$canCast?'disableremoteplayback x-webkit-airplay="deny"':''?> controlslist="<?=!$canDownload?'nodownload':''?> <?=!$canCast?'noremoteplayback':''?>" controls playsinline webkit-playsinline preload="auto" referrerpolicy="no-referrer"<?php if(($poster=gv_image($details['backdrop_path']??null,'w1280'))!==''):?> poster="<?=gv_e($poster)?>"<?php endif;?>></video>
<?php if($ads['player']):?>
<div id="gc-commercial" hidden>
<video playsinline preload="none" disablepictureinpicture disableremoteplayback></video>
<div class="gc-ad-tools"><span>Advertisement</span><a target="_blank" rel="noopener noreferrer sponsored" hidden>Learn more</a><button type="button" class="btn secondary" id="gc-ad-audio">Unmute</button><button type="button" class="btn secondary" id="gc-ad-skip">Skip ad</button></div>
</div>
<?php if($ads['pause']):?><div id="gc-pause-ad" hidden><?php gc_banner(array_replace($ads,['web'=>1]),'pause');?><button type="button" class="btn secondary">Resume</button></div><?php endif;?>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
 const cfg=<?=json_encode(array_intersect_key($ads,array_flip(['pre','mid','post','interval','skip','mp4','vast','target'])),JSON_HEX_TAG|JSON_HEX_AMP)?>;
 const box=document.getElementById('gc-commercial'),spot=box.querySelector('video'),content=document.getElementById('video'),frame=content.parentElement;
 const skip=document.getElementById('gc-ad-skip'),sound=document.getElementById('gc-ad-audio'),link=box.querySelector('a'),paused=document.getElementById('gc-pause-ad');
 let busy=false,first=true,next=cfg.interval*60,elapsed=0,last=0,pauseTimer,timeout,events={},sent=new Set(),roll=0,request;
 const secure=value=>{try{const u=new URL(value);return u.protocol==='https:'&&!u.username&&!u.password?u.href:''}catch{return ''}};
 const expand=url=>url.replace(/\[(?:CACHEBUSTING|CACHEBUSTER)\]|%%CACHEBUSTER%%/gi,()=>String(Math.floor(10000000+Math.random()*90000000)));
 const track=event=>{
    if(sent.has(event))return;sent.add(event);
    for(const url of events[event]||[])fetch(expand(url),{mode:'no-cors',credentials:'omit',keepalive:true,referrerPolicy:'no-referrer'}).catch(()=>{});
 };
 async function vast(url,signal){
    const tags=Object.create(null);
    for(let i=0;i<4;i++){
        const res=await fetch(expand(url),{signal,credentials:'omit',referrerPolicy:'no-referrer'});
        if(!res.ok)break;
        const body=await res.text();if(body.length>1048576||/<!DOCTYPE/i.test(body))break;
        const xml=new DOMParser().parseFromString(body,'application/xml');
        const nodes=(name,root=xml)=>Array.from(root.getElementsByTagNameNS('*',name));
        const addr=n=>secure(n?.textContent.trim());
        const ad=nodes('Ad')[0];if(!ad)break;
        const add=(event,n)=>{const u=addr(n);if(u)(tags[event]??=[]).push(u)};
        nodes('Impression',ad).forEach(n=>add('impression',n));
        nodes('ClickTracking',ad).forEach(n=>add('click',n));
        nodes('Tracking',ad).forEach(n=>add(n.getAttribute('event'),n));
        const wrapper=addr(nodes('VASTAdTagURI',ad)[0]);if(wrapper){url=wrapper;continue;}
        const linear=nodes('Linear',ad)[0];if(!linear)break;
        const file=nodes('MediaFile',linear).find(n=>n.getAttribute('type')==='video/mp4'&&addr(n)&&!n.getAttribute('apiFramework'));
        if(file)return {url:addr(file),target:addr(nodes('ClickThrough',linear)[0]),tags};
    }
    return null;
 }
 function hidePause(){clearTimeout(pauseTimer);if(paused)paused.hidden=true}
 function resume(){content.play().catch(()=>{})}
 function finish(event){
    if(!busy)return;
    if(event)track(event);
    const again=box.dataset.position!=='post';
    busy=false;request.abort();clearTimeout(timeout);box.hidden=true;spot.pause();spot.removeAttribute('src');spot.load();
    if(again&&!content.ended)resume();
 }
 function watchdog(){clearTimeout(timeout);timeout=setTimeout(()=>finish(),12000)}
 function play(data){
    events=data.tags||{};sent.clear();const target=data.target||cfg.target;
    link.hidden=!target;if(target)link.href=target;
    sound.textContent='Unmute';spot.muted=true;spot.src=data.url;
    skip.disabled=cfg.skip>0;skip.textContent=cfg.skip?'Skip in '+cfg.skip+'s':'Skip ad';
    const id=roll;spot.play().catch(()=>{if(id===roll&&busy&&spot.error===null)finish()});
 }
 async function start(position){
    if(busy||frame.dataset.gcCasting==='1')return;
    const id=++roll;busy=true;hidePause();content.pause();box.dataset.position=position;box.hidden=false;
    link.hidden=true;skip.disabled=true;skip.textContent='Loading…';events={};request=new AbortController();watchdog();
    let data=null;
    if(cfg.vast){
        const cancel=setTimeout(()=>request.abort(),4500);
        try{data=await vast(cfg.vast,request.signal)}catch{}finally{clearTimeout(cancel)}
    }
    if(!busy||id!==roll)return;
    if(data||cfg.mp4)play(data||{url:cfg.mp4});else finish();
 }
 spot.addEventListener('stalled',()=>{if(busy)watchdog()},{once:true});
 spot.onplaying=()=>{if(busy){track('impression');track('start');watchdog()}};
 spot.ontimeupdate=()=>{
    if(!busy||!spot.currentTime||spot.paused)return;watchdog();
    const left=Math.max(0,Math.ceil(cfg.skip-spot.currentTime));skip.disabled=left>0;skip.textContent=left?'Skip in '+left+'s':'Skip ad';
    ['firstQuartile','midpoint','thirdQuartile'].forEach((e,i)=>{if(spot.currentTime/spot.duration>=(i+1)/4)track(e)});
 };
 spot.onerror=()=>{if(!busy)return;if(cfg.mp4&&spot.src!==new URL(cfg.mp4).href){watchdog();play({url:cfg.mp4})}else finish()};
 spot.onended=()=>finish('complete');skip.onclick=()=>finish('skip');link.onclick=()=>track('click');
 sound.onclick=()=>{spot.muted=!spot.muted;sound.textContent=spot.muted?'Unmute':'Mute'};
 box.addEventListener('click',e=>e.stopPropagation());
 if(paused){paused.addEventListener('click',e=>e.stopPropagation());paused.querySelector('button').onclick=()=>{hidePause();resume()}}
 content.addEventListener('play',()=>{hidePause();if(busy)content.pause()});
 content.addEventListener('playing',()=>{
    hidePause();last=content.currentTime;
    if(first){first=false;if(cfg.pre)void start('pre')}
 });
 content.addEventListener('timeupdate',()=>{
    const now=content.currentTime,delta=now-last;last=now;
    if(busy||content.paused||content.seeking||delta<=0||delta>3)return;
    elapsed+=delta;
    if(cfg.mid&&elapsed>=next){next+=cfg.interval*60;void start('mid')}
 });
 content.addEventListener('ended',()=>{hidePause();if(cfg.post)void start('post')});
 content.addEventListener('pause',()=>{
    hidePause();if(!paused||busy||first)return;
    pauseTimer=setTimeout(()=>{if(!busy&&content.paused&&!content.ended&&content.readyState>=2&&frame.dataset.gcCasting!=='1')paused.hidden=false},600);
 });
})();
</script>
<?php endif;?>
<div id="gc-embed-ui" class="gc-embed-ui" hidden>
    <div class="gc-embed-brand">
        <a class="gc-return" aria-label="Back to title" href="<?=$nativeRoute?gv_link(count($nativeVideos)>1?$nativeTarget:$nativeBack):gv_link(['view'=>'title','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode])?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M15 5 8 12l7 7"/></svg></a>
        <?php gv_brand_logo($site,true);?>
        <time id="gc-embed-clock"></time>
    </div>
    <div id="gc-transport" hidden>
            <button type="button" id="gc-embed-back" title="Back ten seconds" aria-label="Back ten seconds"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path  d="M7 5a9 9 0 1 1-3.7 5M7 1v5h5"/><text x="12" y="15.8" stroke="none" fill="currentColor" text-anchor="middle" font-size="8" font-weight="600">10</text></svg></button>
            <button type="button" id="gc-embed-play" class="gc-embed-play" title="Play" aria-label="Play"><svg class="gc-play-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M6 2 L24 12 L6 22 Z"/></svg><svg class="gc-pause-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M5 3 H10 V21 H5 Z M14 3 H19 V21 H14 Z"/></svg></button>
            <button type="button" id="gc-embed-forward" title="Forward ten seconds" aria-label="Forward ten seconds"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path transform="translate(24 0) scale(-1 1)" d="M7 5a9 9 0 1 1-3.7 5M7 1v5h5"/><text x="12" y="15.8" stroke="none" fill="currentColor" text-anchor="middle" font-size="8" font-weight="600">10</text></svg></button>
    </div>
    <?php
        $gcInfo=[];
        $gcDate=gv_text($details['release_date']??$details['first_air_date']??$details['year']??$details['releaseInfo']??'');
        if(preg_match('/^[0-9]{4}/',$gcDate,$gcYear))$gcInfo[]=$gcYear[0];
        $gcGenre=$details['genres'][0]??'';
        $gcGenre=gv_text(is_array($gcGenre)?($gcGenre['name']??''):$gcGenre);
        if($gcGenre!=='')$gcInfo[]=$gcGenre;
        $gcNowPoster=$nativeRoute?($watchShell?$nativeCachedPoster:gv_catalog_poster($meta['poster']??'')):gv_image($details['poster_path']??null,'w185');
    ?>
    <div class="gc-now">
        <?php if($gcNowPoster!==''):?><img class="gc-now-poster" src="<?=gv_e($gcNowPoster)?>" width="64" height="96" decoding="async" referrerpolicy="no-referrer" alt=""><?php endif;?>
        <div class="gc-now-copy">
        <div class="gc-kicker">Now playing</div>
        <div class="gc-title"><?=gv_e($mediaTitle??gv_title($details))?></div>
        <div class="gc-facts"><?php foreach($gcInfo as $fact):?><span data-gc-fact><?=gv_e($fact)?></span><?php endforeach;?><span id="gc-embed-runtime" hidden></span><b id="gc-embed-resolution" hidden></b><b id="gc-embed-hdr" hidden>HDR</b></div>
        </div>
    </div>
    <div id="gc-embed-cast-state" role="status" aria-live="polite" hidden></div>
    <div id="gc-embed-center" class="gc-embed-center">
        <div id="gc-embed-spinner" class="gc-embed-spinner" aria-hidden="true">
            <svg class="gc-embed-wheel-track" viewBox="0 0 120 120" fill="none" focusable="false">
                <defs><linearGradient id="gc-embed-ring-gradient" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#9333ea"/><stop offset="100%" stop-color="#dab6ff"/></linearGradient></defs>
                <circle cx="60" cy="60" r="58.5" stroke="#ffffff" stroke-opacity=".15" stroke-width="1.7"/>
                <circle class="gc-embed-wheel-arc" cx="60" cy="60" r="58.5" pathLength="100" stroke="url(#gc-embed-ring-gradient)" stroke-width="2" stroke-linecap="round" stroke-dasharray="25 75"/>
            </svg>
            <span class="gc-embed-wheel-number"><strong id="gc-embed-wheel-count"><?=count($streams)?sprintf('01 / %02d',count($streams)):'…'?></strong><small id="gc-embed-wheel-label"><?=count($streams)?'Connecting to source':'Finding sources'?></small></span>
        </div>
        <span id="gc-embed-message" class="gc-embed-message">Loading video…</span>
        <button type="button" id="gc-embed-action" hidden>Play</button>
    </div>
    <div id="gc-embed-chrome" class="gc-embed-chrome">
        <input type="range" min="0" max="1000" value="0" step="1" id="gc-embed-progress" class="gc-embed-progress" aria-label="Playback position" disabled>
        <div class="gc-embed-row">
            <button type="button" id="gc-embed-mute" title="Mute" aria-label="Mute"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M3 9h4l5-4v14l-5-4H3Z"/><path class="sound" d="M15.5 8a6 6 0 0 1 0 8M18.5 5a10 10 0 0 1 0 14"/><path class="silent" d="m16 10 5 5m0-5-5 5"/></svg></button>
            <input type="range" id="gc-embed-volume" class="gc-embed-volume" min="0" max="1" step=".05" value="1" aria-label="Volume">
            <?php if($liveChannel):?><span class="gc-live-label">LIVE</span><?php endif;?>
            <span class="gc-embed-time" id="gc-embed-time">0:00 / 0:00</span>
            <span class="gc-embed-spacer"></span>
            <button type="button" id="gc-embed-source-button" class="gc-embed-track-button" title="Change source language" aria-label="Change source language" aria-expanded="false" aria-controls="gc-embed-settings"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9.5"/><ellipse cx="12" cy="12" rx="4" ry="9.5"/><path d="M3 9h18M3 15h18"/></svg></button>
            <button type="button" id="gc-embed-audio-button" class="gc-embed-track-button" title="Audio tracks" aria-label="Audio tracks" aria-expanded="false" aria-controls="gc-embed-settings"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M2 11v2m4-6v10m4-14v18m4-14v10m4-12v14m4-9v4"/></svg></button>
            <button type="button" id="gc-embed-captions-button" class="gc-embed-track-button" title="Subtitles" aria-label="Subtitles" aria-expanded="false" aria-controls="gc-embed-settings"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><rect x="1.5" y="4" width="21" height="16" rx="3"/><path d="M10 10a2.8 3 0 1 0 0 4m8-4a2.8 3 0 1 0 0 4"/></svg></button>
            <button type="button" id="gc-embed-settings-button" title="Playback settings" aria-label="Playback settings" aria-expanded="false" aria-controls="gc-embed-settings"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M10 2h4l.6 2.5 2 .9L19 4.1l2 3.5-1.8 1.8.3 2.4 2.5 1-1 4-2.6-.1-1.6 1.8.4 2.4-3.8 1.1-1.4-2-1.4 2-3.8-1.1.4-2.4-1.6-1.8-2.6.1-1-4 2.5-1 .3-2.4L3 7.6l2-3.5 2.4 1.3 2-.9Z"/><circle cx="12" cy="12" r="3.4"/></svg></button>
            <button type="button" id="gc-embed-download" title="Download current video" aria-label="Download current video"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M12 2v13m-5-5 5 5 5-5M3 15v5h18v-5"/></svg></button>
            <button type="button" id="gc-embed-external" title="Open in external player" aria-label="Open in external player"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M13 4H4v16h16v-9M11 13 21 3m-6 0h6v6"/></svg></button>
            <button type="button" id="gc-embed-cast" title="Cast video to TV" aria-label="Cast video to TV" aria-pressed="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M2 7V4h20v16h-7M2 11a9 9 0 0 1 9 9M2 15a5 5 0 0 1 5 5M2 19v1h1"/></svg></button>
            <button type="button" id="gc-embed-fullscreen" title="Fullscreen" aria-label="Fullscreen"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M3 9V3h6m6 0h6v6m0 6v6h-6m-6 0H3v-6"/></svg></button>
        </div>
        <div class="gc-embed-settings" id="gc-embed-settings" hidden>
            <div class="gc-embed-settings-heading"><span id="gc-embed-settings-title">Playback settings</span><button type="button" id="gc-embed-settings-close" aria-label="Close settings">×</button></div>
            <label id="gc-embed-source-row" hidden>Language <select id="gc-embed-source" aria-label="Source language"></select></label>
            <label id="gc-embed-quality-row" hidden>Quality <select id="gc-embed-quality" aria-label="Video quality"></select></label>
            <label id="gc-embed-audio-row" hidden>Audio <select id="gc-embed-audio" aria-label="Audio track"></select></label>
            <label id="gc-embed-captions-row" hidden>Subtitles <select id="gc-embed-captions" aria-label="Subtitles"></select><button type="button" id="gc-embed-subtitle-import">Load subtitle file</button><input type="file" id="gc-embed-subtitle-file" accept=".srt,.vtt" hidden></label>
            <div id="gc-embed-external-row" hidden><button type="button" id="gc-embed-vlc">Open in VLC</button><button type="button" id="gc-embed-m3u">Download M3U</button><button type="button" id="gc-embed-copy-url">Copy Video URL</button><input id="gc-embed-external-url" readonly aria-label="Video URL" style="width:100%;margin-top:6px"><small id="gc-embed-external-status" role="status">Open the named M3U playlist in VLC to retain the title. Raw URLs may display the ticket instead.</small></div>
            <label id="gc-embed-speed-row">Speed <select id="gc-embed-speed" aria-label="Playback speed"><option value="0.5">0.5×</option><option value="0.75">0.75×</option><option value="1" selected>Normal</option><option value="1.25">1.25×</option><option value="1.5">1.5×</option><option value="2">2×</option></select></label>
        </div>
    </div>
</div>
</div>
    <?php if(!$playerOnly)$playerControls();?><p class="muted small" id="player-status" data-silent="<?=$playerOnly?'1':'0'?>" role="status" aria-live="polite">Selecting English-first compatible source…</p>
    </section>
    <div class="standalone-source-data" hidden aria-hidden="true"><?php if($playerOnly)$playerControls();?>
        <?php foreach($streams as $source):?><button type="button" class="btn secondary play-source" data-captions="<?=gv_e(json_encode($source['captions']??null,JSON_INVALID_UTF8_SUBSTITUTE))?>" data-hdr="<?=preg_match('/\bHDR(?:10)?\b/i',($source['label']??'').' '.($source['detail']??''))?1:0?>" data-url="<?=gv_e($source['url'])?>" data-playback-url="<?=gv_e($source['playbackUrl']??$source['url'])?>" data-external-url="<?=gv_e($source['externalUrl']??'')?>" data-download-url="<?=gv_e($canDownload?($source['downloadUrl']??''):'')?>" data-external-error="<?=gv_e($source['externalError']??'')?>" data-direct-allowed="<?=!empty($source['directAllowed'])?'1':'0'?>" data-mime="<?=gv_e($source['mime']??'')?>" data-language="<?=gv_e($source['language']??'Unknown')?>" data-provider-id="<?=(int)($source['providerId']??0)?>" data-match-status="<?=gv_e($source['matchStatus']??'native')?>" data-provider-name="<?=gv_e(gv_text(preg_replace('~https?://\S+~i','[URL hidden]',(string)($source['provider']??''))??'',80))?>" data-source-fingerprint="<?=gv_e(substr(hash('sha256',(string)$source['url']),0,12))?>" aria-pressed="false">Play</button><?php endforeach;?>
    </div>
    <?php if(!$playerOnly)$recommendationPanel();?></div>
    <?php elseif(!$error):?>
        <?php if(!$playerOnly):?><div class="layout <?=$nativeRoute?'native-layout':''?>"><?php endif;?>
        <div class="card empty"><?=$type==='movie'&&!$nativeRoute?'No source with matching movie title and release year was confirmed.':'No supported direct media source could be selected.'?> <a class="btn secondary" href="<?=gv_link($retryQuery)?>">Retry playback</a></div>
        <?php if(!$playerOnly):$recommendationPanel();?></div><?php endif;?>
    <?php endif;?>
<?php endif;?>
<?php if(!$playerOnly&&$view!=='account')gc_banner($ads,'footer');?>
<?php if($speed['prefetch']&&!$error&&($customer||$policy['access']==='open')&&in_array($view,['title','addon_title','watch'],true)&&!$liveChannel):
$prepare=null;
if(!$nativeRoute&&$view==='title'&&($type==='movie'||$selectedEpisode))$prepare=['view'=>'watch','type'=>$type,'id'=>$id,'season'=>$season,'episode'=>$episode];
elseif(!$nativeRoute&&$view==='watch'&&$type==='tv'&&$selectedEpisode){
    foreach($episodes as $ep)if((int)($ep['episode_number']??0)===$episode+1){$prepare=['view'=>'watch','type'=>'tv','id'=>$id,'season'=>$season,'episode'=>$episode+1];break;}
}elseif($nativeRoute&&$nativeVideos){
    $videos=array_keys($nativeVideos);
    $pos=$view==='watch'?array_search($playId,$videos,true):-1;
    if($pos!==false&&isset($videos[$pos+1]))$prepare=array_replace($nativeTarget,['view'=>'watch','video'=>$videos[$pos+1]]);
}
if($prepare):?>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
 if(navigator.connection?.saveData||navigator.connection?.effectiveType==='2g')return;
 let sent=false;
 function warm(){
    if(sent||document.hidden)return;
    sent=true;
    fetch(<?=json_encode(gv_url($prepare+['gc_sources'=>1,'gc_warm'=>1]),JSON_HEX_TAG)?>,{credentials:'same-origin',cache:'no-store',priority:'low',headers:{'X-GC-Warm':'<?=gv_csrf()?>'}}).catch(()=>{});
 }
 const video=document.getElementById('video');
 if(video)video.addEventListener('timeupdate',()=>{if(!sent&&!video.paused&&video.currentTime>=20&&video.readyState>=3)warm()});
 else setTimeout(warm,350);
})();
</script>
<?php endif;endif;?>
</main>
<?php if(!$playerOnly):?><footer class="footer">Copyright © 2026 IPTVNETWORKING GAMECHANGER - OTT. All rights reserved. Metadata: <a href="https://www.themoviedb.org/" target="_blank" rel="noopener noreferrer">TMDB</a>.</footer><?php endif;?>
<?php if($library!==null):?>
<script nonce="<?=gv_e($nonce)?>">
window.gcLibrary=<?=json_encode($library,JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE)?>;
(()=>{
 const identity=(kind,x)=>kind==='list'?x.type+':'+x.id:x.key;
 let chain=Promise.resolve();
 window.gcSave=(kind,entries,watched=null)=>{
    const prior=window.gcLibrary[kind],key=x=>identity(kind,x);
    window.gcLibrary[kind]=entries;
    const item=watched||entries.find(x=>!prior.some(y=>key(y)===key(x)))||prior.find(x=>!entries.some(y=>key(y)===key(x)));
    if(!item)return;
    const fresh=entries.find(x=>key(x)===key(item));
    const body=new URLSearchParams({action:'sync',csrf:'<?=gv_csrf()?>',uid:'<?=(int)$customer['id']?>',kind,item:key(item),body:JSON.stringify(fresh||item)});
    if(!fresh)body.set('remove','1');
    if(watched)body.set('watched','1');
    chain=chain.then(async()=>{
        const res=await fetch(<?=json_encode(gv_url(['view'=>'account']))?>,{method:'POST',body,keepalive:true});
        if(!res.ok||res.redirected)throw Error();
    }).catch(()=>{if(!document.getElementById('gc-sync-error')){
        const note=document.createElement('div');note.id='gc-sync-error';note.className='alert error';note.textContent='Could not sync your account. Refresh and sign in again.';document.querySelector('main')?.prepend(note);
    }});
 };
})();
</script>
<?php endif;?>
<?php if($view==='watch'&&$showAccount):?>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
 const snapshot=<?=json_encode(['uid'=>(int)($customer['id']??0),'access'=>$policy['access'],'cast'=>$canCast,'download'=>$canDownload,'free'=>!empty($customer['adfree'])])?>;
 let checking=false;
 async function verify(){
    if(checking)return;
    checking=true;
    try{
        const res=await fetch(<?=json_encode(gv_url(['view'=>'account_state']))?>,{cache:'no-store'});
        if(!res.ok)return;
        const state=await res.json();
        if(Object.keys(snapshot).some(k=>state[k]!==snapshot[k])){
            document.getElementById('video')?.pause();
            location.reload();
        }
    }catch{}finally{checking=false}
 }
 setInterval(verify,60000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)verify()});
})();
</script>
<?php endif;?>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
    const panel=document.getElementById('gc-episodes');
    if(!panel)return;
    const select=document.getElementById('gc-season-select');
    if(select)select.addEventListener('change',()=>{const form=select.form;if(typeof form.requestSubmit==='function')form.requestSubmit();else form.submit();});
    for(const image of panel.querySelectorAll('.gc-episode-art')){
        const fallback=()=>{const row=image.closest('.gc-episode-row');if(row)row.classList.remove('has-art');image.remove();};
        image.addEventListener('error',fallback,{once:true});
        if(image.complete&&image.naturalWidth===0)fallback();
    }
})();
</script>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
    const frame=document.getElementById('gc-player-frame'),hub=document.getElementById('gc-hub');
    if(!frame&&!hub)return;
    const base=new URL((frame||hub).dataset.base,location.origin);
    const store='gc-watch-v1:'+base.pathname;
    function read(){
        try{return (window.gcLibrary?.resume??JSON.parse(localStorage.getItem(store)||'[]')).filter(x=>x&&typeof x.title==='string'&&typeof x.url==='string'&&x.url.startsWith(base.pathname+'?')&&x.seconds>=5&&x.duration>x.seconds).slice(0,60)}catch{return []}
    }
    function write(entries,watched=null){if(window.gcLibrary){window.gcSave("resume",entries.slice(0,60),watched);return;}try{localStorage.setItem(store,JSON.stringify(entries.slice(0,60)))}catch{}}
    if(frame){
        const video=document.getElementById('video'),d=frame.dataset;
        if(d.live==='1')return;
        const saved=read().find(x=>x.key===d.key);
        if(saved&&new URL(location.href).searchParams.get('resume')==='1')frame.dataset.start=String(saved.seconds);
        let stamp=0,engaged=false;
        video.addEventListener('playing',()=>engaged=true);
        function record(event){
            const cast=event?.type==='gc:cast-progress'?event.detail:null;
            if(!cast&&(d.gcCasting==='1'||d.gcRuntimeRejected==='1'))return;
            const seconds=Number(cast?cast.seconds:video.currentTime),duration=Number(cast?cast.duration:video.duration),ended=cast?cast.ended:video.ended;
            if(!(engaged||cast)||!Number.isFinite(duration)||duration<10||!Number.isFinite(seconds)||seconds<5)return;
            const entries=read().filter(x=>x.key!==d.key);
            if(!ended&&duration-seconds>Math.min(25,duration*.04)){
                entries.unshift({key:d.key,title:d.name,url:d.watch,image:d.image,episode:d.episode,addon:d.addon,genres:d.genres,seconds:Math.floor(seconds),duration:Math.round(duration)});
            }
            write(entries,{key:d.key,title:d.name,url:d.watch,image:d.image,episode:d.episode,seconds:Math.floor(seconds),duration:Math.round(duration)});stamp=Date.now();
        }
        frame.addEventListener('gc:cast-progress',event=>{if(event.detail?.ended||Date.now()-stamp>5000)record(event);});
        video.addEventListener('timeupdate',()=>{if(Date.now()-stamp>5000)record()});
        for(const name of ['pause','ended','seeked'])video.addEventListener(name,record);
        document.addEventListener('visibilitychange',()=>{if(document.hidden)record()});
        window.addEventListener('pagehide',record);
        return;
    }
    const el=(tag,cls,text)=>{const n=document.createElement(tag);n.className=cls;if(text)n.textContent=text;return n};
    const shelf=document.getElementById('gc-resume'),grid=shelf.querySelector('.grid'),all=shelf.querySelector('button');
    const picks=document.getElementById('gc-picks'),enabled=hub.dataset.enabled.split(',');
    function render(){
        const entries=read().filter(x=>{
            try{
                const url=new URL(x.url,location.origin),q=url.searchParams;
                if(url.origin!==location.origin||url.pathname!==base.pathname||q.get('view')!=='watch')return false;
                if(q.has('addon'))return enabled.includes(q.get('addon'))&&['movie','series'].includes(q.get('native_type'));
                return ['movie','tv'].includes(q.get('type'));
            }catch{return false}
        });
        grid.replaceChildren();shelf.hidden=!entries.length;all.hidden=entries.length<5;
        const weights=new Map(),seen=new Set();
        for(const x of entries){
            const href=new URL(x.url,location.origin);
            if(href.origin!==location.origin||href.pathname!==base.pathname||href.searchParams.get('view')!=='watch')continue;
            href.searchParams.set('resume','1');
            seen.add(x.key.split(':').slice(0,2).join(':'));
            for(const genre of (x.genres||'').split(','))if(genre)weights.set(genre,(weights.get(genre)||0)+1);
            const item=el('div','gc-item'),link=el('a','gc-continue'),art=el('div','gc-still');
            link.href=href.href;
            if(/^https:\/\//i.test(x.image)){
                const img=el('img','');img.alt='';img.loading='lazy';img.referrerPolicy='no-referrer';img.src=x.image;img.onerror=()=>img.remove();art.append(img);
            }
            const bar=el('progress','');bar.max=x.duration;bar.value=x.seconds;bar.setAttribute('aria-label','Watched');
            art.append(el('span','gc-go','▶'),bar);
            const left=Math.ceil((x.duration-x.seconds)/60);
            link.append(art,el('strong','',x.title),el('small','',(x.episode?x.episode+' · ':'')+(left>=60?Math.floor(left/60)+'h '+left%60+'m':left+' min')+' left'));
            const remove=el('button','gc-remove');remove.type='button';remove.setAttribute('aria-label','Remove '+x.title+' from Continue Watching');
            remove.onclick=()=>{write(read().filter(e=>e.key!==x.key));render()};
            item.append(link,remove);grid.append(item);
        }
        if(!picks)return;
        const target=picks.querySelector('.grid');target.replaceChildren();
        const scored=[...document.querySelectorAll('.movie-shelf .poster-card,.series-shelf .poster-card')].map(card=>[card,card.dataset.genres.split(',').reduce((sum,id)=>sum+(weights.get(id)||0),0)]);
        for(const [card,score] of scored.sort((a,b)=>b[1]-a[1])){
            if(score&&!seen.has(card.dataset.key))target.append(card.cloneNode(true));
            if(target.children.length===10)break;
        }
        picks.hidden=!target.children.length;
    }
    all.onclick=()=>{const expanded=grid.classList.toggle('expanded');all.setAttribute('aria-expanded',String(expanded));all.textContent=expanded?'Show less':'View all ›'};
    render();window.addEventListener('pageshow',render);window.addEventListener('storage',render);
    const request=async params=>{
        const u=new URL(base);u.search=new URLSearchParams({view:'home_feed',...params});
        const r=await fetch(u);if(!r.ok)throw Error();return r.json()
    };
    function feature(slide){
        if(!slide||slide.dataset.loaded)return;slide.dataset.loaded='1';
        request({feed:'feature',id:slide.dataset.movie}).then(info=>{
            if(info.minutes>0){
                const meta=slide.querySelector('.title-meta');
                if(meta.children.length)meta.append(el('span','meta-dot','·'));
                meta.append(el('span','',Math.floor(info.minutes/60)+'h '+info.minutes%60+'m'));
            }
            if(!info.logo)return;
            const title=slide.querySelector('h1'),logo=new Image();logo.alt=title.textContent;
            logo.onload=()=>{title.replaceChildren(logo);title.classList.add('gc-wordmark')};logo.src=info.logo;
        }).catch(()=>{});
    }
    const slides=document.querySelectorAll('.hero-slide');
    const observer=new MutationObserver(()=>feature(document.querySelector('.hero-slide:not([hidden])')));
    slides.forEach(slide=>observer.observe(slide,{attributes:true,attributeFilter:['hidden']}));
    feature(document.querySelector('.hero-slide:not([hidden])'));
    let queue=Promise.resolve();
    function load(slot){
        const d=slot.dataset;
        queue=queue.then(async()=>{
            const items=await request({feed:'trending'});
            if(!items.length)return;
            const heading=el('div','section-title'),cards=el('div','grid');heading.append(el('h2','',d.heading));
            for(const item of items){
                const a=el('a','poster-card'),box=el('div','poster-image');a.href=item.url;
                if(item.image){const img=el('img','');img.src=item.image;img.alt='';img.loading='lazy';img.referrerPolicy='no-referrer';box.append(img)}
                else box.append(el('span','no-poster',item.title));
                if(item.summary)box.append(el('span','gc-summary',item.summary));
                a.append(box,el('span','poster-title',item.title),el('span','poster-year',item.year));cards.append(a);
            }
            slot.classList.add('shelf');slot.append(heading,cards);
        }).catch(()=>{}).finally(()=>{if(!slot.children.length)slot.remove()});
    }
    const lazy=new IntersectionObserver(entries=>{for(const e of entries)if(e.isIntersecting){lazy.unobserve(e.target);load(e.target)}},{rootMargin:'350px'});
    document.querySelectorAll('.gc-fetch').forEach(slot=>lazy.observe(slot));
})();
</script>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
    const poster=document.querySelector('.gc-now-poster');
    if(poster){
        const hide=()=>poster.remove();
        poster.addEventListener('error',hide,{once:true});
        if(poster.complete&&poster.naturalWidth===0)hide();
    }
    const panel=document.querySelector('[data-gc-recommendations]');
    if(!panel)return;
    async function load(){
        try{
            const res=await fetch(panel.dataset.gcRecommendations,{credentials:'same-origin',cache:'no-store'});
            if(!res.ok)throw new Error('Unable to load recommendations');
            const data=await res.json();if(!Array.isArray(data.items)||!data.items.length)throw new Error('No recommendations');
            const node=(tag,cls,text)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text)n.textContent=text;return n;};
            const list=node('div','recommendations-list');
            for(const item of data.items){
                const url=new URL(item.url,location.origin);
                if(url.origin!==location.origin)continue;
                const a=node('a','recommendation-card');a.href=url.href;
                const art=node('div','recommendation-art'+(item.poster?' poster-fallback':''));
                if(item.image){const img=node('img','');img.src=item.image;img.alt='';img.loading='lazy';img.decoding='async';art.append(img);}
                else art.append(node('span','recommendation-placeholder','▶'));
                const info=node('div','recommendation-info');info.append(node('strong','',item.title),node('span','',(item.year?item.year+' · ':'')+(data.type==='tv'?'Series':'Movie')));
                a.append(art,info,node('span','recommendation-arrow','›'));list.append(a);
            }
            if(!list.children.length)throw new Error('No recommendations');
            panel.querySelector('#recommendations-heading').textContent=data.heading||'Recommended';
            const previous=panel.querySelector('.recommendations-list,#gc-rec-empty');
            if(previous)previous.replaceWith(list);else panel.append(list);
        }catch{const empty=panel.querySelector('#gc-rec-empty');if(empty)empty.textContent='No recommendations available right now.';}
    }
    // Start after the playback request has had priority; never block the
    // initial HTML or the player's source selection.
    if(document.getElementById('gc-player-frame')?.dataset.sourceUrl){
        let requested=false;const once=()=>{if(requested)return;requested=true;setTimeout(load,500);};
        document.getElementById('video')?.addEventListener('playing',once,{once:true});
        window.addEventListener('gc:sources-ready',once,{once:true});
    }else setTimeout(load,2500);
})();
</script>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
    'use strict';
    const video=document.getElementById('video'), status=document.getElementById('player-status');
    if(!video||!status)return;
    const engineSelect=document.getElementById('player-engine'), retry=document.getElementById('player-retry');
    const back=document.getElementById('player-back'), forward=document.getElementById('player-forward'), speed=document.getElementById('player-speed');
    const buttons=[...document.querySelectorAll('.play-source')];
    const autoSwitch=document.getElementById('player-auto-failover');
    const scriptNonce=document.currentScript?.nonce||'';
    function externalPageTitle(){
        const page=document.getElementById('gc-page-media-title')?.textContent?.trim();
        const heading=document.getElementById('gc-watch-title')?.textContent?.trim();
        const episode=document.getElementById('gc-watch-episode')?.textContent?.trim();
        return (heading && page && page.startsWith(heading) ? page : (heading ? [heading,episode].filter(Boolean).join(' - ') : page))?.replace(/[\r\n\x00-\x1f]/g,' ').trim()||'Video';
    }
    function downloadFilename(title,ext){
        let name=String(title||'Video').replace(/[\x00-\x1f\x7f<>:\x22/\\|?*]/g,'_').replace(/^[ .]+|[ .]+$/g,'');
        name=Array.from(name).slice(0,150).join('').replace(/[. ]+$/,'')||'Video';
        if(/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i.test(name))name='_'+name;
        return name.toLowerCase().endsWith('.'+ext)?name:name+'.'+ext;
    }
    function downloadExtension(url,mime){
        const type=String(mime||'').toLowerCase().split(';',1)[0].trim();
        const types={'video/mp4':'mp4','video/webm':'webm','video/ogg':'ogv','video/quicktime':'mov','video/x-matroska':'mkv','video/x-msvideo':'avi','audio/mp4':'m4a','audio/mpeg':'mp3','audio/ogg':'ogg','audio/wav':'wav','audio/flac':'flac','video/mp2t':'ts','video/x-flv':'flv','application/dash+xml':'mpd'};
        if(types[type])return types[type];
        const ext=url.pathname.toLowerCase().match(/\.(mp4|m4v|webm|ogv|mov|mkv|avi|m4a|mp3|ogg|wav|flac|ts|m2ts|mts|flv|mpd)(?:\/|$)/)?.[1];
        return ext==='m4v'?'mp4':ext||'mp4';
    }
    function externalPlaylistFilename(title){
        return (title.replace(/[<>:\x22/\\|?*]/g,'_').replace(/[. ]+$/,'').slice(0,150)||'Video')+'.m3u';
    }
    // Pinned public playback libraries are loaded only when their engine is selected.
    const libraries={
        hls:{url:'https://cdn.jsdelivr.net/npm/hls.js@1.7.5/dist/hls.min.js',global:'Hls'},
        dash:{url:'https://cdn.dashjs.org/v5.0.3/modern/umd/dash.all.min.js',global:'dashjs'},
        ts:{url:'https://cdn.jsdelivr.net/npm/mpegts.js@1.8.2/dist/mpegts.min.js',global:'mpegts'}
    };
    const pending=new Map();
    let active=null,reported=null,current=null,run=0,engine='native',started=false,resetting=false,failure=false,timer=null,destroy=null,stallTimer=null,nextTimer=null;
    let resumeAt=0,lastPosition=0,attempted=new Set(),opaqueHlsFallback=false,routeTried=new Set(),directRoute=false;
    // The HTML and controls are already mounted. One discovery request streams
    // metadata and source batches; no second provider search or page reload.
    const lookupFrame=document.getElementById('gc-player-frame');
    const isLive=lookupFrame?.dataset.live==='1';
    const lookupURL=lookupFrame?.dataset.sourceUrl||'';
    let discoveryPending=!!lookupURL,lookupController=null,lookupRun=0;
    let lookupFatalError=false,fallbackStarted=false,everPlayed=false,starterTimer=null,discoveryWatchdog=null;
    let castActive=false,castHandoff=false,holdPlayback=false;
    function providerMemoryKey(){
        if(!lookupFrame||lookupFrame.dataset.addon!=='0')return '';
        try{
            const path=new URL(lookupFrame.dataset.base,location.href).pathname;
            const type=String(lookupFrame.dataset.key||'').startsWith('tv:')?'tv':'movie';
            return 'gc-last-matched-provider-v2:'+path+':'+type;
        }catch{return '';}
    }
    function readPreferredProvider(){
        const key=providerMemoryKey();if(!key)return '';
        try{const id=localStorage.getItem(key)||'';return /^[1-9][0-9]{0,9}$/.test(id)?id:'';}catch{return '';}
    }
    function sourceMemoryKey(){
        const key=lookupFrame?.dataset.key||'';
        return key ? 'gc-working-source-v1:'+location.pathname+':'+key : '';
    }
    function rememberedSource(){
        try{const key=sourceMemoryKey(),v=key&&JSON.parse(sessionStorage.getItem(key)||'null');return v&&Date.now()-v.at<1800000?v:null;}catch{return null;}
    }
    function sourceFeedback(button,result){
        const token=button?.dataset.feedback;
        if(!token||button.dataset.outcome===result)return;
        button.dataset.outcome=result;
        const body=new URLSearchParams({action:'source_feedback',csrf:'<?=gv_csrf()?>',token,result});
        fetch(<?=json_encode(gv_url())?>,{method:'POST',body,credentials:'same-origin',keepalive:true}).catch(()=>{});
    }
    function rememberWorkingProvider(){
        sourceFeedback(current,'played');
        try{const key=sourceMemoryKey(),fingerprint=current?.dataset.sourceFingerprint;
            if(key&&fingerprint)sessionStorage.setItem(key,JSON.stringify({fingerprint,at:Date.now()}));}catch{}

        const key=providerMemoryKey(),id=current?.dataset.providerId||'';
        if(!key||current?.dataset.matchStatus!=='matched'||!/^[1-9][0-9]{0,9}$/.test(id))return;
        try{localStorage.setItem(key,id);}catch{}
    }
    function clearDiscoveryTimers(){clearTimeout(starterTimer);clearTimeout(discoveryWatchdog);starterTimer=discoveryWatchdog=null;}
    function recoverStable(){
        if(fallbackStarted||everPlayed||lookupFatalError||castActive||castHandoff||!lookupFrame?.dataset.stableUrl)return false;
        const destination=new URL(lookupFrame.dataset.stableUrl,location.href);
        if(destination.origin!==location.origin||destination.searchParams.get('gc_async')!=='0')return false;
        fallbackStarted=true;clearDiscoveryTimers();++lookupRun;lookupController?.abort();
        report('Reconnecting using the standard playback search…');
        window.location.replace(destination.href);return true;
    }
    const sourceKeys=new Map(buttons.map(b=>[b.dataset.url,b]));
    function addSources(list){
        const added=[];
        for(const s of Array.isArray(list)?list:[]){
            if(!s||typeof s.url!=='string'||!s.url)continue;
            if(String(lookupFrame?.dataset.key||'').startsWith('movie:')&&s.matchStatus!=='matched')continue;
            if(sourceKeys.has(s.url)&&sourceKeys.get(s.url).dataset.cached==='1'&&!s.cached){
                const previous=sourceKeys.get(s.url);
                if(previous!==current&&!attempted.has(previous)){
                    buttons.splice(buttons.indexOf(previous),1);previous.remove();sourceKeys.delete(s.url);
                }else if(previous.dataset.playbackUrl!==s.playbackUrl&&previous.dataset.directAllowed==='0'){
                    sourceKeys.delete(s.url);
                }
            }
            if(sourceKeys.has(s.url)){
                const old=sourceKeys.get(s.url);
                if(s.matchStatus==='matched'){old.dataset.matchStatus='matched';if(s.early)old.dataset.early='1';}
                added.push(old);continue;
            }
            try{const u=new URL(s.url);if(u.protocol!=='https:'||u.username||u.password)continue;}catch{continue;}
            if(buttons.length>=80){
                if(s.matchStatus!=='matched')continue;
                const discard=buttons.find(b=>b.dataset.matchStatus==='unverified'&&b!==current&&!attempted.has(b));
                if(!discard)continue;
                sourceKeys.delete(discard.dataset.url);buttons.splice(buttons.indexOf(discard),1);discard.remove();
            }
            const b=document.createElement('button');b.type='button';b.className='btn secondary play-source';b.textContent='Play';b.setAttribute('aria-pressed','false');
            Object.assign(b.dataset,{cached:s.cached?'1':'0',feedback:s.feedback||'',proven:s.proven?'1':'0',captions:JSON.stringify(s.captions||null),url:s.url,playbackUrl:s.playbackUrl||s.url,externalUrl:s.externalUrl||'',downloadUrl:s.downloadUrl||'',externalError:s.externalError||'',directAllowed:s.directAllowed?'1':'0',mime:s.mime||'',language:s.language||'Unknown',hdr:s.hdr?'1':'0',early:s.early?'1':'0',providerId:String(s.providerId||0),matchStatus:['matched','unverified','native'].includes(s.matchStatus)?s.matchStatus:'unverified',providerName:String(s.providerName||'').slice(0,80),sourceFingerprint:String(s.sourceFingerprint||'').slice(0,12)});
            b.addEventListener('click',()=>void open(b,rememberPosition(),true));
            document.querySelector('.standalone-source-data')?.append(b);
            buttons.push(b);sourceKeys.set(s.url,b);added.push(b);
        }
        embedUI?.setSource();
        return added;
    }
    function applyMetadata(data){
        if(!lookupFrame||!data)return;
        if(Number.isFinite(data.runtimeSeconds)&&data.runtimeSeconds>0)lookupFrame.dataset.expectedRuntime=String(data.runtimeSeconds);
        if(Number.isFinite(data.releaseYear)&&data.releaseYear>0)lookupFrame.dataset.releaseYear=String(data.releaseYear);
        for(const [field,value] of Object.entries({key:data.key,watch:data.watch,name:data.title,episode:data.episode,genres:data.genres,image:data.image})){
            if(typeof value==='string')lookupFrame.dataset[field]=value;
        }
        const heading=document.getElementById('gc-watch-title'),mediaTitle=document.getElementById('gc-page-media-title'),episodeLine=document.getElementById('gc-watch-episode');
        if(heading&&data.title)heading.textContent=data.title;
        if(mediaTitle&&data.mediaTitle)mediaTitle.textContent=data.mediaTitle;
        if(episodeLine&&typeof data.episodeLine==='string')episodeLine.textContent=data.episodeLine;
        const title=document.querySelector('.gc-now .gc-title');if(title&&data.mediaTitle)title.textContent=data.mediaTitle;
        if(typeof data.title==='string'&&document.title.includes('Loading title'))document.title=document.title.replace('Loading title…',data.title);
        const now=document.querySelector('.gc-now');
        if(now){
            let poster=now.querySelector('.gc-now-poster');
            if(data.poster){
                if(!poster){poster=document.createElement('img');poster.className='gc-now-poster';poster.width=64;poster.height=96;poster.alt='';poster.decoding='async';poster.referrerPolicy='no-referrer';now.prepend(poster);}
                poster.addEventListener('error',()=>poster.remove(),{once:true});
                if(poster.getAttribute('src')!==data.poster)poster.src=data.poster;
            }else if(poster)poster.remove();
            const facts=now.querySelector('.gc-facts'),runtime=document.getElementById('gc-embed-runtime');
            if(facts&&runtime&&Array.isArray(data.facts)){
                facts.querySelectorAll('[data-gc-fact]').forEach(n=>n.remove());
                for(const fact of data.facts){const n=document.createElement('span');n.dataset.gcFact='';n.textContent=String(fact);facts.insertBefore(n,runtime);}
            }
        }
        if(typeof data.back==='string'&&data.back.startsWith('/')){
            const backLink=lookupFrame.querySelector('.gc-return'),pageBack=document.getElementById('gc-watch-back');
            if(backLink)backLink.href=data.back;
            if(pageBack){pageBack.href=data.back;if(data.backLabel)pageBack.textContent=data.backLabel;}
        }
        if(data.backdrop&&!current)video.poster=data.backdrop;
    }
    function startDiscovered(button){
        if(!button)return false;
        clearTimeout(starterTimer);starterTimer=null;
        lookupFrame?.classList.remove('gc-source-searching');
        if(current){
            if(!failure||!autoSwitch.checked)return false;
            engineSelect.value='auto';void open(button,rememberPosition(),false);return true;
        }
        void open(button,Number(lookupFrame?.dataset.start)||0,true);return true;
    }
    function preferredSource(list){
        const proven=list.find(b=>b.dataset.proven==='1');if(proven)return proven;
        const memory=rememberedSource();
        const cached=memory&&list.find(b=>b.dataset.sourceFingerprint===memory.fingerprint);
        if(cached)return cached;
        const rank=b=>[(b.dataset.matchStatus==='unverified'?1:0),String(b.dataset.language).includes('English')?0:(b.dataset.language==='Unknown'?1:2)];
        return [...list].sort((a,b)=>{const x=rank(a),y=rank(b);return x[0]-y[0]||x[1]-y[1];})[0]||null;
    }
    let starterWait=0;
    function scheduleStart(){
        if(current)return;
        const best=preferredSource(buttons);if(!best)return;
        if(rememberedSource()?.fingerprint===best.dataset.sourceFingerprint){startDiscovered(best);return;}
        const unverified=best.dataset.matchStatus==='unverified';
        if(isLive||(!unverified&&(best.dataset.early==='1'||best.dataset.proven==='1'||String(best.dataset.language).includes('English')))){startDiscovered(best);return;}
        const english=String(best.dataset.language).includes('English'),unknown=best.dataset.language==='Unknown';
        const native=best.dataset.matchStatus==='native';
        if((unverified||native)&&!english&&!unknown)return; // retain foreign-only fallbacks until completion
        const delay=unverified?4000:(unknown?400:1200);
        if(starterTimer!==null){if(delay>=starterWait)return;clearTimeout(starterTimer);}
        starterWait=delay;
        starterTimer=setTimeout(()=>{
            starterTimer=null;if(current)return;
            startDiscovered(preferredSource(buttons));
        },delay);
    }
    function handleLookupEvent(event,token){
        if(token!==lookupRun||!event||typeof event!=='object')return;
        if(event.event==='meta'){applyMetadata(event);return;}
        if(event.event==='sources'){
            addSources(event.sources);
            if(!current){scheduleStart();}
            else if(failure&&autoSwitch.checked){startDiscovered(nextSource());}
            return;
        }
        if(event.event==='complete'){
            const ranked=addSources(event.sources);
            lookupFatalError=!!event.error;
            discoveryPending=false;clearDiscoveryTimers();lookupFrame?.classList.remove('gc-source-searching');
            if(!current){
                if(!startDiscovered(preferredSource([...ranked,...buttons]))){
                    retry.disabled=false;
                    if(!recoverStable())report(event.error||'No supported direct media sources were returned. Retry to search again.',true);
                }
            }else if(failure&&autoSwitch.checked){
                if(!startDiscovered(nextSource())&&!recoverStable())report('All available sources have been tried. Retry to search again.',true);
            }
            window.dispatchEvent(new Event('gc:sources-ready'));
        }
    }
    async function discover(){
        if(!lookupURL)return;
        const token=++lookupRun;if(lookupController)lookupController.abort();
        const controller=new AbortController();lookupController=controller;
        clearDiscoveryTimers();lookupFatalError=false;discoveryPending=true;retry.disabled=true;
        let expired=false;
        const armWatchdog=(delay=65000)=>{
            clearTimeout(discoveryWatchdog);
            discoveryWatchdog=setTimeout(()=>{expired=true;controller.abort();},delay);
        };
        armWatchdog(<?=max(12000,($speed['timeout']+2)*1000)?>);
        if(!current){lookupFrame?.classList.add('gc-source-searching');report('Selecting compatible playback sources…');}
        let complete=false;
        const consume=line=>{
            if(!line.trim()||token!==lookupRun)return;
            const event=JSON.parse(line);
            if(event.event==='complete')complete=true;
            else armWatchdog();
            handleLookupEvent(event,token);
        };
        try{
            const url=new URL(lookupURL,location.href),preferred=readPreferredProvider();
            if(preferred)url.searchParams.set('gc_provider',preferred);
            const res=await fetch(url.href,{headers:{Accept:'application/x-ndjson'},credentials:'same-origin',cache:'no-store',signal:controller.signal});
            if(!res.ok)throw new Error('Source lookup failed.');
            if(res.body&&typeof res.body.getReader==='function'){
                const reader=res.body.getReader(),decoder=new TextDecoder();let buffer='';
                while(true){
                    const {value,done}=await reader.read();
                    if(done){buffer+=decoder.decode();break;}
                    buffer+=decoder.decode(value,{stream:true});
                    let at;while((at=buffer.indexOf('\n'))>=0){consume(buffer.slice(0,at));buffer=buffer.slice(at+1);}
                }
                if(buffer.trim())consume(buffer);
            }else{for(const line of (await res.text()).split('\n'))consume(line);}
            if(!complete&&token===lookupRun)throw new Error('The source lookup ended before completion.');
        }catch(e){
            if(token!==lookupRun||(controller.signal.aborted&&!expired))return;
            discoveryPending=false;clearDiscoveryTimers();lookupFrame?.classList.remove('gc-source-searching');retry.disabled=false;
            if(!current&&!startDiscovered(preferredSource(buttons))){
                if(!recoverStable())report('Source lookup interrupted. Retry to search again.',true);
            }else if(failure&&autoSwitch.checked&&!startDiscovered(nextSource())){
                if(!recoverStable())report('Source lookup interrupted. Retry to search again.',true);
            }
            window.dispatchEvent(new Event('gc:sources-ready'));
        }finally{
            if(token===lookupRun){clearTimeout(discoveryWatchdog);discoveryWatchdog=null;lookupController=null;}
        }
    }

    // Both playback routes use this single custom player UI. The ordinary watch
    // page also retains its source list, engine settings, and diagnostics.
    function setupEmbedControls(){
        const ui=document.getElementById('gc-embed-ui');
        if(!ui)return null;
        const frame=document.getElementById('gc-player-frame');
        const el=name=>document.getElementById('gc-embed-'+name);
        const center=el('center'), spinner=el('spinner'), message=el('message'), action=el('action'),wheelCount=el('wheel-count'),wheelLabel=el('wheel-label');
        const progress=el('progress'), time=el('time'), play=el('play'), mute=el('mute'), volume=el('volume');
        const pane=el('settings'), settingsButton=el('settings-button'), full=el('fullscreen'), chrome=el('chrome');
        const uiSpeed=el('speed'),sourceButton=el('source-button'),audioButton=el('audio-button'),captionsButton=el('captions-button'),paneTitle=el('settings-title'),speedRow=el('speed-row');
        let hideTimer=null,mode='loading',backend=null,backendType='native',scrubbing=false,lastPointer='mouse';
        let selectedQuality='auto',captionDisabled=true,captionWanted=null,paneMode='all',audioChosen=false;
        let providerFiles=[],providerTrack=null,providerChoice='',listRequest=null,fileRequest=null;
        function clearProviderTrack(){
            fileRequest?.abort();fileRequest=null;providerChoice='';
            const old=providerTrack;providerTrack=null;
            if(old){old.track.mode='disabled';old.remove();URL.revokeObjectURL(old.src);}
        }
        function clearProvider(){
            listRequest?.abort();listRequest=null;providerFiles=[];clearProviderTrack();
        }
        async function loadCaptions(raw){
            clearProvider();
            if(!raw)return;
            try{
                const data=JSON.parse(raw);if(!data)return;
                providerFiles=data.files||[];refreshTracks();
                if(!data.list)return;
                const request=listRequest=new AbortController();
                const response=await fetch(data.list,{signal:request.signal});
                if(!response.ok)return;
                const more=await response.json();
                if(request!==listRequest||!Array.isArray(more))return;
                for(const file of more)if(!providerFiles.some(f=>f.id===file.id))providerFiles.push(file);
                refreshTracks();
            }catch{}
        }
        async function showProviderTrack(choice){
            const file=providerFiles[Number(choice.slice(2))];if(!file)return;
            const request=fileRequest=new AbortController();providerChoice=choice;
            function fail(){
                if(request!==fileRequest)return;
                clearProviderTrack();refreshTracks();setStatus('Could not load this subtitle track.',false);
            }
            try{
                const response=await fetch(file.url,{signal:request.signal});
                if(!response.ok)throw Error();
                const text=subtitleVtt(await response.text());if(request!==fileRequest)return;
                const track=providerTrack=document.createElement('track');
                track.kind='subtitles';track.label=file.label;
                track.src=URL.createObjectURL(new Blob([text],{type:'text/vtt'}));
                track.addEventListener('error',fail,{once:true});
                video.append(track);track.track.mode='showing';refreshTracks();
            }catch{fail();}
        }
        let localSubtitle=null,localSubtitleURL=null,subtitleGeneration=0;
        let castReady=false,castPending=false,castContext=null,remotePlayer=null,remoteController=null,castSource=null,castSession=null,castContentId='',castPosition=0,castDuration=0,castPaused=false,castDevice='TV',castLoaded=false,castFinished=false,castPoll=null,castAcceptedAt=0;
        const castButton=el('cast'),castState=el('cast-state');
        function remoteMode(){return castActive&&remotePlayer!==null;}
        function mediaPosition(){return remoteMode()?castPosition:(Number(video.currentTime)||0);}
        function mediaDuration(){return remoteMode()?castDuration:video.duration;}
        function castSeek(position){
            if(!remoteMode()||!remotePlayer.canSeek||!Number.isFinite(castDuration)||castDuration<=0)return;
            castPosition=Math.max(0,Math.min(castDuration,position));remotePlayer.currentTime=castPosition;
            remoteController.seek();updateProgress();
        }
        const englishTrack=t=>/^(en(?:[-_][a-z0-9]+)*|eng|english)$/i.test(String(t?.lang||t?.language||''))||/\benglish\b/i.test(String(t?.name||t?.label||''));
        function clock(seconds){
            const n=Math.max(0,Math.floor(Number.isFinite(seconds)?seconds:0));
            const h=Math.floor(n/3600),m=Math.floor(n%3600/60),s=n%60;
            return (h?h+':'+String(m).padStart(2,'0'):String(m))+':'+String(s).padStart(2,'0');
        }
        const transport=document.getElementById('gc-transport');
        const localClock=()=>{el('clock').textContent=new Date().toLocaleTimeString(undefined,{hour:'numeric',minute:'2-digit'});};
        localClock();setInterval(localClock,15000);
        function mediaFacts(){
            const mins=Math.round(video.duration/60),runtime=el('runtime'),resolution=el('resolution');
            runtime.hidden=!Number.isFinite(mins)||mins<1;
            runtime.textContent=runtime.hidden?'':(mins>=60?Math.floor(mins/60)+'h ':'')+mins%60+'m';
            const w=video.videoWidth,h=video.videoHeight;
            resolution.hidden=!h;
            resolution.textContent=w>=7680?'8K':w>=3840?'4K':h>=1080?'FHD':h>=720?'HD':h+'p';
            el('hdr').hidden=!h||current?.dataset.hdr!=='1';
        }
        function paintRange(){
            const pct=Number(progress.value)/10;
            let buffered=pct;
            for(let i=0;!remoteMode()&&i<video.buffered.length;i++){
                if(video.buffered.start(i)<=video.currentTime&&video.buffered.end(i)>=video.currentTime&&Number.isFinite(video.duration)&&video.duration>0){
                    buffered=Math.max(pct,Math.min(100,100*video.buffered.end(i)/video.duration));break;
                }
            }
            progress.style.setProperty('--fill',pct+'%');
            progress.style.setProperty('--buffer',buffered+'%');
        }
        for(const event of ['loadedmetadata','durationchange','resize','emptied'])video.addEventListener(event,mediaFacts);
        video.addEventListener('progress',paintRange);
        ui.querySelector('.gc-return').addEventListener('click',event=>{
            if(document.fullscreenElement||document.webkitFullscreenElement){event.preventDefault();void toggleFullscreen();}
        });
        function updateProgress(){
            if(isLive){progress.disabled=true;return;}
            const duration=mediaDuration(),position=mediaPosition(),valid=Number.isFinite(duration)&&duration>0;
            progress.disabled=!valid||(remoteMode()&&!remotePlayer.canSeek);
            if(!scrubbing)progress.value=valid?Math.round(position/duration*1000):0;
            paintRange();
            if(scrubbing)return;
            time.textContent=clock(position)+' / '+(valid?clock(duration):'--:--');
        }
        function updateButtons(){
            const remote=remoteMode(),paused=remote?castPaused:video.paused||video.ended;
            // SVG icons follow the accessible play/pause state below.
            play.setAttribute('aria-label',paused?'Play':'Pause');play.title=paused?'Play':'Pause';
            const level=remote?Math.max(0,Math.min(1,Number(remotePlayer.volumeLevel)||0)):video.volume;
            const muted=remote?remotePlayer.isMuted||level===0:video.muted||video.volume===0;
            mute.title=muted?'Unmute':'Mute';mute.setAttribute('aria-label',mute.title);
            volume.style.setProperty('--fill',(muted?0:level*100)+'%');
            volume.value=muted?0:level;
            play.disabled=remote&&!remotePlayer.canPause;
            mute.disabled=volume.disabled=remote&&!remotePlayer.canControlVolume;
            el('back').disabled=el('forward').disabled=remote&&!remotePlayer.canSeek;
            back.disabled=forward.disabled=remote?!remotePlayer.canSeek:!current;
        }
        function chromeVisible(){return !frame.classList.contains('gc-controls-hidden');}
        function showChrome(){
            clearTimeout(hideTimer);frame.classList.remove('gc-controls-hidden');
            if(mode==='playing'&&!video.paused&&pane.hidden){
                hideTimer=setTimeout(()=>{
                    if(mode==='playing'&&!video.paused&&pane.hidden&&!ui.contains(document.activeElement))frame.classList.add('gc-controls-hidden');
                },3000);
            }
        }
        function syncPane(){
            const open=!pane.hidden;
            ui.classList.toggle('gc-menu',open);
            settingsButton.setAttribute('aria-expanded',String(open&&paneMode==='all'));
            sourceButton.setAttribute('aria-expanded',String(open&&paneMode==='source'));
            audioButton.setAttribute('aria-expanded',String(open&&paneMode==='audio'));
            captionsButton.setAttribute('aria-expanded',String(open&&paneMode==='captions'));
            el('external-row').hidden=paneMode!=='external';
            paneTitle.textContent=paneMode==='external'?'External player':paneMode==='source'?'Source language':paneMode==='audio'?'Audio tracks':paneMode==='captions'?'Subtitles':'Playback settings';
            speedRow.hidden=paneMode!=='all';
        }
        function closePane(){pane.hidden=true;syncPane();showChrome();}
        function togglePane(kind){
            if(!pane.hidden&&paneMode===kind){closePane();return;}
            paneMode=kind;pane.hidden=false;refreshTracks();syncPane();showChrome();
        }
        function setStatus(text,terminal){
            if(castActive)return;
            if(terminal){
                mode='failed';frame.classList.remove('gc-loading');center.hidden=false;spinner.hidden=true;message.textContent=/^Runtime mismatch/.test(text)?text.split(' All available sources')[0]:'No available source could be played.';message.hidden=false;action.textContent='Retry';action.hidden=false;
                closePane();return;
            }
            if(/^Loading selected language: /.test(text)){
                mode='loading';frame.classList.add('gc-loading');center.hidden=false;spinner.hidden=true;message.hidden=false;action.hidden=true;
                message.textContent=text.slice('Loading selected language: '.length);
                showChrome();
            }else if(/^(?:Opening source|Trying HLS|Buffering|Selecting)|Switching to the next source/.test(text)){
                mode='loading';frame.classList.add('gc-loading');center.hidden=false;spinner.hidden=false;message.hidden=false;action.hidden=true;
                const switching=text.includes('Switching to the next source');
                const total=buttons.length;
                if(!total||text.startsWith('Selecting additional')||(!current&&discoveryPending)){
                    if(wheelCount)wheelCount.textContent='…';
                    if(wheelLabel)wheelLabel.textContent='Finding sources';
                    message.textContent='Finding playback sources…';transport.hidden=true;ui.classList.add('gc-busy');showChrome();return;
                }
                const position=Math.min(total,Math.max(1,attempted.size+(switching?1:0)));
                if(wheelCount)wheelCount.textContent=String(position).padStart(2,'0')+' / '+String(total).padStart(2,'0');
                if(wheelLabel)wheelLabel.textContent=text.startsWith('Buffering')?'Buffering video':'Connecting to source';
                message.textContent=switching?'Switching to source '+position+' of '+total+'…'
                    :text.startsWith('Buffering')?'Buffering video…'
                    :'Trying source '+position+' of '+total+'…';
                if(pane.hidden&&!video.paused)showChrome();
            }else if(/^Ready|^Press Play/.test(text)){
                mode='ready';frame.classList.remove('gc-loading');center.hidden=true;showChrome();
            }else if(/^Playing source/.test(text)){
                mode='playing';frame.classList.remove('gc-loading');center.hidden=true;showChrome();
            }else if(text==='Paused'||text==='Playback ended.'){
                mode='paused';frame.classList.remove('gc-loading');center.hidden=true;showChrome();
            }
            transport.hidden=mode==='loading'||mode==='failed';
            ui.classList.toggle('gc-busy',transport.hidden);
            updateButtons();updateProgress();
        }
        function togglePlayback(){
            if(remoteMode()){if(remotePlayer.canPause)remoteController.playOrPause();showChrome();return;}
            if(castHandoff)return;
            if(mode==='failed'){retry.click();return;}
            if(video.paused||video.ended){if(video.ended&&!isLive)try{video.currentTime=0;}catch{} void tryPlay(run,true);}
            else video.pause();
            showChrome();
        }
        function toggleMute(){if(remoteMode()){if(remotePlayer.canControlVolume)remoteController.muteOrUnmute();showChrome();return;}video.muted=!video.muted;if(!video.muted&&video.volume===0)video.volume=1;updateButtons();showChrome();}
        async function toggleFullscreen(){
            try{
                if(document.fullscreenElement||document.webkitFullscreenElement){
                    if(document.exitFullscreen)await document.exitFullscreen();
                    else document.webkitExitFullscreen?.();
                }else if(frame.requestFullscreen)await frame.requestFullscreen();
                else if(frame.webkitRequestFullscreen)frame.webkitRequestFullscreen();
                else if(video.webkitEnterFullscreen)video.webkitEnterFullscreen();
            }catch{}
            showChrome();
        }
        function refreshFullscreen(){
            const isFull=!!(document.fullscreenElement||document.webkitFullscreenElement);
            full.title=isFull?'Exit fullscreen':'Fullscreen';
            full.setAttribute('aria-label',full.title);
        }
        const trackRowOptions=new Map();
        function rows(name,items,choice,onChange){
            const row=el(name+'-row'),select=el(name);
            row.hidden=paneMode==='all'?items.length<2:(name!==paneMode||items.length===0);
            const signature=JSON.stringify(items);
            if(trackRowOptions.get(name)!==signature){
                select.replaceChildren();
                for(const item of items){const option=document.createElement('option');option.value=String(item[0]);option.textContent=item[1];select.append(option);}
                trackRowOptions.set(name,signature);
            }
            if(items.some(item=>String(item[0])===String(choice)))select.value=String(choice);
            select.onchange=()=>{try{onChange(select.value);}catch{}showChrome();};
        }
        function levelsLabel(l,i){
            const h=Number(l?.height||0);const rate=Number(l?.bitrate||l?.bandwidth||0);
            return (h?h+'p':(l?.name||'Level '+(i+1)))+(rate>0?' · '+(rate/1000000).toFixed(1)+' Mbps':'');
        }
        function trackLabel(t,i){
            const name=String(t?.name||t?.label||'').trim(),lang=String(t?.lang||t?.language||'').trim();let pretty=lang;
            try{if(lang&&/^[a-z]{2,3}(?:[-_][a-z0-9]+)*$/i.test(lang))pretty=new Intl.DisplayNames(['en'],{type:'language'}).of(lang.replaceAll('_','-'))||lang;}catch{}
            return (name?(pretty&&name.toLowerCase()!==pretty.toLowerCase()&&name.toLowerCase()!==lang.toLowerCase()?name+' · '+pretty:name):(pretty||('Track '+(i+1)))).slice(0,100);
        }
        function readTracks(get){try{return Array.from(get()||[]).filter(Boolean);}catch{return [];}}
        function sameHlsTrack(a,b){
            if(!a||!b)return false;if(a===b)return true;
            if(a.groupId!=null&&b.groupId!=null&&a.id!=null&&b.id!=null)return String(a.groupId)===String(b.groupId)&&String(a.id)===String(b.id);
            return String(a.name||'')===String(b.name||'')&&String(a.lang||'')===String(b.lang||'')&&String(a.url||'')===String(b.url||'')&&String(a.groupId||'')===String(b.groupId||'');
        }
        function sameTextTrack(a,b){
            const left=String(a?.name||a?.label||'').trim().toLowerCase(),right=String(b?.name||b?.label||'').trim().toLowerCase();
            return !!left&&left===right&&String(a?.lang||a?.language||'').toLowerCase()===String(b?.lang||b?.language||'').toLowerCase();
        }
        function trackItems(list,prefix=''){
            const labels=list.map(trackLabel),totals=new Map(),seen=new Map();
            for(const label of labels)totals.set(label,(totals.get(label)||0)+1);
            return labels.map((label,i)=>{const n=(seen.get(label)||0)+1;seen.set(label,n);return [prefix+i,totals.get(label)>1?label+' · '+n:label];});
        }
        function refreshSources(){
            const counts=new Map(),seen=new Map();
            const languages=buttons.map(button=>String(button.dataset.language||'Unknown').slice(0,80));
            for(const language of languages)counts.set(language,(counts.get(language)||0)+1);
            const items=languages.map((language,index)=>{
                const number=(seen.get(language)||0)+1;seen.set(language,number);
                const label=counts.get(language)>1?language+' '+number:language;
                return [index,label+(buttons[index].dataset.matchStatus==='unverified'?' · Unverified':'')];
            }).filter(([index])=>buttons[index].dataset.runtimeRejected!=='1');
            const selected=Math.max(0,buttons.indexOf(current));
            rows('source',items,String(selected),value=>{
                const button=buttons[Number(value)];
                if(!button||button===current)return;
                closePane();void open(button,rememberPosition(),false,null,true);
            });
            sourceButton.disabled=castActive||!items.length||(items.length<2&&current?.dataset.runtimeRejected!=='1');
            sourceButton.title=sourceButton.disabled?'Only one source language available':'Change source language';
        }
        function refreshTracks(){
            if(castActive){sourceButton.disabled=audioButton.disabled=captionsButton.disabled=settingsButton.disabled=uiSpeed.disabled=speed.disabled=true;return;}
            settingsButton.disabled=uiSpeed.disabled=speed.disabled=false;
            const none=[];let qualities=none,audios=none,captions=none,q='auto',a='0',c='off',chooseQ=()=>{},chooseA=()=>{},chooseC=()=>{};
            try{
                if(backendType==='hls'&&backend){
                    const h=backend,levels=readTracks(()=>h.levels),groupAudio=readTracks(()=>h.audioTracks),groupSub=readTracks(()=>h.subtitleTracks);
                    const allAudio=typeof h.setAudioOption==='function'?readTracks(()=>h.allAudioTracks):[];
                    const allSub=typeof h.setSubtitleOption==='function'?readTracks(()=>h.allSubtitleTracks):[];
                    const audio=allAudio.length?allAudio:groupAudio,sub=allSub.length?allSub:groupSub;
                    if(levels.length>1){qualities=[['auto','Auto'],...levels.map((l,i)=>[i,levelsLabel(l,i)])];q=h.autoLevelEnabled?'auto':String(h.currentLevel);chooseQ=v=>{h.currentLevel=v==='auto'?-1:Number(v);};}
                    const actual=groupAudio[h.audioTrack];
                    const ai=audio.findIndex(t=>sameHlsTrack(t,actual));
                    const selectAudio=i=>{
                        const wanted=audio[i];if(!wanted)return false;
                        const index=groupAudio.findIndex(t=>sameHlsTrack(t,wanted));
                        audioChosen=true;
                        if(index>=0){if(h.audioTrack!==index)h.audioTrack=index;return true;}
                        if(typeof h.setAudioOption==='function'&&h.setAudioOption(wanted))return true;
                        audioChosen=false;return false;
                    };
                    audios=trackItems(audio);a=String(Math.max(0,ai));chooseA=v=>selectAudio(Number(v));
                    const en=audio.findIndex(englishTrack);
                    if(!audioChosen&&en>=0){if(ai===en)audioChosen=true;else try{if(selectAudio(en))a=String(en);}catch{audioChosen=false;}}
                    if(captionDisabled){if(h.subtitleDisplay)h.subtitleDisplay=false;if(h.subtitleTrack>=0)h.subtitleTrack=-1;}
                    const embedded=readTracks(()=>video.textTracks).filter(t=>t!==providerTrack?.track).filter(t=>t.kind==='captions'||(t.kind==='subtitles'&&!sub.some(x=>sameTextTrack(x,t))));
                    if(captionDisabled)embedded.forEach(t=>{if(t.mode==='showing')t.mode='hidden';});
                    if(sub.length||embedded.length){
                        captions=[['off','Off'],...trackItems(sub,'h:'),...trackItems(embedded,'e:')];
                        const shown=embedded.findIndex(t=>t.mode==='showing'),si=sub.findIndex(t=>sameHlsTrack(t,groupSub[h.subtitleTrack]));
                        c=captionDisabled?'off':shown>=0?'e:'+shown:si>=0?'h:'+si:'off';
                        if(!captionDisabled&&c==='off'&&captionWanted){const i=sub.findIndex(t=>sameHlsTrack(t,captionWanted));if(i>=0)c='h:'+i;}
                        chooseC=v=>{
                            if(v==='off'){captionDisabled=true;captionWanted=null;h.subtitleDisplay=false;h.subtitleTrack=-1;embedded.forEach(t=>{if(t.mode==='showing')t.mode='hidden';});return;}
                            if(v.startsWith('h:')){
                                const wanted=sub[Number(v.slice(2))];if(!wanted)return;
                                captionDisabled=false;captionWanted=wanted;embedded.forEach(t=>{if(t.mode==='showing')t.mode='hidden';});
                                const index=groupSub.findIndex(t=>sameHlsTrack(t,wanted));
                                if(index>=0)h.subtitleTrack=index;
                                else if(typeof h.setSubtitleOption!=='function'||!h.setSubtitleOption(wanted)){captionDisabled=true;captionWanted=null;return;}
                                h.subtitleDisplay=true;
                            }else if(v.startsWith('e:')){
                                const index=Number(v.slice(2));if(!embedded[index])return;
                                captionDisabled=false;captionWanted=null;h.subtitleDisplay=false;h.subtitleTrack=-1;
                                embedded.forEach((t,i)=>{const mode=i===index?'showing':'hidden';if(t.mode!==mode)t.mode=mode;});
                            }
                        };
                    }
                }else if(backendType==='dash'&&backend){
                    const d=backend,levels=readTracks(()=>d.getRepresentationsByType?.('video')),audio=readTracks(()=>d.getTracksFor?.('audio')),sub=readTracks(()=>d.getTracksFor?.('text'));
                    if(levels.length>1){qualities=[['auto','Auto'],...levels.map((l,i)=>[String(l.id),levelsLabel(l,i)])];q=selectedQuality;chooseQ=v=>{selectedQuality=v;d.updateSettings({streaming:{abr:{autoSwitchBitrate:{video:v==='auto'}}}});if(v!=='auto'){const l=levels.find(x=>String(x.id)===v);if(l)d.setRepresentationForTypeById('video',l.id);}};}
                    const currentAudio=d.getCurrentTrackFor?.('audio');
                    audios=trackItems(audio);a=String(Math.max(0,audio.findIndex(t=>t===currentAudio||(t.id!=null&&t.id===currentAudio?.id))));chooseA=v=>{audioChosen=true;if(audio[Number(v)])d.setCurrentTrack(audio[Number(v)]);};
                    const en=audio.findIndex(englishTrack);if(!audioChosen&&en>=0){if(a!==String(en))d.setCurrentTrack(audio[en]);audioChosen=true;a=String(en);}
                    if(captionDisabled&&sub.length&&d.isTextEnabled?.())d.enableText?.(false);
                    if(sub.length){captions=[['off','Off'],...trackItems(sub)];const track=d.getCurrentTrackFor?.('text');c=captionDisabled?'off':String(Math.max(0,sub.findIndex(t=>t===track||(t.id!=null&&t.id===track?.id))));chooseC=v=>{captionDisabled=v==='off';d.enableText?.(!captionDisabled);d.setTextTrack(captionDisabled?-1:(sub[Number(v)]?.index??Number(v)));};}
                }
            }catch{}
            // HTML media tracks may arrive later or not be exposed by the streaming library.
            if(!audios.length){
                const audio=readTracks(()=>video.audioTracks);
                if(audio.length){
                    audios=trackItems(audio);a=String(Math.max(0,audio.findIndex(t=>t.enabled)));
                    chooseA=v=>{const index=Number(v);if(!audio[index])return;audioChosen=true;audio.forEach((t,i)=>{const enabled=i===index;if(t.enabled!==enabled)t.enabled=enabled;});};
                    const en=audio.findIndex(englishTrack);if(!audioChosen&&en>=0){try{chooseA(String(en));a=String(en);}catch{audioChosen=false;}}
                }
            }
            if(backendType==='dash'&&captions.length&&localSubtitle){
                const priorChoose=chooseC;const track=localSubtitle.track;
                captions=[...captions,['local',localSubtitle.label]];
                if(track.mode==='showing')c='local';
                chooseC=v=>{if(v==='local'){priorChoose('off');captionDisabled=false;track.mode='showing';}else{track.mode='hidden';priorChoose(v);}};
            }
            if(!captions.length){
                const sub=readTracks(()=>video.textTracks).filter(t=>t!==providerTrack?.track).filter(t=>t.kind==='subtitles'||t.kind==='captions');
                if(captionDisabled)sub.forEach(t=>{if(t.mode==='showing')t.mode='hidden';});
                if(sub.length){
                    captions=[['off','Off'],...trackItems(sub)];const i=sub.findIndex(t=>t.mode==='showing');c=i<0?'off':String(i);
                    chooseC=v=>{captionDisabled=v==='off';sub.forEach((t,i)=>{const mode=!captionDisabled&&i===Number(v)?'showing':'hidden';if(t.mode!==mode)t.mode=mode;});};
                }
            }
            if(providerFiles.length){
                const prior=chooseC;
                if(!captions.length)captions=[['off','Off']];
                providerFiles.forEach((file,i)=>captions.push(['p:'+i,trackLabel({lang:file.label},i)+' · Add-on '+(i+1)]));
                if(providerChoice)c=providerChoice;
                chooseC=v=>{
                    clearProviderTrack();
                    if(!v.startsWith('p:')){prior(v);return;}
                    prior('off');captionDisabled=true;void showProviderTrack(v);
                };
            }
            if(!audios.length){audios=[['default','Default audio (no alternate tracks exposed)']];a='default';chooseA=()=>{};}
            if(!captions.length){captions=[['off','No subtitles available']];c='off';}
            refreshSources();rows('quality',qualities,q,chooseQ);rows('audio',audios,a,chooseA);rows('captions',captions,c,chooseC);
            audioButton.disabled=false;captionsButton.disabled=false;
            audioButton.title='Audio tracks';
            captionsButton.title=captions.length<2?'No subtitles available':'Subtitles';
            if(!pane.hidden&&paneMode==='captions'&&captionsButton.disabled)closePane();
        }
        function clearLocalSubtitle(){
            ++subtitleGeneration;
            if(localSubtitle){localSubtitle.track.mode='disabled';localSubtitle.remove();localSubtitle=null;}
            if(localSubtitleURL){URL.revokeObjectURL(localSubtitleURL);localSubtitleURL=null;}
        }
        function subtitleVtt(raw){
            const clean=raw.replace(/^\uFEFF/,'').replace(/\r\n?/g,'\n');
            if(/^WEBVTT(?:\s|$)/.test(clean))return clean;
            if(!/\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/.test(clean))throw Error('Invalid SRT or WebVTT subtitle file.');
            return 'WEBVTT\n\n'+clean.replace(/(\d{2}:\d{2}:\d{2}),(\d{3})/g,'$1.$2');
        }
        el('subtitle-import').addEventListener('click',()=>el('subtitle-file').click());
        el('subtitle-file').addEventListener('change',async()=>{
            const input=el('subtitle-file'),file=input.files?.[0];input.value='';if(!file)return;
            if(file.size>5*1024*1024){alert('Subtitle file exceeds 5 MB.');return;}
            const generation=subtitleGeneration;
            try{
                const content=subtitleVtt(await file.text());if(generation!==subtitleGeneration)return;
                clearLocalSubtitle();
                localSubtitleURL=URL.createObjectURL(new Blob([content],{type:'text/vtt'}));
                const track=document.createElement('track');track.kind='subtitles';track.label=file.name;track.src=localSubtitleURL;localSubtitle=track;
                track.addEventListener('error',()=>{if(localSubtitle===track){clearLocalSubtitle();refreshTracks();alert('Unable to load subtitle file.');}});
                video.append(track);track.track.mode='hidden';refreshTracks();
            }catch(e){alert(e.message||'Unable to read subtitle file.');}
        });
        function setBackend(type,value){
            clearLocalSubtitle();backendType=type;backend=value;selectedQuality='auto';captionDisabled=true;captionWanted=null;audioChosen=false;
            refreshTracks();
        }
        frame.addEventListener('pointermove',event=>{lastPointer=event.pointerType||'mouse';showChrome();});
        frame.addEventListener('pointerdown',event=>{lastPointer=event.pointerType||'mouse';if(event.target===video)frame.focus({preventScroll:true});});
        ui.addEventListener('focusin',showChrome);
        ui.addEventListener('focusout',()=>{setTimeout(showChrome,0);});
        video.addEventListener('click',()=>{if(lastPointer==='touch'&&!chromeVisible())showChrome();else togglePlayback();});
        video.addEventListener('dblclick',event=>{if(lastPointer!=='touch'){event.preventDefault();void toggleFullscreen();}});
        for(const event of ['loadedmetadata','durationchange','timeupdate','seeked'])video.addEventListener(event,updateProgress);
        for(const event of ['play','pause','ended','volumechange'])video.addEventListener(event,updateButtons);
        let trackRefreshPending=false;
        function scheduleTrackRefresh(){if(trackRefreshPending)return;trackRefreshPending=true;setTimeout(()=>{trackRefreshPending=false;refreshTracks();},0);}
        const observedTrackLists=new WeakSet();
        function observeTrackLists(){
            for(const list of [video.textTracks,video.audioTracks]){
                if(!list||observedTrackLists.has(list))continue;
                observedTrackLists.add(list);
                for(const event of ['addtrack','removetrack','change'])list.addEventListener?.(event,scheduleTrackRefresh);
            }
        }
        function lateTracks(){observeTrackLists();scheduleTrackRefresh();}
        for(const event of ['loadeddata','canplay','playing'])video.addEventListener(event,lateTracks);
        video.addEventListener('loadedmetadata',()=>{lateTracks();for(const delay of [250,1000,3000])setTimeout(lateTracks,delay);});
        observeTrackLists();
        action.addEventListener('click',togglePlayback);play.addEventListener('click',togglePlayback);
        mute.addEventListener('click',toggleMute);
        volume.addEventListener('input',()=>{const value=Number(volume.value);if(remoteMode()){if(remotePlayer.canControlVolume){remotePlayer.volumeLevel=value;remoteController.setVolumeLevel();if(value>0&&remotePlayer.isMuted)remoteController.muteOrUnmute();}}else{video.volume=value;video.muted=video.volume===0;}updateButtons();showChrome();});
        progress.addEventListener('input',()=>{scrubbing=true;paintRange();const duration=mediaDuration(),pos=Number(progress.value)/1000*duration;time.textContent=clock(pos)+' / '+clock(duration);});
        progress.addEventListener('change',()=>{try{const duration=mediaDuration();if(Number.isFinite(duration)){const position=Number(progress.value)/1000*duration;if(remoteMode())castSeek(position);else video.currentTime=position;}}catch{}scrubbing=false;updateProgress();showChrome();});
        progress.addEventListener('blur',()=>{scrubbing=false;updateProgress();});
        el('back').addEventListener('click',()=>{seek(-10);showChrome();});
        el('forward').addEventListener('click',()=>{seek(10);showChrome();});
        uiSpeed.addEventListener('change',()=>{speed.value=uiSpeed.value;video.playbackRate=Number(uiSpeed.value)||1;showChrome();});
        settingsButton.addEventListener('click',()=>togglePane('all'));
        sourceButton.addEventListener('click',()=>{if(!sourceButton.disabled)togglePane('source');});
        audioButton.addEventListener('click',()=>{if(!audioButton.disabled)togglePane('audio');});
        captionsButton.addEventListener('click',()=>{if(!captionsButton.disabled)togglePane('captions');});
        el('settings-close').addEventListener('click',()=>{const button=paneMode==='source'?sourceButton:paneMode==='audio'?audioButton:paneMode==='captions'?captionsButton:settingsButton;closePane();button.focus();});
        const downloadButton=el('download');
        let downloadJob=null, savedVideoUrl=null;
        const downloadPanel=document.createElement('div');
        downloadPanel.style.cssText='position:absolute;top:12px;right:12px;z-index:100;background:#17121f;color:white;padding:12px;border-radius:8px;width:120px;max-width:85%;box-sizing:border-box;text-align:center;font:14px sans-serif;font-variant-numeric:tabular-nums;pointer-events:auto';
        downloadPanel.hidden=true;
        const downloadStatus=document.createElement('div');downloadStatus.setAttribute('role','status');
        const saveVideo=document.createElement('a');saveVideo.textContent='Save Video';saveVideo.style.cssText='display:none;color:white;margin:8px 12px 0 0;text-decoration:underline';
        const stopDownload=document.createElement('button');stopDownload.type='button';stopDownload.textContent='Cancel';
        downloadPanel.append(downloadStatus,saveVideo,stopDownload);frame.append(downloadPanel);
        function downloadState(text){downloadPanel.hidden=false;downloadStatus.textContent=text;}
        function downloadPercent(n){const value=Math.max(0,Math.min(100,Math.floor(n)));downloadState(value+'%');downloadButton.title='Downloading '+value+'% — click to cancel';}
        function clearSavedVideo(){if(savedVideoUrl)URL.revokeObjectURL(savedVideoUrl);savedVideoUrl=null;saveVideo.removeAttribute('href');saveVideo.style.display='none';}
        stopDownload.addEventListener('click',()=>{if(downloadJob){downloadJob.abort();return;}clearSavedVideo();downloadPanel.hidden=true;});
        function offerVideo(blob,name){if(!blob.size)throw Error('Merged file is empty.');clearSavedVideo();savedVideoUrl=URL.createObjectURL(blob);saveVideo.href=savedVideoUrl;saveVideo.download=name;saveVideo.style.display='inline-block';downloadState('100%');stopDownload.textContent='Close';}
        saveVideo.addEventListener('click',()=>downloadState('Save requested — check browser downloads. Click Save Video again if needed.'));
        window.addEventListener('pagehide',event=>{if(!event.persisted){downloadJob?.abort();clearSavedVideo();}});
        const downloadBytes=(bytes)=> (bytes/1048576).toFixed(1)+' MB';
        async function downloadHls(source,signal){
            const limit=3000000000;
            const get=async(url)=>{const r=await fetch(url,{signal,credentials:'same-origin'});if(!r.ok)throw Error('Download HTTP '+r.status);return r;};
            let url=new URL(source,location.href),lines,audioUrl=null;
            for(let depth=0;depth<4;depth++){
                const r=await get(url);url=new URL(r.url||url);lines=(await r.text()).split(/\r?\n/).map(x=>x.trim());
                if(lines[0]!=='#EXTM3U')throw Error('Invalid HLS playlist.');
                if(lines.some(x=>/^#EXT-X-(?:SESSION-KEY|KEY):/i.test(x)&&!/METHOD=NONE(?:,|$)/i.test(x)))throw Error('Encrypted streams are not supported for download.');
                const variants=[];
                for(let i=0;i<lines.length;i++)if(lines[i].startsWith('#EXT-X-STREAM-INF:')){
                    const next=lines.slice(i+1).find(x=>x&&!x.startsWith('#'));
                    if(next)variants.push({url:new URL(next,url),group:lines[i].match(/(?:[:,])AUDIO="([^"]+)"/)?.[1],rate:Number(lines[i].match(/(?:[:,])BANDWIDTH=(\d+)/)?.[1]||Infinity)});
                }
                if(!lines.some(x=>x.startsWith('#EXT-X-STREAM-INF:')))break;
                if(!variants.length)throw Error('Separate audio renditions require server-side merging.');
                variants.sort((a,b)=>a.rate-b.rate);const chosen=variants[0];
                if(chosen.group){const renditions=lines.filter(x=>x.startsWith('#EXT-X-MEDIA:')&&/TYPE=AUDIO(?:,|$)/.test(x)&&x.match(/GROUP-ID="([^"]+)"/)?.[1]===chosen.group);renditions.sort((a,b)=>Number(/LANGUAGE="en(?:[-"][^,]*)?"|NAME="English/i.test(b))-Number(/LANGUAGE="en(?:[-"][^,]*)?"|NAME="English/i.test(a)));const uri=renditions[0]?.match(/URI="([^"]+)"/)?.[1];if(uri)audioUrl=new URL(uri,url);}
                url=chosen.url;lines=null;
            }
            if(!lines||!lines.includes('#EXT-X-ENDLIST'))throw Error('Only completed on-demand playlists can be downloaded.');
            if(lines.some(x=>/^#EXT-X-(?:BYTERANGE|DISCONTINUITY|GAP|I-FRAMES-ONLY)/.test(x)))throw Error('This playlist requires server-side merging.');
            const maps=lines.filter(x=>x.startsWith('#EXT-X-MAP:'));
            if(maps.length>1||maps.some(x=>/BYTERANGE/.test(x)))throw Error('This initialization layout requires server-side merging.');
            const segments=lines.filter(x=>x&&!x.startsWith('#'));
            if(!segments.length||segments.length>20000)throw Error('Invalid or oversized playlist.');
            const init=maps[0]?.match(/URI="([^"]+)"/)?.[1];
            if(maps.length&&!init)throw Error('Invalid initialization segment.');
            if(init)segments.unshift(init);
            const chunks=[];let bytes=0;
            for(let i=0;i<segments.length;i++){
                const target=new URL(segments[i],url);if(!['https:','http:'].includes(target.protocol))throw Error('Unsupported segment URL.');
                const r=await get(target);const reader=r.body?.getReader();if(!reader)throw Error('Streaming download unavailable.');
                while(true){const part=await reader.read();if(part.done)break;bytes+=part.value.byteLength;if(bytes>limit){await reader.cancel();throw Error('Download exceeds the 3 GB limit.');}chunks.push(part.value);}
                downloadPercent((i+1)*(audioUrl?65:100)/segments.length);
            }
            if(audioUrl){
                const ar=await get(audioUrl);const al=(await ar.text()).split(/\r?\n/).map(x=>x.trim());
                if(al[0]!=='#EXTM3U'||!al.includes('#EXT-X-ENDLIST')||al.some(x=>/^#EXT-X-(?:KEY|SESSION-KEY|BYTERANGE|DISCONTINUITY|GAP):/.test(x)))throw Error('Unsupported or encrypted audio playlist.');
                const am=al.filter(x=>x.startsWith('#EXT-X-MAP:'));if(am.length>1||am.some(x=>/BYTERANGE/.test(x)))throw Error('Unsupported audio initialization.');
                const ai=am[0]?.match(/URI="([^"]+)"/)?.[1];if(am.length&&!ai)throw Error('Invalid audio initialization.');
                const as=al.filter(x=>x&&!x.startsWith('#'));if(!as.length||as.length>20000)throw Error('Invalid audio playlist.');if(ai)as.unshift(ai);
                const ac=[];for(let i=0;i<as.length;i++){const r=await get(new URL(as[i],ar.url||audioUrl));const rd=r.body.getReader();while(true){const q=await rd.read();if(q.done)break;bytes+=q.value.byteLength;if(bytes>limit){await rd.cancel();throw Error('Combined download exceeds the 3 GB limit.');}ac.push(q.value);}downloadPercent(65+(i+1)*20/as.length);}
                downloadPercent(85);
                const base='https://cdn.jsdelivr.net/npm/@ffmpeg/ffmpeg@0.12.10/dist/esm/';
                const {FFmpeg}=await import(base+'index.js');const ff=new FFmpeg();ff.on('progress',({progress})=>{if(Number.isFinite(progress))downloadPercent(85+Math.max(0,Math.min(1,progress))*14);});
                const worker=URL.createObjectURL(new Blob(['import '+JSON.stringify(base+'worker.js')+';'],{type:'text/javascript'}));
                const abort=()=>ff.terminate();signal.addEventListener('abort',abort,{once:true});
                try{if(signal.aborted)throw Error('Cancelled');await ff.load({classWorkerURL:worker,coreURL:'https://cdn.jsdelivr.net/npm/@ffmpeg/core@0.12.6/dist/esm/ffmpeg-core.js',wasmURL:'https://cdn.jsdelivr.net/npm/@ffmpeg/core@0.12.6/dist/esm/ffmpeg-core.wasm'});
                downloadPercent(85);await ff.writeFile('video',new Uint8Array(await new Blob(chunks).arrayBuffer()));await ff.writeFile('audio',new Uint8Array(await new Blob(ac).arrayBuffer()));
                downloadPercent(85);const code=await ff.exec(['-i','video','-i','audio','-map','0:v:0','-map','1:a:0','-c','copy','output.mp4']);if(code!==0)throw Error('MP4 merging failed: incompatible codecs.');
                const data=await ff.readFile('output.mp4');if(signal.aborted)throw Error('Cancelled');offerVideo(new Blob([data],{type:'video/mp4'}),downloadFilename(externalPageTitle(),'mp4'));
                }finally{signal.removeEventListener('abort',abort);ff.terminate();URL.revokeObjectURL(worker);}return;
            }
            offerVideo(new Blob(chunks,{type:init?'video/mp4':'video/mp2t'}),downloadFilename(externalPageTitle(),init?'mp4':'ts'));
        }
        downloadButton.addEventListener('click',async()=>{
            if(!<?=json_encode($canDownload)?>)return;
            if(downloadJob){downloadJob.abort();return;}
            if(!current||!active||!started){window.alert('Start playback before downloading.');return;}
            const source=new URL(current.dataset.url,location.href);
            if(engine==='hls'||detected(source,current.dataset.mime)==='hls'){
                const job=new AbortController();downloadJob=job;const original=downloadButton.innerHTML, title=downloadButton.title, label=downloadButton.getAttribute('aria-label');
                clearSavedVideo();stopDownload.textContent='Cancel';downloadPercent(0);downloadButton.title='Downloading — click to cancel';
                try{await downloadHls(current.dataset.playbackUrl||active,job.signal);}catch(e){downloadState(job.signal.aborted?'Download cancelled.':'Download failed: '+(e.message||String(e)));stopDownload.textContent='Close';}
                finally{downloadJob=null;downloadButton.innerHTML=original;downloadButton.title=title;if(label===null)downloadButton.removeAttribute('aria-label');else downloadButton.setAttribute('aria-label',label);}
                return;
            }
            const url=new URL(current.dataset.downloadUrl||active,location.href);
            if(url.origin===location.origin&&url.searchParams.get('view')==='media')url.searchParams.set('download','1');
            const link=document.createElement('a');link.href=url.href;link.download=downloadFilename(externalPageTitle(),downloadExtension(source,current.dataset.mime));link.target='_blank';link.rel='noopener noreferrer';
            document.body.append(link);link.click();link.remove();
        });
        // Export the active HTTP media route, never a MediaSource blob.
        function externalMedia(){
            if(!current||!active)throw Error('Select a video source first.');
            const url=new URL(active,location.href);
            if(!['https:','http:'].includes(url.protocol)||url.username||url.password)throw Error('No transferable video URL.');
            return url.href;
        }
        function externalPlaybackUrl(){
            if(!current||!active)throw Error('Select a video source first.');
            if(!current.dataset.externalUrl)throw Error(current.dataset.externalError||'Unable to create protected playback ticket.');
            const url=new URL(current.dataset.externalUrl,location.origin);
            // The browser's visible origin is authoritative behind TLS reverse proxies.
            url.protocol=location.protocol;url.host=location.host;
            if(url.origin!==location.origin||! /\/stream\.php(?:\/[^/]+)?$/.test(url.pathname)||!url.searchParams.get('ticket'))throw Error('Invalid protected playback route.');
            return url.href;
        }
        const externalStatus=el('external-status'),externalInput=el('external-url');
        el('external').addEventListener('click',()=>{
            try{externalInput.value=externalPlaybackUrl();externalStatus.textContent='Open the named M3U playlist in VLC to retain the title. Raw URLs may display the ticket instead.';togglePane('external');}
            catch(e){window.alert(e.message);}
        });
        el('vlc').addEventListener('click',()=>{
            if(!<?=json_encode($canDownload)?>)return;
            try{const url=externalPlaybackUrl();externalInput.value=url;el('m3u').click();externalStatus.textContent='Open '+externalPlaylistFilename(externalPageTitle())+' with VLC to retain the title.';}catch(e){externalStatus.textContent=e.message;}
        });
        el('m3u').addEventListener('click',()=>{
            if(!<?=json_encode($canDownload)?>)return;
            try{const url=externalPlaybackUrl();externalInput.value=url;
                const playlistTitle=externalPageTitle(),playlistFilename=externalPlaylistFilename(playlistTitle);
                const playlist=new Blob(['#EXTM3U\r\n#EXTINF:-1,'+playlistTitle+'\r\n#EXTVLCOPT:meta-title='+playlistTitle+'\r\n'+url+'\r\n'],{type:'audio/x-mpegurl;charset=utf-8'});
                const object=URL.createObjectURL(playlist),link=document.createElement('a');link.href=object;link.download=playlistFilename;document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(object),60000);externalStatus.textContent='Open the downloaded M3U in VLC, PotPlayer or MPV.';
            }catch(e){externalStatus.textContent=e.message;}
        });
        el('copy-url').addEventListener('click',async()=>{
            try{externalInput.value=externalPlaybackUrl();await navigator.clipboard.writeText(externalInput.value);externalStatus.textContent='Copied raw URL. VLC may display the ticket instead of the title; use the named M3U for title metadata.';}catch(e){externalInput.focus();externalInput.select();externalStatus.textContent='Press Ctrl+C to copy the selected URL.';}
        });
        // Google Cast: the receiver opens an authorized media URL itself.
        // Never pass a browser-only session ticket or a MediaSource blob.
        function castMedia(){
            if(!current||!active)throw Error('Select a video source first.');
            const mime=streamHint(engine,current.dataset.mime,current.dataset.url).toLowerCase();
            if(engine==='dash'){
                if(current.dataset.directAllowed!=='1')throw Error('This DASH source requires browser-only authorization and cannot be cast.');
                const url=new URL(current.dataset.url);
                if(url.protocol!=='https:'||url.username||url.password)throw Error('This source cannot be cast.');
                return {url:url.href,mime:'application/dash+xml'};
            }
            if(!['application/vnd.apple.mpegurl','video/mp4','video/webm','audio/mp4','audio/mpeg'].includes(mime))
                throw Error('This source format is not supported for TV casting. Try an HLS or MP4 source.');
            const url=new URL(externalPlaybackUrl());
            if(url.protocol!=='https:')throw Error('Open GameChanger OTT over HTTPS to cast.');
            // The installed stream endpoint supports signed external tickets and
            // rewrites HLS children. Use its canonical path for TV HTTP clients.
            url.pathname=url.pathname.replace(/(\/stream\.php)\/.*$/,'$1');
            url.searchParams.set('cast','1');
            return {url:url.href,mime};
        }
        function syncCast(){
            if(!remoteMode())return;
            const r=remotePlayer;
            if(!r.isConnected){if(castLoaded||!castContext.getCurrentSession())resumeLocalFromCast();return;}
            if(r.isMediaLoaded&&r.playerState!=='IDLE'){
                if(r.mediaInfo?.contentId&&r.mediaInfo.contentId!==castContentId){
                    if(castLoaded)resumeLocalFromCast();return;
                }
                castLoaded=true;
                if(Number.isFinite(r.currentTime)&&r.currentTime>=0)castPosition=r.currentTime;
                if(Number.isFinite(r.duration)&&r.duration>0)castDuration=r.duration;
                castPaused=r.isPaused===true;
            }
            const state=r.playerState;
            const label=castFinished?'Finished on '+castDevice:'Casting to '+castDevice+(state==='BUFFERING'?' · Buffering':castPaused?' · Paused':'');
            if(castState.textContent!==label){castState.textContent=label;status.textContent=label;}
            updateButtons();updateProgress();
            if(castLoaded)frame.dispatchEvent(new CustomEvent('gc:cast-progress',{detail:{seconds:castPosition,duration:castDuration,ended:castFinished}}));
        }
        function resumeLocalFromCast(){
            if(!castActive)return;
            const source=castSource,position=castPosition,paused=castPaused||castFinished;
            frame.dispatchEvent(new CustomEvent('gc:cast-progress',{detail:{seconds:position,duration:castDuration,ended:castFinished}}));
            if(castPoll!==null){clearInterval(castPoll);castPoll=null;}
            castActive=false;castLoaded=false;castFinished=false;castSource=null;castSession=null;castContentId='';delete frame.dataset.gcCasting;
            castButton.setAttribute('aria-pressed','false');castButton.title='Cast video to TV';castButton.setAttribute('aria-label',castButton.title);
            castState.hidden=true;mode='ready';engineSelect.disabled=autoSwitch.disabled=false;retry.disabled=false;
            refreshTracks();updateButtons();
            if(source)void open(source,position,true,null,false,false,paused);
        }
        function suspendLocalForCast(){
            // The receiver accepted the load: stop the local stream and its
            // timers without losing the selected source or the Cast session.
            castActive=true;castAcceptedAt=Date.now();castFinished=false;frame.dataset.gcCasting='1';++run;resetting=true;
            clearTimeout(timer);clearTimeout(stallTimer);clearTimeout(nextTimer);timer=stallTimer=nextTimer=null;
            if(destroy){try{destroy();}catch{}destroy=null;}
            video.pause();video.removeAttribute('src');video.load();
            started=false;failure=false;resetting=false;
            closePane();refreshTracks();engineSelect.disabled=autoSwitch.disabled=retry.disabled=true;
            mode='casting';frame.classList.remove('gc-loading');center.hidden=true;spinner.hidden=true;action.hidden=true;
            transport.hidden=false;ui.classList.remove('gc-busy');
            castButton.setAttribute('aria-pressed','true');castButton.title='Stop casting';castButton.setAttribute('aria-label',castButton.title);
            castState.hidden=false;castState.textContent='Casting to '+castDevice;status.textContent=castState.textContent;
            updateButtons();updateProgress();showChrome();
            castPoll=setInterval(onRemoteState,1000);
        }
        function initCast(available){
            if(!available||castReady)return;
            try{
                const framework=window.cast.framework;
                castContext=framework.CastContext.getInstance();
                castContext.setOptions({receiverApplicationId:window.chrome.cast.media.DEFAULT_MEDIA_RECEIVER_APP_ID,autoJoinPolicy:window.chrome.cast.AutoJoinPolicy.ORIGIN_SCOPED});
                remotePlayer=new framework.RemotePlayer();
                remoteController=new framework.RemotePlayerController(remotePlayer);
                remoteController.addEventListener(framework.RemotePlayerEventType.ANY_CHANGE,syncCast);
                castContext.addEventListener(framework.CastContextEventType.SESSION_STATE_CHANGED,event=>{
                    if(castActive&&[framework.SessionState.SESSION_ENDED,framework.SessionState.SESSION_START_FAILED].includes(event.sessionState))resumeLocalFromCast();
                });
                castReady=true;
            }catch{castReady=false;}
        }
        if(<?=json_encode($canCast)?>){
        window.__onGCastApiAvailable=initCast;
        if(window.cast?.framework&&window.chrome?.cast?.isAvailable)initCast(true);
        else{const castScript=document.createElement('script');castScript.nonce=scriptNonce;castScript.async=true;castScript.src='https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1';document.head.append(castScript);}
        }
        castButton.addEventListener('click',async()=>{
            if(!<?=json_encode($canCast)?>)return;
            if(castPending)return;
            if(castActive){
                try{castContext.endCurrentSession(true);resumeLocalFromCast();}
                catch(e){window.alert('Cast: '+(e.message||String(e)));}
                return;
            }
            if(!castReady){
                try{
                    if(video.remote&&typeof video.remote.prompt==='function'){await video.remote.prompt();return;}
                    if(typeof video.webkitShowPlaybackTargetPicker==='function'){video.webkitShowPlaybackTargetPicker();return;}
                    throw Error('Casting unavailable. Open GameChanger OTT in Chrome on the same network as a compatible Google Cast TV.');
                }catch(e){window.alert('Cast: '+(e.message||String(e)));}
                return;
            }
            castPending=true;castButton.disabled=true;
            let source=null,position=0,wasPaused=true,loading=false;
            try{
                if(!current||!active)throw Error('Select a video source first.');
                if(!castContext.getCurrentSession())await castContext.requestSession();
                const session=castContext.getCurrentSession();if(!session)return;
                const mediaRoute=castMedia();
                source=current;position=Number(video.currentTime)||rememberPosition();wasPaused=video.paused;
                const media=new window.chrome.cast.media.MediaInfo(mediaRoute.url,mediaRoute.mime);
                media.streamType=isLive?window.chrome.cast.media.StreamType.LIVE:window.chrome.cast.media.StreamType.BUFFERED;
                if(window.chrome.cast.media.GenericMediaMetadata){
                    media.metadata=new window.chrome.cast.media.GenericMediaMetadata();
                    media.metadata.title=externalPageTitle();
                    const poster=document.querySelector('.gc-now-poster')?.src;
                    if(poster&&poster.startsWith('https://')&&window.chrome.cast.Image)media.metadata.images=[new window.chrome.cast.Image(poster)];
                }
                const request=new window.chrome.cast.media.LoadRequest(media);if(!isLive)request.currentTime=position;request.autoplay=true;
                castHandoff=loading=true;video.pause();
                await session.loadMedia(request);
                if(castContext.getCurrentSession()!==session)throw Error('The television disconnected before playback started.');
                castSource=source;castSession=session;castContentId=mediaRoute.url;castPosition=position;castDuration=Number(video.duration)||0;castPaused=false;castLoaded=false;
                castDevice=session.getCastDevice()?.friendlyName||'TV';
                castHandoff=false;suspendLocalForCast();syncCast();
            }catch(e){
                castHandoff=false;
                if(loading&&source&&!castActive)void open(source,position,true,null,false,false,wasPaused);
                if(e?.code!=='cancel'&&e?.code!=='CANCEL')window.alert('Cast: '+(e?.description||e?.message||String(e)));
            }finally{castHandoff=false;castPending=false;castButton.disabled=false;}
        });
        // A receiver can finish or error without changing its connection.
        // Preserve the last known position and restore local playback on error.
        function onRemoteState(){
            if(!remoteMode())return;
            const media=castSession?.getMediaSession?.();
            const reason=media?.idleReason;
            if(!castLoaded&&Date.now()-castAcceptedAt>30000){
                try{castContext.endCurrentSession(true);}catch{}resumeLocalFromCast();window.alert('The TV did not start the video. Local playback was restored.');return;
            }
            if(remotePlayer.playerState==='IDLE'){
                if(reason==='ERROR'||reason==='CANCELLED'||reason==='INTERRUPTED'){
                    try{castContext.endCurrentSession(true);}catch{}resumeLocalFromCast();return;
                }
                if(!castFinished&&reason==='FINISHED'){
                    castFinished=true;castPosition=castDuration||castPosition;castPaused=true;
                    frame.dispatchEvent(new CustomEvent('gc:cast-progress',{detail:{seconds:castPosition,duration:castDuration,ended:true}}));
                    castState.textContent='Finished on '+castDevice;updateButtons();updateProgress();
                }
            }
        }
        full.addEventListener('click',()=>void toggleFullscreen());
        document.addEventListener('fullscreenchange',refreshFullscreen);
        document.addEventListener('webkitfullscreenchange',refreshFullscreen);
        document.addEventListener('keydown',event=>{
            if(event.altKey||event.ctrlKey||event.metaKey||event.shiftKey||event.target?.matches?.('input,select,button,textarea,[contenteditable]'))return;
            if(status.dataset.silent!=='1'&&!frame.contains(event.target))return;
            const key=event.key.toLowerCase();
            if(key===' '||key==='k'){event.preventDefault();togglePlayback();}
            else if(key==='arrowleft'){event.preventDefault();seek(-10);showChrome();}
            else if(key==='arrowright'){event.preventDefault();seek(10);showChrome();}
            else if(key==='m'){event.preventDefault();toggleMute();}
            else if(key==='f'){event.preventDefault();void toggleFullscreen();}
            else if(key==='escape'&&!pane.hidden)closePane();
        });
        // Pointer activation should not retain focus and prevent mouse idle hide.
        ui.addEventListener('click',event=>{if(event.detail>0&&event.target.closest('button,a'))event.target.closest('button,a').blur();});
        ui.classList.add('gc-busy');video.controls=false;ui.hidden=false;frame.classList.add('gc-embed-ready');updateButtons();updateProgress();refreshTracks();showChrome();
        return {loadCaptions,setStatus,setBackend,refreshTracks,setSource:refreshSources,seekRemote(delta){if(!remoteMode())return false;castSeek(castPosition+delta);return true;},clear(){clearProvider();clearTimeout(hideTimer);backend=null;}};
    }
    const embedUI=setupEmbedControls();
    function report(message,terminal=false){
        const silent=status.dataset.silent==='1';
        status.classList.toggle('playback-failed',silent&&terminal);
        status.textContent=silent&&terminal?'No available source could be played.':message;
        embedUI?.setStatus(message,terminal);
    }
    function shortCode(value){return String(value??'').replace(/[^a-z0-9_.-]/gi,'').slice(0,60);}
    function streamHint(kind,mime,rawUrl){
        const declared=String(mime||'').split(';',1)[0].trim();
        if(kind==='hls')return 'application/vnd.apple.mpegurl';
        if(kind==='dash')return 'application/dash+xml';
        if(kind==='ts')return 'video/mp2t';
        if(kind==='flv')return 'video/x-flv';
        if(declared&&declared.toLowerCase()!=='application/octet-stream')return declared;
        try{const path=new URL(rawUrl).pathname.toLowerCase();if(/\.(mp4|m4v)$/.test(path))return 'video/mp4';if(/\.mkv$/.test(path))return 'video/x-matroska';if(/\.webm$/.test(path))return 'video/webm';}catch{}
        return '';
    }
    // Android's GameChanger bot exposes GCStreamProbe inside its playback WebView.
    // Announce the exact selected/failover URL instead of making the bot infer it
    // from MediaSource blobs. Normal browsers simply receive the DOM event.
    let lastPublishedRun=-1;
    function protectedStream(button){
        try{
            const url=new URL(button.dataset.externalUrl,location.href);
            if(!/\/stream\.php(?:\/[^/]+)?$/.test(url.pathname)||!url.searchParams.get('ticket'))return null;
            url.protocol=location.protocol;url.host=location.host;
            if(url.origin!==location.origin||url.username||url.password)return null;
            url.pathname=url.pathname.replace(/(\/stream\.php)\/.*$/,'$1');
            return url;
        }catch{return null;}
    }
    function offerNative(button,kind,source){
        const bridge=window.GCStreamProbe;
        if(!bridge||typeof bridge.report!=='function'||kind==='dash'||kind==='flv')return null;
        const url=protectedStream(button);
        if(!url||url.protocol!=='https:')return null;
        let mime=streamHint(kind,button.dataset.mime,source.href).toLowerCase();
        if(kind==='native'&&/\.(mp4|m4v)$/i.test(source.pathname))mime='video/mp4';
        if(!['video/mp4','video/mp2t','application/vnd.apple.mpegurl'].includes(mime))return null;
        try{bridge.report(url.href,mime);return url.href;}catch{return null;}
    }
    function publishStream(rawUrl,mime,kind,language,phase){
        // Do not announce speculative sources to native WebView bridges.
        if(phase!=='playing'||!started||failure||resetting||!current||video.readyState<2)return;
        let url;
        try{url=new URL(rawUrl,location.href);if(url.protocol!=='https:')return;}catch{return;}
        const hint=streamHint(kind,mime,current?.dataset.url||url.href);
        // Native playback does not share the WebView PHP session. Use the
        // existing independently authorized gateway ticket, not the browser URL.
        // DASH remains direct because the gateway does not rewrite MPD children.
        if(kind!=='dash'){
            url=protectedStream(current);
            if(!url)return;
        }else if(current.dataset.directAllowed!=='1')return;
        if(lastPublishedRun===run)return;
        lastPublishedRun=run;
        const detail={url:url.href,mime:hint,engine:String(kind||'native'),language:String(language||'Unknown').slice(0,80),phase:String(phase||'selected')};
        const frame=document.getElementById('gc-player-frame');
        if(frame){frame.dataset.gcStreamUrl=detail.url;frame.dataset.gcStreamMime=detail.mime;frame.dataset.gcStreamEngine=detail.engine;}
        try{document.dispatchEvent(new CustomEvent('gamechanger:stream',{detail}));}catch{}
        try{window.postMessage({type:'gamechanger-stream',...detail},location.origin);}catch{}
        try{if(window.GCStreamProbe&&typeof window.GCStreamProbe.report==='function')window.GCStreamProbe.report(detail.url,detail.mime||detail.engine);}catch{}
    }
    function library(which){
        const config=libraries[which];
        if(window[config.global])return Promise.resolve(window[config.global]);
        if(pending.has(which))return pending.get(which);
        const promise=new Promise((resolve,reject)=>{
            const script=document.createElement('script');
            script.src=config.url;script.nonce=scriptNonce;script.async=true;
            script.crossOrigin='anonymous';script.referrerPolicy='no-referrer';
            const timeout=setTimeout(()=>finish(false),15000);
            function finish(ok){
                clearTimeout(timeout);script.onload=script.onerror=null;
                if(ok&&window[config.global])resolve(window[config.global]);
                else{script.remove();reject(new Error(which.toUpperCase()+' playback library could not load. Check Internet access and reload.'));}
            }
            script.onload=()=>finish(true);script.onerror=()=>finish(false);
            document.head.appendChild(script);
        });
        pending.set(which,promise);
        promise.catch(()=>pending.delete(which));
        return promise;
    }
    function detected(url,mime){
        let path=url.pathname.toLowerCase();
        try{path=decodeURIComponent(path);}catch{}
        const hint=String(mime||'').toLowerCase();
        if(/\.m3u8?(?:\/|$)/.test(path)||/mpegurl|vnd\.apple\.mpegurl/.test(hint))return 'hls';
        if(/\.mpd(?:\/|$)/.test(path)||/dash\+xml/.test(hint))return 'dash';
        if(/\.(?:ts|m2ts|mts)(?:\/|$)/.test(path)||/mp2t/.test(hint))return 'ts';
        if(/\.flv(?:\/|$)/.test(path)||/x-flv/.test(hint))return 'flv';
        const format=(url.searchParams.get('format')||url.searchParams.get('type')||'').toLowerCase();
        if(['hls','m3u8'].includes(format))return 'hls';
        if(['dash','mpd'].includes(format))return 'dash';
        if(['ts','mpegts','m2ts'].includes(format))return 'ts';
        if(format==='flv')return 'flv';
        return 'native';
    }
    function knownDirect(url,mime){
        let path=url.pathname.toLowerCase();
        try{path=decodeURIComponent(path);}catch{}
        const type=String(mime||'').toLowerCase().split(';',1)[0].trim();
        return /\.(?:mp4|m4v|webm|ogv|ogg|mov|mkv|avi|mp3|m4a|wav|flac)(?:\/|$)/.test(path)
            ||/^(?:video\/(?:mp4|webm|ogg|quicktime|x-matroska|x-msvideo)|audio\/(?:mpeg|mp4|ogg|wav|flac))$/.test(type);
    }
    function reset(){
        resetting=true;clearTimeout(timer);clearTimeout(stallTimer);clearTimeout(nextTimer);timer=stallTimer=nextTimer=null;
        opaqueHlsFallback=false;reported=null;
        embedUI?.clear();
        if(destroy){try{destroy();}catch{}destroy=null;}
        video.pause();video.removeAttribute('src');video.load();
        embedUI?.setBackend('native',null);
        started=false;failure=false;resetting=false;
    }
    function rememberPosition(){
        if(isLive)return 0;
        if(Number.isFinite(video.currentTime)&&video.currentTime>0&&started)lastPosition=video.currentTime;
        return Math.max(0,lastPosition,resumeAt);
    }
    function nextSource(){
        const n=buttons.indexOf(current);
        const order=buttons.slice(n+1).concat(buttons.slice(0,n+1));
        const available=order.filter(b=>!attempted.has(b)&&b.dataset.runtimeRejected!=='1');
        return available.find(b=>b.dataset.matchStatus==='matched')||available[0]||null;
    }
    function fail(message,id){
        if(id!==run||failure||castActive||castHandoff)return;
        if(current&&directRoute&&!routeTried.has(current)){
            const button=current,position=rememberPosition();routeTried.add(button);
            report('Direct playback failed; trying the signed media gateway…');
            void open(button,position,false,engine,false,true);return;
        }
        if(!started){sourceFeedback(current,'failed');if(current)current.dataset.proven='0';}
        failure=true;clearTimeout(timer);clearTimeout(stallTimer);
        timer=stallTimer=null;
        const next=autoSwitch.checked?nextSource():null;
        if(next){
            const position=rememberPosition();
            report(message+' Switching to the next source ('+(attempted.size+1)+'/'+buttons.length+')…');
            nextTimer=setTimeout(()=>{
                if(id!==run||!failure)return;
                if(!autoSwitch.checked){report(message+' Auto switch disabled. Choose a source or retry.');return;}
                engineSelect.value='auto';void open(next,position,false);
            },150);
        }else if(autoSwitch.checked&&discoveryPending){
            report('Selecting additional playback sources…');
        }else if(autoSwitch.checked&&lookupURL&&recoverStable()){
            return;
        }else{
            report(message+(autoSwitch.checked?' All available sources have been tried.':' Auto switch is off.')+' Choose another engine or retry.',true);
        }
    }
    function startStallWatch(){
        if(stallTimer||!current||resetting||failure||castActive||castHandoff||video.paused||video.ended)return;
        const id=run;
        stallTimer=setTimeout(()=>{
            stallTimer=null;
            if(id===run&&!video.paused&&!video.ended&&!failure)fail('Playback stalled for 25 seconds.',id);
        },25000);
    }
    function restorePosition(){
        if(!resumeAt||!Number.isFinite(video.duration)||video.duration<=0)return;
        try{
            const target=Math.min(resumeAt,Math.max(0,video.duration-0.5));
            // Seek only when metadata is available. Some sources cannot seek.
            video.currentTime=target;lastPosition=target;resumeAt=0;
        }catch{}
    }
    function tryOpaqueHls(id){
        if(id!==run||failure||started||engine!=='native'||!opaqueHlsFallback||!current)return false;
        opaqueHlsFallback=false;
        const button=current,position=rememberPosition();
        report('Trying HLS for this extensionless source…');
        // One alternate format attempt, not another authorization attempt.
        void open(button,position,false,'hls');
        return true;
    }
    async function tryPlay(id,manual=false){
        if(id!==run||failure||castActive||castHandoff)return;
        if(holdPlayback&&!manual){clearTimeout(timer);timer=null;report('Ready — press Play in the video player.');return;}
        holdPlayback=false;
        try{await video.play();}
        catch(e){
            if(id!==run||failure)return;
            if(e?.name==='NotAllowedError'){
                // Mobile browsers may permit muted autoplay but block audible autoplay.
                if(!manual&&!video.muted){
                    video.muted=true;
                    try{await video.play();return;}
                    catch(fallback){
                        if(id!==run||failure)return;
                        if(fallback?.name==='NotSupportedError'){if(!tryOpaqueHls(id))fail('This browser cannot open the selected source.',id);return;}
                        if(fallback?.name==='AbortError')return;
                    }
                }
                clearTimeout(timer);timer=null;report('Ready — press Play in the video player.');
            }
            else if(e?.name==='NotSupportedError'){if(!tryOpaqueHls(id))fail('This browser cannot open the selected source.',id);}
            else if(e?.name!=='AbortError')report('Press Play or wait for the selected source to load.');
        }
    }
    function connectNative(url,id){
        if(id!==run)return;
        video.src=url;video.load();void tryPlay(id);
    }
    async function open(button,position=0,newCycle=true,forcedEngine=null,manualLanguage=false,forceGateway=false,startPaused=false){
        if(castActive||castHandoff)return;
        if(!button||button.dataset.runtimeRejected==='1')return;
        const id=++run;reset();current=button;holdPlayback=startPaused;
        if(lookupFrame)lookupFrame.dataset.gcRuntimeRejected='0';
        embedUI?.setSource();void embedUI?.loadCaptions(button.dataset.captions);
        if(newCycle){attempted=new Set();routeTried=new Set();}attempted.add(button);
        resumeAt=isLive?0:Math.max(0,Number(position)||0);lastPosition=resumeAt;
        buttons.forEach(b=>{b.classList.toggle('secondary',b!==button);b.setAttribute('aria-pressed',String(b===button));});
        retry.disabled=false;back.disabled=false;forward.disabled=false;
        let sourceUrl,url;
        try{
            sourceUrl=new URL(button.dataset.url);
            url=new URL(button.dataset.playbackUrl||button.dataset.url,location.href);
            if(sourceUrl.protocol!=='https:'||sourceUrl.username||sourceUrl.password||url.username||url.password)throw new Error();
            if(url.origin!==location.origin&&url.protocol!=='https:')throw new Error();
        }
        catch{fail('The source does not have a valid HTTPS video URL.',id);return;}
        const selected=engineSelect.value;
        engine=forcedEngine||(selected==='auto'?detected(sourceUrl,button.dataset.mime):selected);
        directRoute=!forceGateway&&!routeTried.has(button)&&button.dataset.directAllowed==='1'&&url.href!==sourceUrl.href;
        active=directRoute?sourceUrl.href:url.href;
        // Android destroys this document at native READY. Until then avoid
        // competing with the native reader for the same provider connection.
        if(window.GCStreamProbe&&engine!=='dash'){
            const external=protectedStream(button);
            if(external){active=external.href;directRoute=false;}
            const offered=!forcedEngine&&selected==='auto'&&offerNative(button,engine,sourceUrl);
            if(offered){
                report('Opening Android player…');
                await new Promise(resolve=>{timer=setTimeout(resolve,9000);});
                if(id!==run||failure)return;
                timer=null;
                // A rejected candidate is blacklisted by the app. Give the
                // next ranked source a chance before falling back to WebView.
                const next=attempted.size===1&&autoSwitch.checked&&nextSource();
                if(next)return open(next,position,false);
            }
        }
        reported=active;
        // Signed or one-use URLs must not be consumed by a HEAD probe.
        // Unknown formats use native playback, then one HLS format fallback.
        if(!forcedEngine&&selected==='auto'&&engine==='native'&&!knownDirect(sourceUrl,button.dataset.mime))opaqueHlsFallback=true;
        const language=String(button.dataset.language||'Unknown').slice(0,80);
        report(manualLanguage?'Loading selected language: '+language+'…':'Opening video…');
        const startupTimeout=button.dataset.cached==='1'?6000:directRoute?20000:(url.origin===location.origin?95000:(embedUI?25000:35000));
        const startupDeadline=performance.now()+startupTimeout;
        const checkStartup=()=>{
            if(id!==run||started||failure)return;
            const remaining=startupDeadline-performance.now();
            if(remaining<=0){fail('The source did not start within '+(startupTimeout/1000)+' seconds.',id);return;}
            if(lookupURL&&autoSwitch.checked&&nextSource()&&video.readyState===0){
                fail('The source is taking too long to respond.',id);return;
            }
            timer=setTimeout(checkStartup,Math.max(1,remaining));
        };
        timer=setTimeout(checkStartup,lookupURL?Math.min(startupTimeout,6500):startupTimeout);
        try{
            if(engine==='native'){connectNative(active,id);return;}
            if(engine==='hls'){
                // Native HLS is preferred on platforms that expose it.
                if(!forcedEngine&&!window.MediaSource&&!window.ManagedMediaSource&&(video.canPlayType('application/vnd.apple.mpegurl')||video.canPlayType('application/x-mpegURL'))){
                    connectNative(active,id);return;
                }
                const Hls=await library('hls');if(id!==run)return;
                if(!Hls.isSupported()){if(video.canPlayType('application/vnd.apple.mpegurl')||video.canPlayType('application/x-mpegURL')){connectNative(active,id);return;}throw new Error('This browser does not support HLS media extensions.');}
                const h=new Hls({
                    enableWorker:true,enableSoftwareAES:true,lowLatencyMode:false,enableCEA708Captions:true,enableWebVTT:true,renderTextTracksNatively:true,
                    backBufferLength:isLive?10:30,maxBufferLength:isLive?18:60,maxMaxBufferLength:isLive?36:120,
                    ...(isLive?{liveSyncDurationCount:3,liveMaxLatencyDurationCount:7}:{} ),maxBufferHole:0.5,
                    appendErrorMaxRetry:3,nudgeMaxRetry:5,manifestLoadingTimeOut:directRoute?18000:85000,manifestLoadingMaxRetry:1,
                    fragLoadPolicy:{default:{maxTimeToFirstByteMs:10000,maxLoadTimeMs:30000,
                        timeoutRetry:{maxNumRetry:2,retryDelayMs:500,maxRetryDelayMs:15000},
                        errorRetry:{maxNumRetry:2,retryDelayMs:1000,maxRetryDelayMs:15000}}}
                });
                destroy=()=>h.destroy();
                let recovered=false;
                h.on(Hls.Events.ERROR,(_event,data)=>{
                    if(id!==run||!data.fatal)return;
                    if(data.type===Hls.ErrorTypes.MEDIA_ERROR&&!recovered){recovered=true;h.recoverMediaError();return;}
                    const http=Number(data.response?.code||0);
                    fail('HLS failed ('+shortCode(data.details||data.type||'error')+(http?' / HTTP '+http:'')+'). Check source availability, gateway access and browser codecs.',id);
                });
                h.on(Hls.Events.MANIFEST_PARSED,()=>{if(id!==run)return;embedUI?.refreshTracks();void tryPlay(id);});
                if(embedUI)for(const event of [Hls.Events.AUDIO_TRACKS_UPDATED,Hls.Events.SUBTITLE_TRACKS_UPDATED,Hls.Events.LEVELS_UPDATED,Hls.Events.AUDIO_TRACK_SWITCHED,Hls.Events.SUBTITLE_TRACK_SWITCH,Hls.Events.LEVEL_LOADED,Hls.Events.NON_NATIVE_TEXT_TRACKS_FOUND,Hls.Events.SUBTITLE_TRACK_LOADED,Hls.Events.MEDIA_ATTACHED,Hls.Events.LEVEL_SWITCHED])if(event)h.on(event,()=>{if(id===run)embedUI.refreshTracks();});
                embedUI?.setBackend('hls',h);h.loadSource(active);h.attachMedia(video);return;
            }
            if(engine==='dash'){
                const dash=await library('dash');if(id!==run)return;
                if(!window.MediaSource&&!window.ManagedMediaSource)throw new Error('This browser does not support DASH media extensions.');
                const player=dash.MediaPlayer().create();
                destroy=()=>player.reset();
                player.on(dash.MediaPlayer.events.ERROR,e=>fail('DASH playback failed (code '+(shortCode(e?.error?.code)||'unknown')+'). Check provider CORS and codec support.',id));
                player.on(dash.MediaPlayer.events.STREAM_INITIALIZED,()=>{if(id!==run)return;embedUI?.refreshTracks();void tryPlay(id);});
                if(embedUI)for(const event of [dash.MediaPlayer.events.TEXT_TRACKS_ADDED,dash.MediaPlayer.events.TRACK_CHANGE_RENDERED,dash.MediaPlayer.events.PERIOD_SWITCH_COMPLETED])if(event)player.on(event,()=>{if(id===run)embedUI.refreshTracks();});
                embedUI?.setBackend('dash',player);player.initialize(video,active,false);return;
            }
            if(engine==='ts'||engine==='flv'){
                const mpegts=await library('ts');if(id!==run)return;
                if(!mpegts.isSupported())throw new Error('This browser does not support transport-stream media extensions.');
                const player=mpegts.createPlayer({type:engine==='flv'?'flv':'mpegts',isLive,url:active},{enableWorker:false});
                destroy=()=>{try{player.unload();}catch{}try{player.detachMediaElement();}catch{}player.destroy();};
                player.on(mpegts.Events.ERROR,(type,detail)=>fail('Transport-stream playback failed ('+shortCode(type)+' / '+shortCode(detail)+'). Check gateway access and codec support.',id));
                player.attachMediaElement(video);player.load();void tryPlay(id);return;
            }
            throw new Error('Unsupported playback engine.');
        }catch(e){if(id===run)fail(e instanceof Error?e.message:'Unable to initialize the playback engine.',id);}
    }
    buttons.forEach(button=>button.addEventListener('click',()=>void open(button,rememberPosition(),true)));
    retry.addEventListener('click',()=>{
        if(castActive||castHandoff)return;
        if(current?.dataset.runtimeRejected==='1'&&lookupFrame?.dataset.retryUrl){window.location.assign(lookupFrame.dataset.retryUrl);return;}
        if((!current||failure)&&lookupFrame?.dataset.retryUrl&&lookupFrame.dataset.fullSearch!=='1'){
            window.location.assign(lookupFrame.dataset.retryUrl);return;
        }
        if(lookupURL&&!discoveryPending&&(!current||failure)){
            if(current){++run;reset();current=null;active=null;}
            buttons.splice(0);sourceKeys.clear();document.querySelectorAll('.play-source').forEach(b=>b.remove());
            attempted=new Set();routeTried=new Set();void discover();return;
        }
        if(current){if(embedUI&&status.dataset.silent==='1'){engineSelect.value='auto';void open(buttons[0],rememberPosition(),true);}else void open(current,rememberPosition(),true);}
    });
    engineSelect.addEventListener('change',()=>{if(current)void open(current,rememberPosition(),true);});
    function seek(delta){
        if(isLive)return;
        if(embedUI?.seekRemote(delta)||castHandoff)return;
        if(!Number.isFinite(video.currentTime))return;
        try{
            let target=Math.max(0,video.currentTime+delta);
            if(Number.isFinite(video.duration))target=Math.min(video.duration,target);
            else if(video.seekable.length)target=Math.max(video.seekable.start(0),Math.min(video.seekable.end(video.seekable.length-1),target));
            video.currentTime=target;
        }catch{}
    }
    back.addEventListener('click',()=>seek(-10));forward.addEventListener('click',()=>seek(10));
    speed.addEventListener('change',()=>{video.playbackRate=Number(speed.value)||1;const uiSpeed=document.getElementById('gc-embed-speed');if(uiSpeed)uiSpeed.value=speed.value;});
    video.addEventListener('loadedmetadata',()=>{video.playbackRate=Number(speed.value)||1;restorePosition();});
    video.addEventListener('canplay',()=>{if(!resetting){restorePosition();if(!video.paused&&video.readyState>=3&&started)report('Playing source '+(buttons.indexOf(current)+1)+'/'+buttons.length+' · '+engine.toUpperCase());}});
    video.addEventListener('timeupdate',()=>{if(!resetting&&started&&Number.isFinite(video.currentTime)&&video.currentTime!==lastPosition){lastPosition=video.currentTime;clearTimeout(stallTimer);stallTimer=null;if(!video.paused&&video.readyState>=3&&status.textContent.startsWith('Buffering'))report('Playing source '+(buttons.indexOf(current)+1)+'/'+buttons.length+' · '+engine.toUpperCase());}});
    video.addEventListener('playing',()=>{if(!current||resetting||castActive||castHandoff)return;started=true;everPlayed=true;rememberWorkingProvider();failure=false;clearTimeout(timer);clearTimeout(stallTimer);clearTimeout(nextTimer);timer=stallTimer=nextTimer=null;restorePosition();publishStream(reported||active,current.dataset.mime||'',engine,current.dataset.language||'Unknown','playing');report('Playing source '+(buttons.indexOf(current)+1)+'/'+buttons.length+' · '+engine.toUpperCase());});
    video.addEventListener('waiting',()=>{if(current&&!resetting&&!failure&&!castActive&&!castHandoff){report('Buffering · '+engine.toUpperCase()+'…');startStallWatch();}});
    video.addEventListener('stalled',startStallWatch);
    video.addEventListener('pause',()=>{if(current&&started&&!resetting&&!failure&&!video.ended&&!castActive&&!castHandoff){clearTimeout(stallTimer);stallTimer=null;report('Paused');}});
    video.addEventListener('ended',()=>{clearTimeout(timer);clearTimeout(stallTimer);clearTimeout(nextTimer);timer=stallTimer=nextTimer=null;if(current&&!castActive&&!castHandoff)report('Playback ended.');});
    video.addEventListener('error',()=>{
        if(!current||resetting||failure||castActive||castHandoff||!video.error)return;
        if(video.error.code===4&&tryOpaqueHls(run))return;
        const errors={1:'Playback was interrupted',2:'Media network request failed',3:'The browser could not decode this video',4:'The browser does not support this source or the provider refused the media request'};
        fail((errors[video.error.code]||'Media playback failed')+' (media error '+video.error.code+').',run);
    });
    window.addEventListener('pagehide',()=>{++run;++lookupRun;lookupController?.abort();clearDiscoveryTimers();reset();});
    // PHP supplies sources ranked by language, then reported size.
    const defaultSource=preferredSource(buttons);
    if(defaultSource)void open(defaultSource,Number(video.parentNode?.dataset?.start)||0,true);
    else if(lookupURL){
        const recent=<?=json_encode($cachedWire,JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE)?>;
        void discover();
        if(recent.length){addSources(recent);scheduleStart();}
    }
})();
</script>
<script nonce="<?=gv_e($nonce)?>">
(()=>{
    'use strict';
    if(document.body.classList.contains('player-only'))return;
    if(document.body.classList.contains('gc-shell')){
        const topbar=document.querySelector('.top'),menus=[...topbar.querySelectorAll('details')];
        const shade=()=>topbar.classList.toggle('scrolled',scrollY>16);
        shade();window.addEventListener('scroll',shade,{passive:true});
        menus.forEach(menu=>menu.addEventListener('toggle',()=>{
            if(menu.open){menus.forEach(m=>{if(m!==menu)m.open=false});menu.querySelector('input')?.focus()}
        }));
        document.addEventListener('click',e=>menus.forEach(m=>{if(!m.contains(e.target))m.open=false}));
        document.addEventListener('keydown',e=>{if(e.key==='Escape')menus.forEach(m=>{if(m.open){m.open=false;m.querySelector('summary').focus()}})});
    }
    const side=document.querySelector('.gc-admin-side');
    if(side){
        const tabs=[...side.querySelectorAll('a[href^="#"]')];
        const sections=tabs.map(a=>document.getElementById(a.hash.slice(1)));
        let scheduled=false;
        const highlight=()=>{
            scheduled=false;
            const edge=side.getBoundingClientRect().bottom;
            const marker=side.offsetWidth>innerWidth*.6?edge+15:document.querySelector('.top').offsetHeight+50;
            let active=0;
            sections.forEach((s,i)=>{if(s&&s.getBoundingClientRect().top<=marker)active=i});
            if(scrollY+innerHeight>=document.documentElement.scrollHeight-2){const target=tabs.findIndex(a=>a.hash===location.hash);active=target>=0&&sections[target].getBoundingClientRect().top>=marker-30?target:sections.length-1;}
            const selected=tabs[active];
            if(selected&&!selected.hasAttribute('aria-current')){
                tabs.forEach(a=>a.removeAttribute('aria-current'));
                selected.setAttribute('aria-current','location');
                if(side.scrollWidth>side.clientWidth)side.scrollLeft=selected.offsetLeft-(side.clientWidth-selected.offsetWidth)/2;
            }
        };
        const schedule=()=>{if(!scheduled){scheduled=true;requestAnimationFrame(highlight)}};
        window.addEventListener('scroll',schedule,{passive:true});window.addEventListener('resize',schedule);window.addEventListener('hashchange',schedule);highlight();
    }
    const heroRoot=document.getElementById('gc-home-hero');
    if(heroRoot){
        const slides=[...heroRoot.querySelectorAll('.hero-slide')];
        let currentSlide=0;
        const selectSlide=index=>{
            if(!slides.length)return;
            currentSlide=(index+slides.length)%slides.length;
            slides.forEach((slide,i)=>{slide.hidden=i!==currentSlide;});
            document.getElementById('gc-count').textContent=String(currentSlide+1).padStart(2,'0')+' / '+String(slides.length).padStart(2,'0');
        };
        heroRoot.querySelector('#hero-prev')?.addEventListener('click',()=>selectSlide(currentSlide-1));
        heroRoot.querySelector('#hero-next')?.addEventListener('click',()=>selectSlide(currentSlide+1));

    }
    const storageKey='vod-studio-my-list:'+location.pathname.replace(/\/(?:admin\/)?(?:index\.php)?$/,'/');
    const read=()=>{try{const items=window.gcLibrary?.list??JSON.parse(localStorage.getItem(storageKey)||'[]');return Array.isArray(items)?items.filter(x=>x&&['movie','tv'].includes(x.type)&&Number.isSafeInteger(x.id)&&x.id>0&&typeof x.title==='string').slice(0,200):[];}catch{return [];}};
    function save(items){if(window.gcLibrary){window.gcSave('list',items.slice(0,200));return true;}try{localStorage.setItem(storageKey,JSON.stringify(items.slice(0,200)));return true;}catch{return false;}}
    const toggles=[...document.querySelectorAll('.my-list-toggle')];
    for(const button of toggles){
        const entry={id:Number(button.dataset.id),type:button.dataset.type,title:button.dataset.title,year:button.dataset.year,image:button.dataset.image};
        if(!Number.isSafeInteger(entry.id)||entry.id<=0||!['movie','tv'].includes(entry.type))continue;
        const same=x=>x.id===entry.id&&x.type===entry.type;
        const refresh=()=>{const added=read().some(same);button.textContent=added?'✓ My List':'+ My List';button.setAttribute('aria-pressed',String(added));};
        refresh();
        button.addEventListener('click',()=>{let all=read();all=all.some(same)?all.filter(x=>!same(x)):[entry,...all];if(save(all))refresh();else button.textContent='Unable to save';});
    }
    const grid=document.getElementById('my-list-grid'),empty=document.getElementById('my-list-empty');
    if(!grid)return;
    const items=read();
    if(empty)empty.hidden=items.length>0;
    for(const item of items){
        const a=document.createElement('a');a.className='poster-card';
        const href=new URL(grid.dataset.base,location.origin);href.searchParams.set('view','title');href.searchParams.set('type',item.type);href.searchParams.set('id',String(item.id));a.href=href.href;
        const poster=document.createElement('div');poster.className='poster-image';
        if(typeof item.image==='string'&&/^https:\/\/image\.tmdb\.org\/t\/p\/w\d+\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$/i.test(item.image)){
            const img=document.createElement('img');img.loading='lazy';img.src=item.image;img.alt=item.title;poster.append(img);
        }else{const fallback=document.createElement('span');fallback.className='no-poster';fallback.textContent=item.title;poster.append(fallback);}
        const title=document.createElement('span');title.className='poster-title';title.textContent=item.title;
        const year=document.createElement('span');year.className='poster-year';year.textContent=typeof item.year==='string'&&item.year?item.year:(item.type==='tv'?'Series':'Movie');
        a.append(poster,title,year);grid.append(a);
    }
})();
</script>
<?php if($gcCinematic):?>
<script nonce="<?=gv_e($nonce)?>">
(() => {
    const ambient=document.getElementById('gc-page-ambient');
    if(!ambient)return;
    const carousel=document.getElementById('gc-home-hero');
    const heroArt=()=>carousel?.querySelector('.hero-slide:not([hidden]) .hero-art')||document.querySelector('.gc-feature .hero-art');
    const posterArt=()=>document.querySelector('main .poster-image img');
    const imageSource=()=>{
        const hero=heroArt();
        if(hero?.getAttribute('src'))return hero.getAttribute('src');
        if(ambient.dataset.src)return ambient.dataset.src;
        return posterArt()?.getAttribute('src')||'';
    };
    let requested=null,generation=0,active=null;
    const retire=img=>{
        if(!img)return;
        img.classList.remove('gc-ambient-visible');
        setTimeout(()=>img.remove(),520);
    };
    const select=()=>{
        const source=imageSource();
        if(source===requested)return;
        requested=source;
        const ticket=++generation;
        if(!source){retire(active);active=null;return;}
        // Artwork URLs are taken exclusively from the existing rendered catalog/hero.
        try{if(new URL(source,location.href).protocol!=='https:'){retire(active);active=null;return;}}catch{retire(active);active=null;return;}
        const image=new Image();
        image.alt='';image.decoding='async';image.referrerPolicy='no-referrer';
        let settled=false;
        const failed=()=>{
            if(settled)return;settled=true;
            if(ticket===generation){retire(active);active=null;}
        };
        const loaded=()=>{
            if(settled)return;
            if(!image.naturalWidth){failed();return;}
            settled=true;
            if(ticket!==generation)return;
            ambient.append(image);
            requestAnimationFrame(()=>requestAnimationFrame(()=>{
                if(ticket!==generation){image.remove();return;}
                const previous=active;active=image;
                image.classList.add('gc-ambient-visible');
                retire(previous);
            }));
        };
        image.addEventListener('load',loaded,{once:true});
        image.addEventListener('error',failed,{once:true});
        image.src=source;
        if(image.complete&&image.naturalWidth)loaded();
    };
    select();
    if(carousel)new MutationObserver(select).observe(carousel,{subtree:true,attributes:true,attributeFilter:['hidden']});
})();
</script>
<?php endif;?>
</body>
</html>
