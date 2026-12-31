<?php
require dirname(__DIR__, 2) . '/httpclient.inc.php';
use hightman\http\Request;
use hightman\http\Connection;
use hightman\http\Client;
error_reporting(E_ALL);set_error_handler(function($severity,$message,$file,$line){if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);});
$c=new Client();$c->setTimeout(3);
function check($ok,$message){if(!$ok)throw new RuntimeException($message);echo "OK $message\n";}
$http=$argv[1];$tls=$argv[2];$proxy=$argv[3];$cert=$argv[4];
foreach (['127.0.0.1:','http://127.0.0.1:', 'socks4://127.0.0.1:', 'socks5://127.0.0.1:', 'socks5://user:pass@127.0.0.1:'] as $scheme){
    Connection::useProxy($scheme.$proxy);
    $res=$c->get('http://127.0.0.1:'.$http.'/');check(!$res->hasError()&&$res->body==='proxy ok','Fragmented proxy handshake '.$scheme);
    $r=new Request('https://localhost:'.$tls.'/');$r->setHeader('x-server-ip','127.0.0.1');$r->contextOptions=['ssl'=>['cafile'=>$cert,'verify_peer'=>true,'verify_peer_name'=>true]];
    $res=$c->exec($r);check(!$res->hasError()&&$res->body==='proxy ok','HTTPS tunnel '.$scheme);
}
Connection::useSocks5(null);check($c->get('http://127.0.0.1:'.$http.'/')->body==='proxy ok','Disable proxy using legacy API');
