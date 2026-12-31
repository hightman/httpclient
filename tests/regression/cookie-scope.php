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
$d=new Client();$d->setCookiePath($file);check(strpos(cookies($d,'https://a.example.test/a'),'secure=three')!==false,'Persistent cookie flags survive reload');unset($d);unlink($file);unlink($file . '.lock');

// Exercise the real response-header ingestion path, without DNS or sockets.
class CookieHeaderConnection
{
    public $proxyState = 0;
    private $lines;
    public function __construct($header) { $this->lines = ['HTTP/1.1 200 OK', $header]; }
    public function getLine() { return array_shift($this->lines); }
    public function close($real = false) {}
}
function receiveCookie($client, $url, $header)
{
    $request = new Request($url);
    $request->setHeader('x-server-ip', '127.0.0.1');
    $processor = new Processor($client, $request);
    $processor->conn = new CookieHeaderConnection($header);
    $processor->recv();
}

$c = new Client();
receiveCookie($c, 'https://a.example.test/', 'Set-Cookie: sid=one; Secure; Path=/');
receiveCookie($c, 'http://a.example.test/', 'Set-Cookie: sid=two; Path=/');
check(cookies($c, 'https://a.example.test/') === 'sid=one', 'HTTP cannot overwrite a Secure cookie');
check(cookies($c, 'http://a.example.test/') === '', 'HTTP cannot downgrade a Secure cookie');
receiveCookie($c, 'http://a.example.test/', 'Set-Cookie: sid=; Path=/; Max-Age=0');
check(cookies($c, 'https://a.example.test/') === 'sid=one', 'HTTP cannot delete a Secure cookie');
receiveCookie($c, 'http://a.example.test/', 'Set-Cookie: sid=; Domain=a.example.test; Path=/; Expires=Thu, 01 Jan 1970 00:00:00 GMT');
check(cookies($c, 'https://a.example.test/') === 'sid=one', 'Domain attribute and Expires cannot bypass Secure deletion protection');
receiveCookie($c, 'https://a.example.test/', 'Set-Cookie: sid=updated; Secure; Path=/');
check(cookies($c, 'https://a.example.test/') === 'sid=updated', 'HTTPS can update a Secure cookie');
receiveCookie($c, 'https://a.example.test/', 'Set-Cookie: sid=; Path=/; Max-Age=0');
check(cookies($c, 'https://a.example.test/') === '', 'HTTPS can delete a Secure cookie');

$c = new Client();
receiveCookie($c, 'https://a.example.test/login', 'Set-Cookie: sid=secure; Secure; Path=/login');
receiveCookie($c, 'http://a.example.test/login', 'Set-Cookie: sid=parent; Domain=example.test; Path=/login/sub');
check(cookies($c, 'https://a.example.test/login/sub') === 'sid=secure', 'HTTP parent domain and narrower path cannot shadow Secure cookie');
receiveCookie($c, 'http://a.example.test/', 'Set-Cookie: sid=other; Path=/login2');
check(cookies($c, 'https://a.example.test/login2') === 'sid=other', 'Nonmatching path remains allowed');
receiveCookie($c, 'http://a.example.test/', 'Set-Cookie: sid=broader; Path=/');
check(cookies($c, 'https://a.example.test/login') === 'sid=secure' && cookies($c, 'http://a.example.test/') === 'sid=broader', 'Broader path does not overlay the more specific Secure cookie');
receiveCookie($c, 'http://b.example.test/login', 'Set-Cookie: sid=sibling; Path=/login');
check(cookies($c, 'https://b.example.test/login') === 'sid=sibling', 'Nonoverlapping sibling domain remains allowed');

$c = new Client();
receiveCookie($c, 'https://a.example.test/', 'Set-Cookie: sid=domain; Secure; Domain=example.test; Path=/');
receiveCookie($c, 'http://a.example.test/', 'Set-Cookie: sid=child; Path=/sub');
check(cookies($c, 'https://a.example.test/sub') === 'sid=domain', 'HTTP child domain cannot shadow Secure parent-domain cookie');

$c = new Client();
$c->setCookie('x', '');
check(cookies($c, 'http://example.test/') === 'x=', 'Explicit empty manual cookie value is retained');
$c->setCookie('x', null);
check(cookies($c, 'http://example.test/') === '', 'Null manual cookie value deletes the cookie');
