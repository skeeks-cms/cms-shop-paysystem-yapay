<?php
namespace yii\base { class UserException extends \RuntimeException {} }
namespace yii\mutex {
 class MysqlMutex { public static $available=true; public static $released=0; function __construct($config){} function acquire($name,$timeout){return self::$available;} function release($name){self::$released++;} }
}
namespace yii\helpers {
 class ArrayHelper { static function getValue($a,$key,$default=null){foreach(explode('.',$key) as $k){if(!is_array($a)||!array_key_exists($k,$a))return $default;$a=$a[$k];}return $a;} }
 class Url { static function to($url,$absolute=false){return 'https://shop.example/'.$url[0];} }
}
namespace skeeks\cms\helpers {class StringHelper {static function substr($s,$start,$length){return substr($s,$start,$length);}}}
namespace skeeks\cms\shop\models {
 class ShopOrder { public $id=100,$amount=100,$paid_at=null,$currency_code='RUB',$contact_phone=null,$refreshes=0,$payOnRefresh=null,$discount_amount=0,$shopOrderItems=[],$moneyDelivery;function __construct(){$this->moneyDelivery=(object)['amount'=>0];$this->shopOrderItems=[(object)['id'=>1,'name'=>'Test product','quantity'=>1,'money'=>(object)['amount'=>100]]];}static function getDb(){return new \TestDb;} function refresh(){++$this->refreshes;if($this->payOnRefresh===$this->refreshes)$this->paid_at=1;return true;} }
 class ShopBill { static $sequence=10; public $id,$shop_order_id=100,$code,$external_id=null,$external_data=[],$paid_at=null,$closed_at=null,$reason_closed,$created_at=1,$savedExternalId=null,$money;function __construct(){$this->id=self::$sequence++;$this->code='bill-'.$this->id;$this->money=(object)['amount'=>100];} function save(){$this->savedExternalId=$this->external_id;return true;} }
}
namespace skeeks\cms\shop\paysystem {
 class PaysystemHandler { public $bill,$created=0;function getShopBill($order){if(!$this->bill||$this->bill->closed_at)return $this->createShopBill($order);return $this->bill;}function createShopBill($order){$this->created++;$this->bill=new \skeeks\cms\shop\models\ShopBill;$this->bill->save();return $this->bill;} }
}
namespace {
 class TestDb {function beginTransaction(){return new TestTransaction;}}
 class TestTransaction {function commit(){}function rollBack(){}}
 class Yii {public static $app;static function error($s,$category){} }
 class TestResponse {public $data,$statusCode,$isOk,$content;function __construct($data,$status=200){$this->data=$data;$this->statusCode=$status;$this->isOk=$status>=200&&$status<300;$this->content=json_encode($data);} }
 require $argv[1];
 set_error_handler(function($severity,$message,$file,$line){throw new \ErrorException($message,0,$severity,$file,$line);});
 class TestHandler extends \skeeks\cms\shop\yapay\YapayPaysystemHandler {
  public $queue=[],$calls=[];
  public function sendRequest($action,$data=[],$post=true){$this->calls[]=[$post?'POST':'GET',$action,$data];if($post && $this->bill->savedExternalId!==$data['orderId'])throw new \Exception('Attempt identity was not saved before POST');if($post && ($data['cart']['total']['amount']!=='100.00'||count($data['cart']['items'])!==1))throw new \Exception('Cart data changed during retry');if(!$this->queue)throw new \Exception('Unexpected HTTP request');$next=array_shift($this->queue);if($next instanceof \Throwable)throw $next;return is_callable($next)?$next($action,$data):$next;}
 }
 function check($ok,$message){if(!$ok)throw new \Exception($message);}
 function setup(){\yii\mutex\MysqlMutex::$available=true;$h=new TestHandler;$h->bill=new \skeeks\cms\shop\models\ShopBill;return [$h,new \skeeks\cms\shop\models\ShopOrder];}
 function remote($status,$url='https://pay.example/current',$extra=[]){return function($action)use($status,$url,$extra){return new TestResponse(['status'=>'success','data'=>['order'=>array_merge(['orderId'=>rawurldecode(substr($action,7)),'paymentStatus'=>$status,'paymentUrl'=>$url],$extra)]]);};}
 function created($url='https://pay.example/new'){return new TestResponse(['status'=>'success','data'=>['paymentUrl'=>$url]]);}
 function absent(){return new TestResponse(['status'=>'fail','reasonCode'=>'ORDER_NOT_FOUND'],404);}
 function fails($callback){try{$callback();}catch(\Throwable $e){return;}throw new \Exception('Expected payment to be blocked');}
 Yii::$app=(object)['response'=>new class {function redirect($url){return $url;}}];
 $tests=[];
 $tests['pending reuses remote link']=function(){[$h,$o]=setup();$h->bill->external_data=['paymentUrl'=>'old'];$h->queue=[remote('PENDING')];check($h->actionPayOrder($o)==='https://pay.example/current','Wrong pending URL');check(!$h->created&&count($h->calls)===1,'Pending created another attempt');};
 foreach(['FAILED','VOIDED'] as $status){$tests[$status.' creates a fresh durable bill']=function()use($status){[$h,$o]=setup();$old=$h->bill;$old->external_data=['data'=>['paymentUrl'=>'expired']];$h->queue=[remote($status),created()];check($h->actionPayOrder($o)==='https://pay.example/new','No fresh URL');check($old->closed_at&&$old->external_data['data']['paymentUrl']==='expired','Old history lost');check($h->bill->id!==$old->id&&$h->created===1,'Bill not rotated');check($h->calls[1][2]['orderId']==='sx_100_'.$h->bill->id,'Wrong fresh order id');};}
 $tests['paid local order cannot open another bill']=function(){[$h,$o]=setup();$o->paid_at=1;fails(fn()=>$h->actionPayOrder($o));check(!$h->calls&&!$h->created,'Paid order requested payment');};
 foreach(['CAPTURED','AUTHORIZED','CONFIRMED','REFUNDED','PARTIALLY_REFUNDED','UNKNOWN'] as $status){$tests[$status.' cannot be retried']=function()use($status){[$h,$o]=setup();$h->queue=[remote($status)];fails(fn()=>$h->actionPayOrder($o));check(count($h->calls)===1&&!$h->created,'Unsafe retry');};}
 $tests['API outage does not trust cached URL']=function(){[$h,$o]=setup();$h->bill->external_data=['data'=>['paymentUrl'=>'expired']];$h->queue=[new TestResponse(['status'=>'fail'],503)];fails(fn()=>$h->actionPayOrder($o));check(!$h->created&&count($h->calls)===1,'Outage created attempt');};
 $tests['unknown cached remote order fails closed']=function(){[$h,$o]=setup();$h->bill->external_data=['paymentUrl'=>'old'];$h->queue=[absent()];fails(fn()=>$h->actionPayOrder($o));check(!$h->created&&count($h->calls)===1,'Unknown cached payment was replaced');};
 $tests['new order creates after confirmed absence']=function(){[$h,$o]=setup();$h->queue=[absent(),created()];check($h->actionPayOrder($o)==='https://pay.example/new','New payment failed');};
 $tests['cooling period does not rotate old pending bill']=function(){[$h,$o]=setup();$h->queue=[remote('PENDING','https://pay.example/cooling',['coolingPeriodExpiresAt'=>'2099-01-01T00:00:00Z'])];check($h->actionPayOrder($o)==='https://pay.example/cooling'&&!$h->created,'Cooling order was replaced');};
 $tests['lost POST response recovers same attempt']=function(){[$h,$o]=setup();$h->queue=[absent(),new \RuntimeException('Network response lost')];fails(fn()=>$h->actionPayOrder($o));$id=$h->bill->external_id;$h->queue=[remote('PENDING')];$h->actionPayOrder($o);check($id===$h->bill->external_id&&count(array_filter($h->calls,fn($c)=>$c[0]==='POST'))===1,'Ambiguous POST was duplicated');};
 $tests['already exists response recovers by GET']=function(){[$h,$o]=setup();$h->queue=[absent(),new TestResponse(['status'=>'fail','reasonCode'=>'ORDER_ALREADY_EXISTS'],409),remote('PENDING')];check($h->actionPayOrder($o)==='https://pay.example/current','Duplicate identity recovery failed');};
 $tests['parallel click is blocked by order mutex']=function(){[$h,$o]=setup();\yii\mutex\MysqlMutex::$available=false;fails(fn()=>$h->actionPayOrder($o));check(!$h->calls,'Parallel request escaped mutex');};
 $tests['payment arriving during check blocks new attempt']=function(){[$h,$o]=setup();$o->payOnRefresh=2;$h->queue=[remote('FAILED')];fails(fn()=>$h->actionPayOrder($o));check(!$h->created&&count($h->calls)===1,'Order paid during check was retried');};
 $tests['API cannot return another order identity']=function(){[$h,$o]=setup();$h->queue=[new TestResponse(['status'=>'success','data'=>['order'=>['orderId'=>'another','paymentStatus'=>'FAILED']]])];fails(fn()=>$h->actionPayOrder($o));check(!$h->created,'Mismatched identity accepted');};
 foreach($tests as $name=>$test){$test();echo "PASS $name\n";}echo count($tests)." payment retry checks passed\n";
}
