<?php
require dirname(__DIR__,2).'/httpclient.inc.php';
use hightman\http\Client;
use hightman\http\Request;
error_reporting(E_ALL);set_error_handler(function($severity,$message,$file,$line){if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);});
function check($ok,$message){if(!$ok)throw new RuntimeException($message);echo "OK $message\n";}
$c=new Client();$base='http://127.0.0.1:'.$argv[1];$c->setTimeout(.20);Client::$maxBurst=2;
$start=microtime(true);$r=$c->mget(['slow'=>$base.'/stall','active'=>$base.'/trickle']);
check($r['slow']->hasError()&&stripos($r['slow']->error,'timeout')!==false,'Inactive request times out independently');
check(!$r['active']->hasError()&&$r['active']->body==='abcdef','Active neighboring transfer remains alive');
check(microtime(true)-$start<.68,'No global timeout extension');
$c->setTimeout(2);$c->setParser(function($response,$request){if(strpos($request->getUrl(),'/fast')!==false)throw new RuntimeException('expected callback error');});
try{$c->mget([$base.'/fast',$base.'/stall']);throw new RuntimeException('callback did not throw');}catch(RuntimeException $e){check($e->getMessage()==='expected callback error','Callback error propagated');}
$c->setParser(null);Client::$maxBurst=1;check($c->get($base.'/ok')->body==='ok','Outstanding sockets released after callback exception');
check($c->exec(new Request('ftp://localhost'))->hasError(),'Invalid URL returns error response');
check($c->exec(new Request())->hasError(),'Empty URL returns error response');
$c->setTimeout(.20);
$r=$c->get($base.'/stalled-redirect');
check($r->status===302&&$r->hasError()&&stripos($r->error,'timeout')!==false&&$r->numRedirected===0,'Stalled 302 preserves the timeout and is not redirected');
$c->setTimeout(2);
$r=$c->get($base.'/complete-redirect');
check(!$r->hasError()&&$r->status===200&&$r->body==='ok'&&$r->numRedirected===1,'Normally completed redirect still succeeds');

Client::$maxBurst = 3;
$c->setMaxConcurrency(1);
$queued = new Request($base . '/fast');
$queued->setTotalTimeout(.15);
$results = $c->exec(['first' => new Request($base . '/trickle'), 'queued' => $queued]);
check($results['queued']->error === 'Timeout' && $results['queued']->timeCost < .33,
    'A pending request can expire before the first request releases its slot');
check($results['first']->body === 'abcdef', 'Queued timeout leaves the active transfer intact');
$c->setMaxConcurrency(null);
$c->setTimeout(.3);
$trickle = new Request($base . '/trickle');
$trickle->setTotalTimeout(.2);
$results = $c->exec([$trickle, new Request($base . '/fast')]);
check($results[0]->error === 'Timeout' && $results[0]->body !== 'abcdef',
    'Ongoing progress does not renew the total deadline');
check($results[1]->body === 'ok', 'Clearing the concurrency limit allows independent progress');
