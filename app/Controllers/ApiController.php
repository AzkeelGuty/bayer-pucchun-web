<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\HttpException;
use App\Services\{ApiTokenService,BayerDataService,BayerCatalogService};
use App\Validators\LoginValidator;
use DateTimeImmutable;
use Throwable;

final class ApiController
{
    private const VERSION = 'v2';

    private string $requestId;
    private ?array $apiUser=null;
    private ?string $activeToken=null;

    public function __construct()
    {
        $incoming=trim((string)($_SERVER['HTTP_X_REQUEST_ID']??''));
        $this->requestId=preg_match('/^[A-Za-z0-9._:-]{1,64}$/',$incoming)
            ? $incoming
            : bin2hex(random_bytes(12));
    }

    /**
     * Login de API: valida una cuenta real del sistema y devuelve un Bearer token temporal.
     * No crea sesión web ni usa cookies.
     */
    public function login(): void
    {
        if(!\config('app.api_enabled')){
            $this->error('API_DISABLED','API deshabilitada.',503);
        }

        try{
            [$email,$password]=$this->credentials();
            if(!(new LoginValidator())->valid($email,$password)){
                $this->error('INVALID_CREDENTIALS','Ingrese un correo y una contraseña válidos.',422);
            }

            $auth=(new ApiTokenService())->issue(trim($email),$password);
            $this->respond([
                'meta'=>[
                    'apiVersion'=>self::VERSION,
                    'requestId'=>$this->requestId,
                    'generatedAt'=>date(DATE_ATOM),
                ],
                'auth'=>$auth,
            ]);
        }catch(HttpException $error){
            $code=match($error->status){
                401=>'INVALID_CREDENTIALS',
                403=>'FORBIDDEN',
                429=>'TOO_MANY_ATTEMPTS',
                503=>'API_MISCONFIGURED',
                default=>'AUTH_ERROR',
            };
            $this->error($code,$error->getMessage(),$error->status);
        }catch(Throwable $error){
            \log_event('api_login_error',['request_id'=>$this->requestId,'type'=>get_class($error)]);
            $this->error('INTERNAL_ERROR','No se pudo completar el inicio de sesión de la API.',500);
        }
    }

    public function logout(): void
    {
        $this->guard();
        try{
            if($this->activeToken!==null){
                (new ApiTokenService())->revoke($this->activeToken);
            }
            $this->recordAccess('api_logout');
            $this->respond([
                'meta'=>[
                    'apiVersion'=>self::VERSION,
                    'requestId'=>$this->requestId,
                    'generatedAt'=>date(DATE_ATOM),
                ],
                'data'=>['revoked'=>true],
            ]);
        }catch(HttpException $error){
            $this->error('AUTH_ERROR',$error->getMessage(),$error->status);
        }
    }

    public function info(): void
    {
        $this->guard();
        $this->recordAccess('api_info');
        $this->respond([
            'meta'=>$this->meta('info',0,[]),
            'data'=>[
                'name'=>'Bayer Pucchún REST API',
                'publishedOnly'=>true,
                'authentication'=>[
                    'login'=>'POST /api/v2/auth/login',
                    'logout'=>'POST /api/v2/auth/logout',
                    'scheme'=>'Bearer',
                    'expiresInSeconds'=>(int)\config('app.api_token_ttl',28800),
                ],
                'endpoints'=>[
                    '/api/v2/bayer/todo',
                    '/api/v2/bayer/facturas',
                    '/api/v2/bayer/guias',
                    '/api/v2/bayer/stock',
                    '/api/v2/bayer/stock-consolidado',
                    '/api/v2/bayer/todo?inventario=completo',
                    '/api/v2/bayer/productos',
                    '/api/v2/bayer/inventario-reportado',
                    '/api/v2/bayer/precios',
                    '/api/v2/pucchun/stock-actual',
                ],
                'optionalFilters'=>['desde','hasta','sucursal','busqueda','estado_documento'],
                'quantityModel'=>[
                    'cantidad'=>'Número entero de productos o presentaciones.',
                    'unidad_medida'=>'Unidad del catálogo/presentación del producto.',
                ],
            ],
        ]);
    }

