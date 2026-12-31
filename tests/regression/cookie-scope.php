<?php
require dirname(__DIR__, 2) . '/httpclient.inc.php';
use hightman\http\Client;
use hightman\http\Request;
use hightman\http\Processor;
error_reporting(E_ALL);
set_error_handler(function($level,$message,$file,$line){if(error_reporting() & $level) throw new ErrorException($message,0,$level,$file,$line);});
function check($ok,$message){if(!$ok)throw new RuntimeException($message);echo "OK $message\n";}
$c=new Client();
$m=new ReflectionMethod(Processor::class,'parseCookieLine');if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
function ingest($m,$c,$url,$header){$p=new Processor($c,new Request($url));$v=$m->invoke($p,$header);if($v!==false)$c->setRawCookie($v['name'],$v['value'],$v['expires'],$v['domain'],$v['path'],$v['secure'],$v['hostOnly']);return $v;}
function cookies($c,$url){$req=new Request($url);$req->setHeader('x-server-ip','127.0.0.1');$c->applyCookie($req);return (string)$req->getHeader('cookie');}
ingest($m,$c,'https://a.example.test/a/b','Set-Cookie: host=one; Max-Age=120');
ingest($m,$c,'https://a.example.test/a/b','Set-Cookie: shared=two; Domain=example.test; Path=/; Max-Age=120');
ingest($m,$c,'https://a.example.test/a/b','Set-Cookie: secure=three; Secure; Path=/; Max-Age=120');
check(ingest($m,$c,'https://a.example.test/a/b','Set-Cookie: invalid=1; Domain=notexample.test')===false,'Reject foreign cookie domain');
check(strpos(cookies($c,'https://a.example.test/a'),'host=one')!==false,'Exact path matches default cookie path');
check(strpos(cookies($c,'https://a.example.test/abc'),'host=one')===false,'Path boundary enforced');
check(cookies($c,'https://b.example.test/a')==='shared=two','Host-only cookie is not sent to sibling');
check(strpos(cookies($c,'http://a.example.test/a'),'secure=three')===false,'Secure cookie never sent over HTTP');
check(strpos(cookies($c,'https://a.example.test/a'),'secure=three')!==false,'Secure cookie sent over TLS');
check(ingest($m,$c,'http://a.example.test/','Set-Cookie: bad=1; Secure')===false,'Ignore insecure origin Secure cookie');
ingest($m,$c,'https://a.example.test/a/b','Set-Cookie: host=; Max-Age=0; Expires=Fri, 31 Dec 2099 00:00:00 GMT');
check(strpos(cookies($c,'https://a.example.test/a'),'host=')===false,'Max-Age takes precedence over Expires');
$file=tempnam(sys_get_temp_dir(),'httpclient-test-');$c->setCookiePath($file);unset($c);gc_collect_cycles();
check(is_array(json_decode(file_get_contents($file),true)),'Cookie state is JSON');
$d=new Client();$d->setCookiePath($file);check(strpos(cookies($d,'https://a.example.test/a'),'secure=three')!==false,'Persistent cookie flags survive reload');unset($d);unlink($file);
