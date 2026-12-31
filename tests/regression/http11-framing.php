<?php
require dirname(__DIR__, 2) . '/httpclient.inc.php';
use hightman\http\Client;
use hightman\http\Request;
error_reporting(E_ALL);
set_error_handler(function ($severity, $message, $file, $line) { if (error_reporting() & $severity) throw new ErrorException($message, 0, $severity, $file, $line); });
function check($ok,$message) { if (!$ok) throw new RuntimeException($message); echo "OK $message\n"; }
$c=new Client();$c->setTimeout(3);$base='http://127.0.0.1:'.$argv[1];
$r=new Request($base.'/echo','PATCH');$r->setBody('exact');
check($c->exec($r)->body==='exact','Exact PATCH payload');
check($c->get($base.'/echo')->body==='hello','Next request not polluted by CRLF');
check($c->get($base.'/204')->status===204,'204 has no body');
check($c->get($base.'/304')->status===304,'304 has no body');
check($c->get($base.'/103')->body==='hello','Informational status precedes final response');
$r=$c->get($base.'/chunk');check(!$r->hasError() && $r->body==='hello' && $r->getHeader('x-test')==='yes','Fragmented chunk data and trailers');
check($c->get($base.'/bad')->hasError(),'Reject ambiguous Content-Length and Transfer-Encoding');
check($c->get($base.'/gzip')->body==='hello','Standards-compliant gzip decoding');
check($c->get($base.'/echo')->getJson()===false,'Missing JSON content type does not warn');
$r=new Request($base.'/echo');$r->setHeader('x-test',"bad\r\nInjected: 1");
check($c->exec($r)->hasError(),'Reject injected request headers');