    public function sales(): void
    {
        $this->serveDataset('sales');
    }

    public function shipments(): void
    {
        $this->serveDataset('shipments');
    }

    public function inventory(): void
    {
        $this->serveDataset('inventory');
    }

    /** Colecciones originales Pucchún, sin mezclar saldos del proveedor. */
    public function pucchunAll(): void
    {
        $this->guard();
        try{
            $filters=$this->filters();$service=new BayerDataService();
            $sales=$this->prepareRows('sales',$service->completeDataset('sales',$filters));
            $shipments=$this->prepareRows('shipments',$service->completeDataset('shipments',$filters));
            $inventory=$this->prepareRows('inventory',$service->completeDataset('inventory',$filters));
            $count=count($sales)+count($shipments)+count($inventory);
            $this->recordAccess('api_pucchun_all');
            $this->respond([
                'meta'=>$this->meta('pucchun_all',$count,$filters)+[
                    'source'=>'PUCCHUN',
                    'datasets'=>['sales'=>count($sales),'shipments'=>count($shipments),
                        'inventory'=>count($inventory)],
                ],
                'data'=>['sales'=>$sales,'shipments'=>$shipments,'inventory'=>$inventory],
            ]);
        }catch(\InvalidArgumentException $error){$this->error('INVALID_FILTER',$error->getMessage(),422);}
        catch(Throwable $error){
            \log_event('api_pucchun_all_error',['type'=>get_class($error)]);
            $this->error('INTERNAL_ERROR','No se pudo completar la consulta Pucchún.',500);
        }
    }

    public function pucchunLatestStock(): void
    {
        $this->guard();
        try{
            $rows=(new \App\Services\PucchunStockSummaryService())->latest(1000);
            $this->recordAccess('api_pucchun_latest_stock');
            $this->respond([
                'meta'=>$this->meta('pucchun_latest_stock',count($rows),[])+[
                    'source'=>'PUCCHUN',
                    'note'=>'Último snapshot PUBLICADO de cada almacén; no es inventario Bayer.',
                ],
                'data'=>$rows,
            ]);
        }catch(Throwable $error){
            \log_event('api_pucchun_stock_error',['type'=>get_class($error)]);
            $this->error('INTERNAL_ERROR','No se pudo consultar el último stock Pucchún.',500);
        }
    }

    public function bayerProducts(): void {$this->serveBayerCatalog('products');}
    public function bayerReportedInventory(): void {$this->serveBayerCatalog('reported-inventory');}
    public function bayerPrices(): void {$this->serveBayerCatalog('prices');}

    /** Solo conjuntos Bayer publicados por el administrador; los inventarios
     * del canal nunca se mezclan con las existencias físicas Pucchún. */
    private function serveBayerCatalog(string $dataset): void
    {
        $this->guard();
        try{
            $filters=$this->filters();$service=new BayerCatalogService();
            $rows=match($dataset){
                'products'=>$service->publishedProducts($filters),
                'reported-inventory'=>$service->publishedInventory($filters),
                'prices'=>$service->publishedPrices(),
                default=>throw new \InvalidArgumentException('Dataset no permitido.'),
            };
            $this->recordAccess('api_bayer_'.$dataset);
            $this->respond([
                'meta'=>$this->meta('bayer_'.$dataset,count($rows),$filters)+[
                    'source'=>'BAYER',
                    'quantityModel'=>['quantity'=>'Entero reportado, 0 o null (sin dato/guion).',
                        'stockMarker'=>'CANTIDAD, VACIO o GUION',
                        'warehouseStock'=>'NO ES STOCK PUCCHUN'],
                ],
                'data'=>$rows,
            ]);
        }catch(\InvalidArgumentException $error){$this->error('INVALID_FILTER',$error->getMessage(),422);}
        catch(Throwable $error){
            \log_event('api_bayer_catalog_error',['type'=>get_class($error),'dataset'=>$dataset]);
            $this->error('INTERNAL_ERROR','No se pudo consultar el catálogo Bayer.',500);
        }
    }

