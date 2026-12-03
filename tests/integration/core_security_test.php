<?php
declare(strict_types=1);

// Reuses Pedro's isolated database harness; never imports fixtures into the app database.
require __DIR__ . '/bootstrap.php';
require dirname(__DIR__, 2) . '/app/Helpers/functions.php';

$db = new TestDatabase();
$server = null;
$temp = sys_get_temp_dir() . '/bayer_core_' . bin2hex(random_bytes(8));
mkdir($temp, 0700);
$password = bin2hex(random_bytes(16));
$root = dirname(__DIR__, 2);
$base = '';
$sessionName = 'bayer_core_test';
function request(string $path, array &$cookies, ?array $post = null, array $extraHeaders = []): array {
    $headers = ['Connection: close'];
    if ($cookies) $headers[] = 'Cookie: ' . implode('; ', array_map(static fn($k,$v)=>$k.'='.$v,array_keys($cookies),array_values($cookies)));
    $headers = [...$headers,...$extraHeaders];
    if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $context = stream_context_create(['http'=>[
        'method'=>$post === null ? 'GET' : 'POST', 'header'=>implode("\r\n",$headers),
        'content'=>$post === null ? '' : http_build_query($post),
        'ignore_errors'=>true, 'follow_location'=>0, 'timeout'=>15,
    ]]);
    $body = file_get_contents($GLOBALS['base'].$path, false, $context);
    if ($body === false) throw new RuntimeException('HTTP request failed');
    $responseHeaders = $http_response_header;
    preg_match('~HTTP/\S+ (\d+)~',$responseHeaders[0],$match);
    foreach ($responseHeaders as $header) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i',$header,$cookie)) $cookies[$cookie[1]] = $cookie[2];
    }
    return ['status'=>(int)$match[1],'headers'=>implode("\n",$responseHeaders),'body'=>$body];
}
function token(array $response): string {
    preg_match('/name="_csrf" value="([^"]+)"/',$response['body'],$m);
    ensure(isset($m[1]), 'CSRF field present');
    return $m[1];
}
function loginAs(string $role, array &$cookies): array {
    $page = request('/login',$cookies);
    return request('/login',$cookies,['_csrf'=>token($page),'email'=>strtolower($role).'@example.invalid','password'=>$GLOBALS['password']]);
}
try {
    $db->load('database/schemas/002_schema_v2.sql');
    $db->load('database/migrations/014_catalogo_bayer_nativo.sql');
    $db->load('database/migrations/015_almacenes_referencia_productos.sql');
    $db->load('database/migrations/016_perfiles_usuarios.sql');
    $db->load('database/migrations/013_calculos_totales_documentos_guias.sql');
    $db->load('database/migrations/009_guias_desde_documentos_y_pagos.sql');
    $db->load('database/migrations/005_api_tokens.sql');
    $db->load('database/migrations/012_sunat_emision_cpe.sql');
    $db->load('database/migrations/019_integracion_bayer_espanol.sql');
    fixtures($db->pdo);
    $pdo = $db->pdo;
    $roles = ['ADMIN','DIGITADOR','SUPERVISOR','GERENCIA','BAYER'];
    $ids = [];
    foreach ($roles as $i=>$role) {
        $id = $i+10; $ids[$role]=$id;
        $st=$pdo->prepare('INSERT INTO roles(id,nombre) VALUES(?,?)');$st->execute([$id,$role]);
        $st=$pdo->prepare('INSERT INTO usuarios(id,nombre,email,password_hash) VALUES(?,?,?,?)');
        $st->execute([$id,$role,strtolower($role).'@example.invalid',password_hash($password,PASSWORD_BCRYPT,['cost'=>4])]);
        $pdo->exec("INSERT INTO usuario_rol(usuario_id,rol_id) VALUES($id,$id)");
    }
    $docs = new App\Repositories\DocumentRepository($pdo);
    foreach (['BORRADOR','VALIDADO','PUBLICADO','OBSERVADO','ANULADO'] as $state) {
        $id = $docs->create(docHeader($state.'-ONLY'), lines(), $ids['ADMIN']);
        if ($state !== 'BORRADOR') $docs->markValidated($id,1,$ids['SUPERVISOR']);
        if (in_array($state,['PUBLICADO','ANULADO'],true)) $docs->markPublished($id,2,$ids['SUPERVISOR']);
        if ($state === 'OBSERVADO') $docs->markObserved($id,2,$ids['SUPERVISOR'],'Fixture');
        if ($state === 'ANULADO') $docs->markCancelled($id,3,$ids['SUPERVISOR'],'Fixture');
    }
    $commercialId=$docs->create([...docHeader('COMMERCIAL-ANULADO'),'estado_comprobante'=>'ANULADO'],lines(),$ids['ADMIN']);
    $docs->markValidated($commercialId,1,$ids['SUPERVISOR']);
    $docs->markPublished($commercialId,2,$ids['SUPERVISOR']);
    $pdo->exec("UPDATE productos SET nombre='</script><script>alert(1)</script>' WHERE id=1");
    $permissions = new App\Services\PermissionService($pdo);
    ensure($permissions->forUser($ids['ADMIN']) === [], 'No implicit ADMIN grants');
    $pdo->exec("INSERT INTO permisos(id,codigo,nombre) VALUES(1,'documents.create','Fixture'),(2,'published_data.view','Fixture')");
    $pdo->exec("INSERT INTO rol_permiso(rol_id,permiso_id) VALUES(10,1),(14,2)");
    ensure($permissions->allows(['id'=>10,'roles'=>['ADMIN']],'documents.create'), 'Persisted permission');
    ensure(!$permissions->allows(['id'=>10,'roles'=>['ADMIN','BAYER']],'documents.create'), 'External deny dominates permission');
    ensure($permissions->allows(['id'=>14,'roles'=>['BAYER']],'published_data.view'), 'Published permission');
    $pdo->exec('UPDATE roles SET estado=0 WHERE id=10');
    ensure($permissions->forUser(10) === [], 'Inactive role has no grants');
    $pdo->exec('UPDATE roles SET estado=1 WHERE id=10');

    // Explicit grants for the existing legitimate HTTP scenarios; no implicit role bypass.
    $pdo->exec("INSERT INTO permisos(id,codigo,nombre) VALUES(3,'documents.read','Fixture'),(4,'guides.read','Fixture'),(5,'stock.read','Fixture')");
    $pdo->exec('INSERT INTO rol_permiso(rol_id,permiso_id) VALUES(10,3),(11,3),(11,1),(12,4),(13,5)');

    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if (!$socket) throw new RuntimeException('No local port');
    $address=stream_socket_get_name($socket,false);fclose($socket);
    $base='http://'.$address;
    $env=getenv();
    $env['DB_HOST']=getenv('TEST_DB_HOST') ?: '127.0.0.1';
    $env['DB_PORT']=getenv('TEST_DB_PORT') ?: '3306';
    $env['DB_USER']=getenv('TEST_DB_USER') ?: 'root';
    $env['DB_PASS']=getenv('TEST_DB_PASS') ?: '';
    $env['DB_NAME']=$pdo->query('SELECT DATABASE()')->fetchColumn();
    $env['APP_URL']=$base;
    $env['APP_DEBUG']='true'; // Even with debug requested, HTTP errors must be sanitized.
    $env['SESSION_NAME']=$sessionName;
    $env['API_ENABLED']='true';
    $env['API_TOKEN_TTL']='900';
    $env['SESSION_TIMEOUT']='60';
    $env['LOGIN_MAX_ATTEMPTS']='5';
    $env['LOGIN_WINDOW']='900';
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$temp,'-S',$address,'-t',$root.'/public',$root.'/public/index.php'],
        [0=>['pipe','r'],1=>['file',$temp.'/server.log','a'],2=>['file',$temp.'/server.log','a']],$pipes,$root,$env);
    if (!is_resource($server)) throw new RuntimeException('HTTP server unavailable');
    fclose($pipes[0]);
    for($i=0;$i<50;++$i){$probe=@stream_socket_client('tcp://'.$address,$e,$m,0.1);if($probe){fclose($probe);break;}usleep(100000);}

    // API: primero login de usuario, luego Bearer token temporal; no usa CSRF de sesión web.
    $apiClient=[];
    ensure(request('/api/v2/bayer/todo',$apiClient)['status']===401,'API data requires Bearer token');
    $apiLogin=request('/api/v2/auth/login',$apiClient,[
        'email'=>'bayer@example.invalid',
        'password'=>$password,
    ]);
    ensure($apiLogin['status']===200,'API login accepts valid published-data account without web CSRF');
    $apiPayload=json_decode($apiLogin['body'],true,512,JSON_THROW_ON_ERROR);
    $apiToken=(string)($apiPayload['auth']['access_token']??'');
    ensure(str_starts_with($apiToken,'puc_'),'API login returns temporary token');
    ensure(($apiPayload['meta']['apiVersion']??null)==='v2','Login returns version v2');
    $apiData=request('/api/v2/bayer/todo',$apiClient,null,['Authorization: Bearer '.$apiToken,'Accept: application/json']);
    ensure($apiData['status']===200 && str_contains($apiData['body'],'PUBLICADO-ONLY'),'Bearer token unlocks published API data');
    $apiRows=json_decode($apiData['body'],true,512,JSON_THROW_ON_ERROR);
    ensure(($apiRows['metadatos']['version_api']??null)==='v2' && count($apiRows['datos']['facturas']??[])===2*count(lines()),'v2 returns exactly the lines of both published documents');
    ensure(str_contains($apiData['body'],'COMMERCIAL-ANULADO') && str_contains($apiData['body'],'"estado_documento": 0'),'API exposes commercial status for published vouchers');
    foreach(['BORRADOR','VALIDADO','OBSERVADO','ANULADO'] as $state){
        ensure(!str_contains($apiData['body'],$state.'-ONLY'),'API hides non-published state '.$state);
    }
    ensure(request('/api/v2/bayer/stock-consolidado',$apiClient)['status']===401,'Consolidado exige Bearer');
    $inventoryResponse=request('/api/v2/bayer/stock-consolidado',$apiClient,null,['Authorization: Bearer '.$apiToken,'Accept: application/json']);
    ensure($inventoryResponse['status']===200,'Consulta HTTP de inventario consolidado');
    $inventory=json_decode($inventoryResponse['body'],true,512,JSON_THROW_ON_ERROR);
    ensure(count($inventory['datos'])===2 && $inventory['datos'][0]['cantidad']===null,'Catálogo sin reporte se entrega sin inventar existencias');
    $completeResponse=request('/api/v2/bayer/todo?inventario=completo',$apiClient,null,['Authorization: Bearer '.$apiToken,'Accept: application/json']);
    ensure($completeResponse['status']===200,'Consulta integral HTTP');
    $complete=json_decode($completeResponse['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($complete['datos']['stock_consolidado']===$inventory['datos'],'Consolidado coincide en ambos endpoints');
    ensure(!isset($apiRows['datos']['stock_consolidado']),'Contrato original conserva tres conjuntos');
    $apiCancelled=request('/api/v2/bayer/facturas?estado_documento=0',$apiClient,null,['Authorization: Bearer '.$apiToken,'Accept: application/json']);
    ensure($apiCancelled['status']===200 && str_contains($apiCancelled['body'],'COMMERCIAL-ANULADO') && !str_contains($apiCancelled['body'],'PUBLICADO-ONLY'),'API filters commercial ANULADO vouchers');
    ensure(request('/api/v2/bayer/facturas?estado_documento=INVALIDO',$apiClient,null,['Authorization: Bearer '.$apiToken,'Accept: application/json'])['status']===422,'API rejects invalid commercial status filter');
    $apiLogout=request('/api/v2/auth/logout',$apiClient,[],['Authorization: Bearer '.$apiToken,'Accept: application/json']);
    ensure($apiLogout['status']===200,'API logout revokes token without CSRF');
    ensure(request('/api/v2/bayer/todo',$apiClient,null,['Authorization: Bearer '.$apiToken])['status']===401,'Revoked API token cannot be reused');

    $guest=[];
    ensure(request('/dashboard',$guest)['status']===302,'Guest redirects to login');
    ensure(request('/login',$guest,['email'=>'x','password'=>'x'])['status']===419,'Missing CSRF rejected');
    $guest=[]; // Inspect Set-Cookie on a new session, not a reused cookie.
    $page=request('/login',$guest);
    ensure(str_contains(strtolower($page['headers']),'httponly') && str_contains(strtolower($page['headers']),'samesite=lax'),'Cookie flags');
    $oldId=$guest[$sessionName];$oldToken=token($page);
    ensure(request('/login',$guest,['_csrf'=>$oldToken,'email'=>['x'],'password'=>'x'])['status']===422,'Malformed credentials are 422');
    $r=request('/login',$guest,['_csrf'=>$oldToken,'email'=>'admin@example.invalid','password'=>$password]);
    ensure($r['status']===302 && str_contains($r['headers'],'/dashboard'),'Admin login destination');
    ensure($guest[$sessionName]!==$oldId,'Session ID regenerated');
    $replay=[$sessionName=>$oldId];
    ensure(request('/dashboard',$replay)['status']===302,'Pre-login session ID cannot authenticate');
    $dashboard=request('/dashboard',$guest);
    ensure($dashboard['status']===200,'Admin dashboard');
    ensure(!str_contains($dashboard['body'],'</script><script>alert(1)</script>'),'Chart names escaped');
    ensure(request('/logout',$guest,['_csrf'=>$oldToken])['status']===419,'Login rotates CSRF');
    $authId=$guest[$sessionName];
    ensure(request('/logout',$guest,['_csrf'=>token($dashboard)])['status']===302,'Logout redirects');
    $replay=[$sessionName=>$authId];
    ensure(request('/dashboard',$replay)['status']===302,'Logged-out session cannot replay');

    $bayer=[];
    $r=loginAs('BAYER',$bayer);
    ensure($r['status']===302 && str_contains($r['headers'],'/bayer'),'Bayer landing');
    foreach(['/documentos','/documentos/nuevo','/guias','/stock','/usuarios','/usuarios/1','/dashboard','/documentos/','/%64ocumentos','//documentos'] as $path) {
        ensure(request($path,$bayer)['status']===403,'Bayer denied '.$path);
    }
    foreach(['/documentos/guardar','/guias/estado','/stock/estado'] as $path) {
        ensure(request($path,$bayer,['status'=>'PUBLICADO'])['status']===403,'Permission checked before CSRF and Controller');
    }
    $page=request('/bayer',$bayer);
    ensure($page['status']===200,'Bayer portal');
    $bayerProfile=request('/mi-perfil',$bayer);
    ensure($bayerProfile['status']===200 && str_contains($bayerProfile['body'],'password_actual'),
        'Cuenta BAYER puede editar perfil y cambiar contraseña propia');
    ensure(request('/seguridad/usuarios/editar?id=10',$bayer)['status']===403,
        'Cuenta BAYER no puede entrar al editor administrativo');
    ensure(request('/avatar-usuario?id=10',$bayer)['status']===403,
        'Cuenta BAYER no puede consultar fotos de otros usuarios');
    ensure(!str_contains($page['body'],'>Clientes<') && !str_contains($page['body'],'>Productos<'),'No global master counts');
    ensure(!str_contains($page['body'],'</script><script>alert(1)</script>'),'Bayer chart names escaped');
    foreach(['/bayer/datos?type=documents','/export?type=documents&format=json'] as $path) {
        $page=request($path,$bayer);
        ensure($page['status']===200 && str_contains($page['body'],'PUBLICADO-ONLY'),'Published output');
        foreach(['BORRADOR','VALIDADO','OBSERVADO','ANULADO'] as $state) ensure(!str_contains($page['body'],$state.'-ONLY'),'Hidden state '.$state);
    }
    ensure(request('/bayer/datos?from=2026-02-30',$bayer)['status']===422,'Invalid filter date');
    ensure(request('/bayer/datos?type[]=documents',$bayer)['status']===422,'Invalid dataset type');
    ensure(request('/missing',$bayer)['status']===404,'Unknown URL');
    $pdo->exec('INSERT INTO usuario_rol(usuario_id,rol_id) VALUES(14,10)');
    ensure(request('/documentos',$bayer)['status']===403,'Multi-role Bayer never internal');
    $pdo->exec('UPDATE usuarios SET estado=0 WHERE id=14');
    ensure(request('/bayer',$bayer)['status']===302,'Inactive user revoked on next request');
    $pdo->exec('UPDATE usuarios SET estado=1 WHERE id=14');
    $bayer=[];loginAs('BAYER',$bayer);
    $file=$temp.'/sess_'.$bayer[$sessionName];
    $serialized=file_get_contents($file);
    $serialized=preg_replace('/_last_activity\|i:\d+;/','_last_activity|i:'.(time()-61).';',$serialized,1,$replaced);
    ensure($replaced===1,'Test ages only its session');
    file_put_contents($file,$serialized);
    ensure(request('/bayer',$bayer)['status']===302,'Idle timeout');
    $bayer=[];loginAs('BAYER',$bayer);
    $pdo->exec('DELETE FROM usuario_rol WHERE usuario_id=14');
    ensure(request('/bayer',$bayer)['status']===302,'Removed roles revoked');

    $digitador=[];loginAs('DIGITADOR',$digitador);
    ensure(request('/documentos',$digitador)['status']===200,'Digitador listing');
    $page=request('/documentos',$digitador);
    ensure(request('/documentos/estado',$digitador,['_csrf'=>token($page),'status'=>'PUBLICADO'])['status']===403,'Digitador cannot publish');
    ensure(request('/documentos/guardar',$digitador,['_csrf'=>token($page)])['status']===422,'Capture route connected; invalid form returns validation response for correction');
    $supervisor=[];loginAs('SUPERVISOR',$supervisor);
    ensure(request('/guias',$supervisor)['status']===200,'Supervisor review listing');
    ensure(request('/guias/nuevo',$supervisor)['status']===403,'Supervisor does not capture');
    $gerencia=[];loginAs('GERENCIA',$gerencia);
    ensure(request('/stock',$gerencia)['status']===200,'Gerencia query');
    ensure(request('/stock/nuevo',$gerencia)['status']===403,'Gerencia does not capture');

    // Revoke and restore the persisted grant while keeping the same authenticated cookie.
    foreach ([['/documentos',$digitador,11,3],['/guias',$supervisor,12,4],['/stock',$gerencia,13,5]] as [$path,$cookies,$roleId,$permissionId]) {
        $sessionBefore=$cookies[$sessionName];
        $st=$pdo->prepare('DELETE FROM rol_permiso WHERE rol_id=? AND permiso_id=?');
        $st->execute([$roleId,$permissionId]);
        ensure(request($path,$cookies)['status']===403,'Revoked persisted grant denied '.$path);
        ensure($cookies[$sessionName]===$sessionBefore,'Permission denial preserves session '.$path);
        $st=$pdo->prepare('INSERT INTO rol_permiso(rol_id,permiso_id) VALUES(?,?)');
        $st->execute([$roleId,$permissionId]);
        ensure(request($path,$cookies)['status']===200,'Restored grant works without login '.$path);
    }

    $admin=[];loginAs('ADMIN',$admin);
    $editUser=request('/seguridad/usuarios/editar?id=11',$admin);
    ensure($editUser['status']===200 &&
        str_contains($editUser['body'],'Restablecer contraseña') &&
        str_contains($editUser['body'],'name="foto"'),
        'El editor ADMIN muestra fotografía y cambio de contraseña');
    ensure(request('/mi-perfil',$admin)['status']===200,
        'Administrador accede a Mi perfil');
    ensure(request('/avatar-usuario?id=11',$admin)['status']===404,
        'Una foto no cargada no expone un archivo público');

    // Catálogos maestros: búsqueda por prefijo y respuesta apta para actualización en vivo.
    $masterPrefix=request('/maestros?tab=clientes&q=Cli',$admin,null,['Accept: text/html','X-Requested-With: XMLHttpRequest','X-BP-Live-Search: 1']);
    ensure($masterPrefix['status']===200 && str_contains($masterPrefix['body'],'Cliente'),'Master live search returns matching prefix');
    ensure(str_contains($masterPrefix['body'],'data-table-card'),'Master live search returns replaceable result card');
    $masterMiddle=request('/maestros?tab=clientes&q=liente',$admin,null,['Accept: text/html','X-Requested-With: XMLHttpRequest','X-BP-Live-Search: 1']);
    ensure($masterMiddle['status']===200 && str_contains($masterMiddle['body'],'Sin información registrada.'),'Master live search rejects middle substring');

    // Remote lookups: authenticated, small, filtered and parent-aware.
    $lookupGuest=[];
    ensure(request('/lookups?type=productos&q=M1',$lookupGuest,null,['Accept: application/json'])['status']===302,'Guest cannot use internal lookup');
    ensure(request('/lookups?type[]=productos&q=M1',$admin,null,['Accept: application/json'])['status']===422,'Malformed lookup parameters are rejected');
    $lookup=request('/lookups?type=productos&q=M1',$admin,null,['Accept: application/json']);
    ensure($lookup['status']===200,'Product remote lookup responds');
    $lookupData=json_decode($lookup['body'],true,512,JSON_THROW_ON_ERROR);
    ensure(count($lookupData['items']??[])===1 && ($lookupData['items'][0]['value']??'')==='1','Product lookup returns matching product only');
    ensure(($lookupData['items'][0]['meta']['unitId']??'')==='1','Product lookup includes unit metadata');
    $productPrefix=request('/lookups?type=productos&q=Pro',$admin,null,['Accept: application/json']);
    $productPrefixData=json_decode($productPrefix['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($productPrefix['status']===200 && count($productPrefixData['items']??[])===1,'Product lookup finds names by initial prefix');
    $productCodePrefix=request('/lookups?type=productos&q=M',$admin,null,['Accept: application/json']);
    $productCodePrefixData=json_decode($productCodePrefix['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($productCodePrefix['status']===200 && count($productCodePrefixData['items']??[])===2,'Product lookup finds codes by initial prefix');
    $productMiddle=request('/lookups?type=productos&q=ducto',$admin,null,['Accept: application/json']);
    $productMiddleData=json_decode($productMiddle['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($productMiddle['status']===200 && count($productMiddleData['items']??[])===0,'Product lookup does not scan arbitrary middle letters');

    $sellerPrefix=request('/lookups?type=vendedores&q=Ven',$admin,null,['Accept: application/json']);
    $sellerPrefixData=json_decode($sellerPrefix['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($sellerPrefix['status']===200 && count($sellerPrefixData['items']??[])===1,'Seller lookup finds initial prefix');
    $sellerMiddle=request('/lookups?type=vendedores&q=endedor',$admin,null,['Accept: application/json']);
    $sellerMiddleData=json_decode($sellerMiddle['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($sellerMiddle['status']===200 && count($sellerMiddleData['items']??[])===0,'Seller lookup rejects middle substring');

    $branchPrefix=request('/lookups?type=sucursales&q=Suc',$admin,null,['Accept: application/json']);
    $branchPrefixData=json_decode($branchPrefix['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($branchPrefix['status']===200 && count($branchPrefixData['items']??[])===1,'Branch lookup finds initial prefix');
    $branchMiddle=request('/lookups?type=sucursales&q=ucursal',$admin,null,['Accept: application/json']);
    $branchMiddleData=json_decode($branchMiddle['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($branchMiddle['status']===200 && count($branchMiddleData['items']??[])===0,'Branch lookup rejects middle substring');

    $warehousePrefix=request('/lookups?type=almacenes&q=Alm',$admin,null,['Accept: application/json']);
    $warehousePrefixData=json_decode($warehousePrefix['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($warehousePrefix['status']===200 && count($warehousePrefixData['items']??[])===2,'Warehouse lookup finds initial prefix');
    $warehouseMiddle=request('/lookups?type=almacenes&q=lmacen',$admin,null,['Accept: application/json']);
    $warehouseMiddleData=json_decode($warehouseMiddle['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($warehouseMiddle['status']===200 && count($warehouseMiddleData['items']??[])===0,'Warehouse lookup rejects middle substring');
    $clientLookup=request('/lookups?type=clientes&q=0000',$admin,null,['Accept: application/json']);
    $clientData=json_decode($clientLookup['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($clientLookup['status']===200 && count($clientData['items']??[])<=15,'Client lookup is limited and searchable');

    $clientPrefix=request('/lookups?type=clientes&q=Cli',$admin,null,['Accept: application/json']);
    $clientPrefixData=json_decode($clientPrefix['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($clientPrefix['status']===200 && count($clientPrefixData['items']??[])===1,'Client lookup finds names by initial prefix');
    $clientMiddle=request('/lookups?type=clientes&q=liente',$admin,null,['Accept: application/json']);
    $clientMiddleData=json_decode($clientMiddle['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($clientMiddle['status']===200 && count($clientMiddleData['items']??[])===0,'Client lookup does not scan arbitrary middle letters');
    $provinceLookup=request('/lookups?type=provincias&q=P&parent=1',$admin,null,['Accept: application/json']);
    $provinceData=json_decode($provinceLookup['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($provinceLookup['status']===200 && count($provinceData['items']??[])===1 && ($provinceData['items'][0]['label']??'')==='P1','Province lookup respects department parent');
    $lotLookup=request('/lookups?type=lotes&q=L1&parent=1',$admin,null,['Accept: application/json']);
    $lotData=json_decode($lotLookup['body'],true,512,JSON_THROW_ON_ERROR);
    ensure($lotLookup['status']===200 && count($lotData['items']??[])===1 && ($lotData['items'][0]['value']??'')==='1','Lot lookup respects product parent');

    $pdo->exec('RENAME TABLE documentos_detalle TO documentos_detalle_unavailable');
    $response=request('/documentos',$admin,null,['Accept: application/json']);
    ensure($response['status']===500 && !str_contains($response['body'],'SQLSTATE') && !str_contains($response['body'],'SELECT'),'500 sanitized despite debug');
    $pdo->exec('RENAME TABLE documentos_detalle_unavailable TO documentos_detalle');
    $pdo->exec("DELETE FROM bitacora_acceso WHERE accion='login_failed'");
    for($i=0;$i<5;++$i){$client=[];$page=request('/login',$client);request('/login',$client,['_csrf'=>token($page),'email'=>'admin@example.invalid','password'=>'wrong']);}
    $blocked=[];$response=loginAs('ADMIN',$blocked);
    ensure($response['status']===302 && str_contains($response['headers'],'/login'),'Temporary lock blocks correct credentials');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM bitacora_acceso WHERE accion='login_blocked'")->fetchColumn()>0,'Blocked attempts recorded');
    $pdo->exec("UPDATE bitacora_acceso SET fecha_hora=DATE_SUB(NOW(),INTERVAL 16 MINUTE) WHERE accion='login_failed'");
    $unblocked=[];$response=loginAs('ADMIN',$unblocked);
    ensure(str_contains($response['headers'],'/dashboard'),'Lock window expires');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM bitacora_acceso WHERE accion='session_timeout'")->fetchColumn()>0,'Timeout audited');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM bitacora_acceso WHERE accion='access_denied'")->fetchColumn()>0,'Denied access audited');
    echo 'Core HTTP/integration: '.$GLOBALS['checks']." checks OK\n";
} finally {
    if(is_resource($server)){proc_terminate($server);proc_close($server);}
    $db->close();
    foreach(glob($temp.'/*') ?: [] as $file) unlink($file);
    rmdir($temp);
}
