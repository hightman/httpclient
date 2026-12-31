<?php
require dirname(__DIR__, 2) . '/httpclient.inc.php';
use hightman\http\Client;
use hightman\http\Request;
error_reporting(E_ALL);set_error_handler(function($severity,$message,$file,$line){if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);});
function check($ok,$message){if(!$ok)throw new RuntimeException($message);echo "OK $message\n";}
$c=new Client();$c->setTimeout(3);$base='http://localhost:'.$argv[1];
$c->setHeader('Authorization','secret');$c->setCookie('session','secret');
$v=$c->get($base.'/cross')->getJson();check($v['auth']===null&&$v['cookie']===null,'Cross-origin redirect never leaks credentials');
foreach (['/a/b/relative','/308','/303'] as $path){$r=new Request($base.$path,'POST');$r->setBody('data');$v=$c->exec($r)->getJson();$preserve=$path!=='/303';check($v['data']===($preserve?'data':'')&&$v['method']===($preserve?'POST':'GET'),'Redirect method and body '.$path);if($path==='/a/b/relative')check($v['path']==='/echo?ok=1','Relative path resolved');}
$res=$c->get('http://dummy-user:dummy-password@localhost:'.$argv[1].'/credentials?keep=1#private-fragment');
$v=$res->getJson();
check(!$res->hasError()&&$v['referer']===$base.'/credentials?keep=1','Same-origin Referer omits credentials and fragment');
foreach (['/a/b/item-dot'=>'/a/b/child','/a/b/item-dotdot'=>'/a/child'] as $path=>$expected) {
    $res=$c->get($base.$path);
    $v=$res->getJson();
    check($res->numRedirected===2&&$v['path']===$expected,'Terminal dot preserves directory for subsequent hop '.$path);
}
$r=new Request($base.'/loop');$r->setMaxRedirect(2);$res=$c->exec($r);check($res->numRedirected===2&&$res->status===302,'Redirect limit honored');
check($c->get($base.'/invalid')->hasError(),'Unsupported redirect scheme rejected');