    /** One request for every published integration dataset. */
    public function all(): void
    {
        $this->guard();

        try {
            $filters=$this->filters();
            $service=new BayerDataService();

            $sales=$this->prepareRows('sales',$service->completeDataset('sales',$filters));
            $shipments=$this->prepareRows('shipments',$service->completeDataset('shipments',$filters));
            $inventory=$this->prepareRows('inventory',$service->completeDataset('inventory',$filters));
            $catalog=new BayerCatalogService();
            $bayerProducts=$catalog->publishedProducts($filters);
            $bayerInventory=$catalog->publishedInventory($filters);
            $bayerPrices=$catalog->publishedPrices();
            $total=count($sales)+count($shipments)+count($inventory)
                +count($bayerProducts)+count($bayerInventory)+count($bayerPrices);

            $this->recordAccess('api_all');
            $this->respond([
                'meta'=>$this->meta('all',$total,$filters)+[
                    'datasets'=>[
                        'sales'=>count($sales),
                        'shipments'=>count($shipments),
                        'inventory'=>count($inventory),
                        'bayerProducts'=>count($bayerProducts),
                        'bayerInventory'=>count($bayerInventory),
                        'bayerPrices'=>count($bayerPrices),
                    ],
                    'sources'=>[
                        'sales'=>'PUCCHUN','shipments'=>'PUCCHUN','inventory'=>'PUCCHUN',
                        'bayerProducts'=>'BAYER','bayerInventory'=>'BAYER','bayerPrices'=>'BAYER',
                    ],
                ],
                'data'=>[
                    'sales'=>$sales,
                    'shipments'=>$shipments,
                    'inventory'=>$inventory,
                    'bayerProducts'=>$bayerProducts,
                    'bayerInventory'=>$bayerInventory,
                    'bayerPrices'=>$bayerPrices,
                ],
            ]);
        } catch (\InvalidArgumentException $error) {
            $this->recordAccess('api_bad_request');
            $this->error('INVALID_FILTER',$error->getMessage(),422);
        } catch (Throwable $error) {
            \log_event('api_bayer_all_error',['request_id'=>$this->requestId,'type'=>get_class($error)]);
            $this->recordAccess('api_error');
            $this->error('INTERNAL_ERROR','No se pudo completar la consulta.',500);
        }
    }

    private function serveDataset(string $dataset): void
    {
        $this->guard();

        try {
            $filters=$this->filters();
            $rows=$this->prepareRows($dataset,(new BayerDataService())->completeDataset($dataset,$filters));

            $action=match($dataset){
                'sales'=>'api_sales',
                'shipments'=>'api_shipments',
                'inventory'=>'api_inventory',
                default=>'api_dataset',
            };
            $this->recordAccess($action);

            $this->respond([
                'meta'=>$this->meta($dataset,count($rows),$filters),
                'data'=>$rows,
            ]);
        } catch (\InvalidArgumentException $error) {
            $this->recordAccess('api_bad_request');
            $this->error('INVALID_FILTER',$error->getMessage(),422);
        } catch (Throwable $error) {
            \log_event('api_bayer_dataset_error',[
                'request_id'=>$this->requestId,
                'dataset'=>$dataset,
                'type'=>get_class($error),
            ]);
            $this->recordAccess('api_error');
            $this->error('INTERNAL_ERROR','No se pudo completar la consulta.',500);
        }
    }

    public function facturasEs(): void {$this->serveSpanish('facturas');}
    public function guiasEs(): void {$this->serveSpanish('guias');}
    public function stockEs(): void {$this->serveSpanish('stock');}
    public function stockConsolidadoEs(): void {$this->serveSpanish('stock_consolidado');}
    public function todoEs(): void {$this->serveSpanish('todo');}

