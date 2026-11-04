<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$stage='bootstrap';
try {
    $app=require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $token=trim(stream_get_contents(STDIN));
    if(strlen($token)<20 || strlen($token)>8192 || !app()->environment('local') || config('app.debug')) { throw new RuntimeException('Local session required.'); }
    $stage='database_identity';
    $pdo=Illuminate\Support\Facades\DB::connection()->getPdo();
    if($pdo->query('SELECT current_user')->fetchColumn()!=='force_api' || $pdo->query('SELECT current_database()')->fetchColumn()!=='postgres') { throw new RuntimeException('Runtime identity mismatch.'); }
    $stage='customer_identity_http';
    $http=Illuminate\Support\Facades\Http::baseUrl('http://127.0.0.1:8000')->acceptJson()->withToken($token)->withoutRedirecting()->timeout(20);
    $me=$http->get('/api/v1/customer/me');
    if($me->status()!==200) { throw new RuntimeException('Customer identity rejected.'); }
    $owner=$me->json('data.user_id');
    $stage='non_admin_check';
    $admin=$http->get('/api/v1/admin/me');
    if($admin->status()!==403) { throw new RuntimeException('Use an ordinary non-admin customer account.'); }
    $path=dirname(__DIR__).'/.runtime/customer-real-checkpoint.json';
    $state=is_file($path)?json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR):['owner'=>$owner];
    if($state['owner']!==$owner || !empty($state['verified'])) { throw new RuntimeException('Checkpoint belongs to another account or this one-order test is already complete.'); }
    if(empty($state['profile_created'])) {
        $stage='profile';
        if($me->json('data.profile')!==null) { throw new RuntimeException('Use a customer without an existing commercial profile; no existing personal data will be overwritten.'); }
        file_put_contents($path,json_encode($state,JSON_THROW_ON_ERROR));
        $r=$http->put('/api/v1/customer/me',['full_name'=>'Valeria Montes','phone'=>'+50370000000']);
        if($r->status()!==200) { throw new RuntimeException('Profile creation failed.'); }
        $state['profile_created']=true; file_put_contents($path,json_encode($state,JSON_THROW_ON_ERROR));
    }
    if(empty($state['address_id'])) {
        $stage='address';
        if(!empty($state['address_attempted'])) { throw new RuntimeException('Previous address request needs inspection; do not create another address.'); }
        $state['address_attempted']=true; file_put_contents($path,json_encode($state,JSON_THROW_ON_ERROR));
        $r=$http->post('/api/v1/customer/addresses',['label'=>'Prueba DEMO 10C.1','department'=>'San Salvador','municipality'=>'San Salvador Centro','address'=>'Colonia Las Acacias, pasaje Los Almendros, casa 27','notes'=>'Datos ficticios de integración. No contactar ni realizar entrega.','is_default'=>true]);
        if($r->status()!==201) { throw new RuntimeException('Address creation failed; inspect existing addresses before retrying.'); }
        $state['address_id']=$r->json('data.id'); file_put_contents($path,json_encode($state,JSON_THROW_ON_ERROR));
    }
    if(empty($state['payload'])) {
        $row=Illuminate\Support\Facades\DB::selectOne('SELECT p.product_id,v.variant_id,p.unit_price FROM public.demo_catalog_products p JOIN public.demo_catalog_variants v ON v.product_id=p.product_id WHERE p.is_active AND p.is_demo AND v.is_active ORDER BY p.product_id,v.variant_id LIMIT 1');
        if(!$row) { throw new RuntimeException('No active catalog selection.'); }
        $state['expected_price']=$row->unit_price;
        $state['payload']=['idempotency_key'=>(string)Illuminate\Support\Str::uuid(),'address_id'=>$state['address_id'],'items'=>[['product_id'=>$row->product_id,'variant_id'=>$row->variant_id,'quantity'=>1]]];
        file_put_contents($path,json_encode($state,JSON_THROW_ON_ERROR));
    }
    $payload=$state['payload'];
    $stage='order';
    $first=$http->post('/api/v1/customer/orders',$payload);
    if(!in_array($first->status(),[200,201],true)) { throw new RuntimeException('Order request failed; preserve checkpoint for inspection.'); }
    $id=$first->json('data.id');
    $replay=$http->post('/api/v1/customer/orders',$payload);
    $changed=$payload; $changed['items'][0]['quantity']=2;
    $conflict=$http->post('/api/v1/customer/orders',$changed);
    $detail=$http->get('/api/v1/customer/orders/'.$id);
    $db=Illuminate\Support\Facades\DB::table('demo_orders')->where('id',$id)->where('customer_id',$owner)->first();
    $keys=Illuminate\Support\Facades\DB::table('force_backend.customer_idempotency_keys')->where('customer_id',$owner)->where('key',$payload['idempotency_key'])->count();
    $checks=['replay'=>$replay->status()===200 && $replay->json('data.id')===$id,'conflict'=>$conflict->status()===409,'detail'=>$detail->status()===200,'owner'=>(bool)$db,'price'=>$first->json('data.subtotal')===$state['expected_price'],'single_key'=>$keys===1,'demo'=>$db && $db->is_demo && $db->status==='new' && $db->payment_status==='unverified','phone'=>$db && $db->customer_phone==='+50370000000'];
    $verified=!in_array(false,$checks,true);
    $evidence=['verified'=>$verified,'order_id'=>$id,'reference'=>$first->json('data.reference'),'http'=>[$first->status(),$replay->status(),$conflict->status(),$detail->status()],'checks'=>$checks,'auth'=>'real Supabase Auth session supplied only through stdin'];
    file_put_contents(dirname(__DIR__).'/docs/CUSTOMER_REAL_ORDER_EVIDENCE.json',json_encode($evidence,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    $state['verified']=$verified;file_put_contents($path,json_encode($state,JSON_THROW_ON_ERROR));
    echo json_encode($evidence,JSON_THROW_ON_ERROR).PHP_EOL;
    exit($verified?0:1);
} catch(Throwable $e) { fwrite(STDERR,'Customer integration incomplete at stage='.$stage.'; credentials and exception details suppressed.'.PHP_EOL); exit(1); }