    private function serveSpanish(string $dataset): void
    {
        $this->guard();
        try{
            foreach(['desde'=>'from','hasta'=>'to','sucursal'=>'branch','busqueda'=>'q','estado_documento'=>'document_status'] as $es=>$en){
                if(isset($_GET[$es])&&!isset($_GET[$en]))$_GET[$en]=$_GET[$es];
            }
            if(($_GET['document_status']??null)==='1')$_GET['document_status']='VIGENTE';
            if(($_GET['document_status']??null)==='0')$_GET['document_status']='ANULADO';
            $filters=$this->filters();
            $service=new \App\Services\BayerSpanishService(\db());
            $sets=$dataset==='todo'?['facturas','guias','stock']:[$dataset];
            $inventory=$_GET['inventario']??'';
            if(!is_string($inventory)||!in_array($inventory,['','completo'],true)){
                throw new \InvalidArgumentException('inventario debe ser completo o estar ausente.');
            }
            if($dataset==='todo'&&$inventory==='completo')$sets[]='stock_consolidado';
            $data=[];$counts=[];
            foreach($sets as $name){
                $data[$name]=$name==='stock_consolidado'
                    ?(new \App\Services\UnifiedStockService(\db()))->apiRows($filters)
                    :$service->rows($name,$filters);
                $counts[$name]=count($data[$name]);
            }
            $this->recordAccess('api_bayer_v2_'.$dataset);
            $this->respond([
                'metadatos'=>['version_api'=>'v2','id_solicitud'=>$this->requestId,
                    'fecha_generacion'=>date(DATE_ATOM),'conjunto'=>$dataset,
                    'total_registros'=>array_sum($counts),'registros_por_conjunto'=>$counts,
                    'criterio_documentos'=>'PUBLICADOS',
                    'criterio_numeracion'=>'Número confirmado cuando existe; en otro caso, identificador registrado en el ERP. La publicación no acredita emisión fiscal.'],
                'datos'=>$dataset==='todo'?$data:$data[$dataset],
            ]);
        }catch(\InvalidArgumentException $e){$this->error('INVALID_FILTER',$e->getMessage(),422);}
        catch(HttpException $e){$this->error('INTEGRATION_ERROR',$e->getMessage(),$e->status);}
        catch(Throwable $e){
            \log_event('api_bayer_v2_error',['type'=>get_class($e)]);
            $this->error('INTERNAL_ERROR','No se pudo completar la consulta.',500);
        }
    }

    private function credentials(): array
    {
        $contentType=strtolower((string)($_SERVER['CONTENT_TYPE']??''));
        if(str_contains($contentType,'application/json')){
            $raw=file_get_contents('php://input');
            $payload=is_string($raw) && trim($raw)!=='' ? json_decode($raw,true) : null;
            if(!is_array($payload)){
                throw new HttpException(422,'JSON de autenticación inválido.');
            }
        }else{
            $payload=$_POST;
        }

        $email=$payload['email']??null;
        $password=$payload['password']??null;
        if(!is_string($email) || !is_string($password)){
            throw new HttpException(422,'Email y password son obligatorios.');
        }
        return [$email,$password];
    }

    private function filters(): array
    {
        $filters=[];

        foreach(['from','to'] as $key){
            $raw=$_GET[$key]??'';
            if(!is_string($raw)) throw new \InvalidArgumentException('Fecha inválida.');
            $value=trim($raw);
            if($value==='') continue;

            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
            if(!$date || $date->format('Y-m-d')!==$value){
                throw new \InvalidArgumentException('Las fechas deben usar el formato YYYY-MM-DD.');
            }
            $filters[$key]=$value;
        }

        if(isset($filters['from'],$filters['to']) && $filters['from']>$filters['to']){
            throw new \InvalidArgumentException('El rango de fechas es inválido.');
        }

        foreach(['branch','q'] as $key){
            $raw=$_GET[$key]??'';
            if(!is_string($raw)) throw new \InvalidArgumentException('Filtro inválido.');
            $value=trim($raw);
            if($value==='') continue;
            if(mb_strlen($value)>100) throw new \InvalidArgumentException('Filtro demasiado largo.');
            $filters[$key]=$value;
        }

        $rawStatus=$_GET['document_status']??'';
        if(!is_string($rawStatus)) throw new \InvalidArgumentException('Estado de comprobante inválido.');
        $documentStatus=strtoupper(trim($rawStatus));
        if($documentStatus!==''){
            if(!in_array($documentStatus,['VIGENTE','ANULADO'],true)){
                throw new \InvalidArgumentException('document_status debe ser VIGENTE o ANULADO.');
            }
            $filters['document_status']=$documentStatus;
        }

        return $filters;
    }

    private function guard(): void
    {
        if(!\config('app.api_enabled')){
            $this->recordAccess('api_disabled');
            $this->error('API_DISABLED','API deshabilitada.',503);
        }

        $authorization=(string)(
            $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? ''
        );

        if(!preg_match('/^Bearer\s+(.+)$/i',trim($authorization),$match)){
            $this->recordAccess('api_unauthorized');
            header('WWW-Authenticate: Bearer realm="Bayer Pucchun API"');
            $this->error('UNAUTHORIZED','Primero inicie sesión en /api/v2/auth/login y envíe el token Bearer obtenido.',401);
        }

        $token=trim($match[1]);
        try{
            $user=(new ApiTokenService())->authenticate($token);
        }catch(HttpException $error){
            $this->recordAccess($error->status===403?'api_forbidden':'api_unauthorized');
            if($error->status===401) header('WWW-Authenticate: Bearer realm="Bayer Pucchun API"');
            $code=$error->status===403?'FORBIDDEN':($error->status===503?'API_MISCONFIGURED':'UNAUTHORIZED');
            $this->error($code,$error->getMessage(),$error->status);
        }

        $this->apiUser=$user;
        $this->activeToken=$token;
    }

    private function meta(string $dataset,int $count,array $filters): array
    {
        return [
            'apiVersion'=>self::VERSION,
            'requestId'=>$this->requestId,
            'dataset'=>$dataset,
            'generatedAt'=>date(DATE_ATOM),
            'dataStatus'=>'PUBLICADO',
            'recordCount'=>$count,
            'filters'=>$filters,
            'quantityModel'=>[
                'quantity'=>'Número entero de productos o presentaciones.',
                'quantityUnit'=>'NIU',
                'measureUnit'=>'Unidad del catálogo/presentación del producto; no multiplica automáticamente quantity.',
            ],
        ];
    }

    private function prepareRows(string $dataset,array $rows): array
    {
        $allowZero=$dataset==='inventory';
        foreach($rows as &$row){
            $quantity=$row['quantity']??null;
            $integer=\quantity_integer_value($quantity,$allowZero);
            if($integer!==null){
                $row['quantity']=$integer;
                $row['quantityUnit']='NIU';
                $row['quantityMeaning']='PRODUCT_COUNT';
                continue;
            }

            // Compatibilidad segura con datos históricos: nunca truncar ni redondear una cantidad fraccionaria.
            $row['quantityUnit']='NIU';
            $row['quantityMeaning']='LEGACY_FRACTIONAL_REVIEW_REQUIRED';
        }
        unset($row);
        return $rows;
    }

    private function error(string $code,string $message,int $status): never
    {
        $this->respond([
            'meta'=>[
                'apiVersion'=>self::VERSION,
                'requestId'=>$this->requestId,
                'generatedAt'=>date(DATE_ATOM),
            ],
            'error'=>[
                'code'=>$code,
                'message'=>$message,
            ],
        ],$status);
    }

    private function respond(array $payload,int $status=200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('X-API-Version: '.(isset($payload['metadatos']['version_api'])?'v2':self::VERSION));
        header('X-Request-ID: '.$this->requestId);
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT
        );
        exit;
    }

    /** Traza el consumo sin guardar el Bearer token ni las credenciales. */
    private function recordAccess(string $action): void
    {
        try {
            $ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);
            $agent=substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,255);
            $userId=is_array($this->apiUser) ? (int)($this->apiUser['id']??0) : 0;
            $st=\db()->prepare('INSERT INTO bitacora_acceso(usuario_id,ip,user_agent,accion,fecha_hora) VALUES(?,?,?,?,NOW())');
            $st->execute([$userId>0?$userId:null,$ip!==''?$ip:null,$agent!==''?$agent:null,substr($action,0,30)]);
        } catch (Throwable $error) {
            \log_event('api_access_log_error',['request_id'=>$this->requestId]);
        }
    }
}
