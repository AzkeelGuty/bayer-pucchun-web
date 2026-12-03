<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\HttpException;
use App\Policies\AccessPolicy;
use App\Repositories\{DocumentRepository,GuideRepository,StockRepository};
use App\Services\{ApiTokenService,MasterCatalogService,BayerSpanishService};

final class BackofficeController
{
    public function masters(): void
    {
        \require_role('ADMIN');
        $rawTab=$_GET['tab']??'clientes';
        $key=is_string($rawTab)?$rawTab:'clientes';
        $catalogs=[
            'clientes'=>[
                'title'=>'Clientes',
                'select'=>"SELECT c.id,c.codigo,c.tipo_doc,c.nro_doc,c.razon_social,d.nombre distrito,p.nombre provincia,dp.nombre departamento FROM clientes c LEFT JOIN distritos d ON d.id=c.distrito_id LEFT JOIN provincias p ON p.id=c.provincia_id LEFT JOIN departamentos dp ON dp.id=c.departamento_id",
                'search'=>['c.codigo','c.nro_doc','c.razon_social'],
                'order'=>'c.razon_social',
            ],
            'productos'=>[
                'title'=>'Productos',
                'select'=>"SELECT pr.id,pr.codigo,pr.nombre,c.nombre categoria,m.nombre marca,u.codigo unidad,IF(pr.estado=1,'ACTIVO','INACTIVO') estado FROM productos pr LEFT JOIN categorias_producto c ON c.id=pr.categoria_id LEFT JOIN marcas m ON m.id=pr.marca_id LEFT JOIN unidades_medida u ON u.id=pr.unidad_base_id",
                'search'=>['pr.codigo','pr.nombre','u.codigo'],
                'order'=>'pr.nombre',
            ],
            'proveedores'=>[
                'title'=>'Proveedores',
                'select'=>"SELECT id,codigo,nombre,IF(estado=1,'ACTIVO','INACTIVO') estado FROM proveedores",
                'search'=>['codigo','nombre'],
                'order'=>'nombre',
            ],
            'vendedores'=>[
                'title'=>'Vendedores',
                'select'=>"SELECT id,codigo,TRIM(CONCAT(nombres,' ',COALESCE(apellidos,''))) vendedor,email,IF(estado=1,'ACTIVO','INACTIVO') estado FROM vendedores",
                'search'=>['codigo','nombres','apellidos','email'],
                'order'=>'nombres',
            ],
            'sucursales'=>[
                'title'=>'Sucursales',
                'select'=>"SELECT s.id,s.codigo,s.nombre,e.razon_social empresa,s.direccion,d.nombre distrito,IF(s.estado=1,'ACTIVO','INACTIVO') estado FROM sucursales s JOIN empresas e ON e.id=s.empresa_id LEFT JOIN distritos d ON d.id=s.distrito_id",
                'search'=>['s.codigo','s.nombre','e.razon_social','s.direccion'],
                'order'=>'s.nombre',
            ],
            'almacenes'=>[
                'title'=>'Almacenes',
                'select'=>"SELECT a.id,a.codigo,a.nombre,a.tipo,s.nombre sucursal,IF(a.estado=1,'ACTIVO','INACTIVO') estado FROM almacenes a JOIN sucursales s ON s.id=a.sucursal_id",
                'search'=>['a.codigo','a.nombre','a.tipo','s.nombre'],
                'order'=>'a.nombre',
            ],
            'unidades'=>[
                'title'=>'Unidades de medida',
                'select'=>"SELECT id,codigo,nombre,abreviatura,factor_base FROM unidades_medida",
                'search'=>['codigo','nombre','abreviatura'],
                'order'=>'nombre',
            ],
            'empresas'=>[
                'title'=>'Empresas',
                'select'=>"SELECT id,ruc,razon_social,nombre_comercial,IF(estado=1,'ACTIVO','INACTIVO') estado FROM empresas",
                'search'=>['ruc','razon_social','nombre_comercial'],
                'order'=>'razon_social',
            ],
            'tipos'=>[
                'title'=>'Tipos de documento',
                'select'=>"SELECT id,codigo,nombre,sunat_code FROM tipos_documento",
                'search'=>['codigo','nombre','sunat_code'],
                'order'=>'nombre',
            ],
            'ubigeo'=>[
                'title'=>'Ubigeo',
                'select'=>"SELECT d.id,dp.nombre departamento,p.nombre provincia,d.nombre distrito FROM distritos d JOIN provincias p ON p.id=d.provincia_id JOIN departamentos dp ON dp.id=p.departamento_id",
                'search'=>['dp.nombre','p.nombre','d.nombre'],
                'order'=>'dp.nombre,p.nombre,d.nombre',
            ],
        ];
        if(!isset($catalogs[$key])) throw new HttpException(404,'Catálogo no encontrado.');

        $rawQuery=$_GET['q']??'';
        $q=is_scalar($rawQuery)?trim((string)$rawQuery):'';
        if(mb_strlen($q)>80) $q=mb_substr($q,0,80);
        $cfg=$catalogs[$key];
        $rows=[];
        $catalogNotice=null;

        // Paginación real en servidor: evita traer y renderizar 300 filas en
        // cada clic. Con catálogos de miles de productos esto reduce mucho
        // el tamaño de la respuesta HTML y el trabajo del navegador.
        $perPage=15;
        $page=max(1,(int)($_GET['page'] ?? 1));
        $totalRows=0;
        $totalPages=1;

        // "Proveedores" fue agregado en la migración 004. En instalaciones
        // existentes que todavía no la ejecutaron, no debe provocar un Error 500.
        if($key==='proveedores' && !$this->tableExists('proveedores')){
            $catalogNotice='El catálogo de proveedores todavía no está inicializado en esta base de datos. Ejecute la migración 004_catalogos_masivos_busqueda.sql.';
        } else {
            $baseSql=$cfg['select'];
            $params=[];
            if($q!==''){
                $parts=[];
                foreach($cfg['search'] as $column){
                    $parts[]=$column.' LIKE ?';
                    $params[]=$q.'%';
                }
                $baseSql.=' WHERE ('.implode(' OR ',$parts).')';
            }

            $count=\db()->prepare('SELECT COUNT(*) FROM ('.$baseSql.') catalog_count');
            $count->execute($params);
            $totalRows=(int)$count->fetchColumn();
            $totalPages=max(1,(int)ceil($totalRows/$perPage));
            if($page>$totalPages) $page=$totalPages;
            $offset=($page-1)*$perPage;

            $sql=$baseSql.' ORDER BY '.$cfg['order'].' LIMIT '.$perPage.' OFFSET '.$offset;
            $st=\db()->prepare($sql);
            $st->execute($params);
            $rows=$st->fetchAll();
            if($key==='productos'){
                $ready=(new MasterCatalogService())->availabilityIssue('productos')===null;
                $service=$ready?new MasterCatalogService():null;
                foreach($rows as &$product){
                    if($service!==null){
                        $detail=$service->find('productos',(int)$product['id']);
                        $product['precio_venta']=$detail['precio_venta']??null;
                        $product['stock_actual']=$detail['stock_actual']??'';
                    }else{
                        $product['precio_venta']=null;
                        $product['stock_actual']='';
                    }
                }
                unset($product);
            }

        }

        $tabs=[];
        foreach($catalogs as $tabKey=>$tabCfg) $tabs[$tabKey]=$tabCfg['title'];

        $masterService=new MasterCatalogService();
        $masterAdmin=\has_role('ADMIN');
        $masterIssue=$catalogNotice ?? $masterService->availabilityIssue($key);

        \view('backoffice.table',[
            'section'=>'Catálogos maestros',
            'title'=>$cfg['title'],
            'rows'=>$rows,
            'tabs'=>$tabs,
            'active'=>$key,
            'base'=>'/maestros',
            'q'=>$q,
            'catalogNotice'=>$catalogNotice,
            'masterMeta'=>$masterService->definition($key),
            'masterAdmin'=>$masterAdmin,
            'masterManageIssue'=>$masterIssue,
            'masterManageAvailable'=>$masterAdmin && $masterIssue===null,
            'pagination'=>[
                'page'=>$page,
                'perPage'=>$perPage,
                'total'=>$totalRows,
                'pages'=>$totalPages,
            ],
        ]);
    }

    private function tableExists(string $table): bool
    {
        $st=\db()->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $st->execute([$table]);
        return (int)$st->fetchColumn()>0;
    }

    private function paginateSql(string $sql,string $orderBy): array
    {
        $perPage=15;
        $page=max(1,(int)($_GET['page']??1));
        $total=(int)\db()->query('SELECT COUNT(*) FROM ('.$sql.') page_count')->fetchColumn();
        $pages=max(1,(int)ceil($total/$perPage));
        if($page>$pages) $page=$pages;
        $offset=($page-1)*$perPage;
        $rows=\db()->query($sql.' '.$orderBy.' LIMIT '.$perPage.' OFFSET '.$offset)->fetchAll();
        return [$rows,[
            'page'=>$page,
            'perPage'=>$perPage,
            'total'=>$total,
            'pages'=>$pages,
        ]];
    }

    public function homologations(): void
    {
        \require_role('ADMIN');
        $rawTab=$_GET['tab']??'productos';
        $key=is_string($rawTab)?$rawTab:'productos';
        if($key==='productos'){
            // Productos Bayer tiene códigos, inventarios y precios propios.
            // Los antiguos registros de homologación se preservan para compatibilidad.
            (new BayerCatalogController())->index();
            return;
        }
        $maps=[
            'productos'=>['Productos Bayer',"SELECT h.id,p.nombre partner,pr.codigo codigo_interno,pr.nombre producto,h.material_id codigo_bayer,h.material_name nombre_bayer,IF(h.estado=1,'ACTIVO','INACTIVO') estado,h.valid_from,h.valid_until FROM homologacion_productos_bayer h JOIN partners p ON p.id=h.partner_id JOIN productos pr ON pr.id=h.producto_id"],
            'clientes'=>['Clientes Bayer',"SELECT h.id,p.nombre partner,c.nro_doc codigo_interno,c.razon_social cliente,h.customer_id codigo_bayer,h.customer_name nombre_bayer,IF(h.estado=1,'ACTIVO','INACTIVO') estado,h.valid_from,h.valid_until FROM homologacion_clientes h JOIN partners p ON p.id=h.partner_id JOIN clientes c ON c.id=h.cliente_id"],
            'unidades'=>['Unidades Bayer',"SELECT h.id,p.nombre partner,u.codigo codigo_interno,u.nombre unidad,h.external_unit_code codigo_bayer,h.external_unit_name nombre_bayer,IF(h.estado=1,'ACTIVO','INACTIVO') estado,h.valid_from,h.valid_until FROM homologacion_unidades h JOIN partners p ON p.id=h.partner_id JOIN unidades_medida u ON u.id=h.unidad_id"],
            'sucursales'=>['Sucursales Bayer',"SELECT h.id,p.nombre partner,s.codigo codigo_interno,s.nombre sucursal,h.branch_id codigo_bayer,h.branch_name nombre_bayer,IF(h.estado=1,'ACTIVO','INACTIVO') estado,h.valid_from,h.valid_until FROM homologacion_sucursales h JOIN partners p ON p.id=h.partner_id JOIN sucursales s ON s.id=h.sucursal_id"],
            'almacenes'=>['Almacenes Bayer',"SELECT h.id,p.nombre partner,a.codigo codigo_interno,a.nombre almacen,h.warehouse_id codigo_bayer,h.warehouse_name nombre_bayer,IF(h.estado=1,'ACTIVO','INACTIVO') estado,h.valid_from,h.valid_until FROM homologacion_almacenes h JOIN partners p ON p.id=h.partner_id JOIN almacenes a ON a.id=h.almacen_id"],
            'vendedores'=>['Vendedores Bayer',"SELECT h.id,p.nombre partner,v.codigo codigo_interno,TRIM(CONCAT(v.nombres,' ',COALESCE(v.apellidos,''))) vendedor,h.sales_id codigo_bayer,h.sales_name nombre_bayer,IF(h.estado=1,'ACTIVO','INACTIVO') estado,h.valid_from,h.valid_until FROM homologacion_vendedores h JOIN partners p ON p.id=h.partner_id JOIN vendedores v ON v.id=h.vendedor_id"],
        ];
        if(!isset($maps[$key])) throw new HttpException(404,'Homologación no encontrada.');
        [$title,$sql]=$maps[$key];
        $rawQuery=$_GET['q']??'';
        $q=is_scalar($rawQuery)?trim((string)$rawQuery):'';
        if(mb_strlen($q)>80) $q=mb_substr($q,0,80);
        $source=' FROM ('.$sql.') hx';
        $params=[];
        if($q!==''){
            $source.=' WHERE (partner LIKE ? OR codigo_interno LIKE ? OR codigo_bayer LIKE ? OR nombre_bayer LIKE ?)';
            $params=array_fill(0,4,$q.'%');
        }
        $db=\db();
        $st=$db->prepare('SELECT COUNT(*)'.$source);
        $st->execute($params);
        $total=(int)$st->fetchColumn();
        $perPage=15;
        $pages=max(1,(int)ceil($total/$perPage));
        $page=min($pages,max(1,(int)($_GET['page']??1)));
        $offset=($page-1)*$perPage;
        $st=$db->prepare('SELECT *'.$source.' ORDER BY id DESC LIMIT '.$perPage.' OFFSET '.$offset);
        $st->execute($params);
        $rows=$st->fetchAll();
        $pagination=['page'=>$page,'perPage'=>$perPage,'total'=>$total,'pages'=>$pages];
        \view('backoffice.table',[
            'section'=>'Homologaciones Bayer','title'=>$title,'rows'=>$rows,
            'tabs'=>array_map(fn($v)=>$v[0],$maps),'active'=>$key,
            'base'=>'/homologaciones','pagination'=>$pagination,'q'=>$q,
            'homologationManageAvailable'=>true,
        ]);
    }

    public function validation(): void
    {
        \require_role('ADMIN','SUPERVISOR');
        $perPage=15;
        $union="
            SELECT 'documentos' module,'Documentos' dataset,h.id,h.fecha,NULL fecha_stock,h.numero,NULL almacen,h.estado_registro,h.version
            FROM documentos_cabecera h
            WHERE h.estado_registro IN ('BORRADOR','VALIDADO','OBSERVADO')
            UNION ALL
            SELECT 'guias','Guías',g.id,g.fecha,NULL,g.numero,NULL,g.estado_registro,g.version
            FROM guias_cabecera g
            WHERE g.estado_registro IN ('BORRADOR','VALIDADO','OBSERVADO')
            UNION ALL
            SELECT 'stock','Stock',s.id,NULL,s.fecha_stock,NULL,a.nombre,s.estado_registro,s.version
            FROM stock_cabecera s
            JOIN almacenes a ON a.id=s.almacen_id
            WHERE s.estado_registro IN ('BORRADOR','VALIDADO','OBSERVADO')
        ";
        $total=(int)\db()->query('SELECT COUNT(*) FROM ('.$union.') pending_rows')->fetchColumn();
        $pages=max(1,(int)ceil($total/$perPage));
        $page=min($pages,max(1,(int)($_GET['page']??1)));
        $offset=($page-1)*$perPage;
        $rows=\db()->query(
            'SELECT * FROM ('.$union.') pending_rows
             ORDER BY CASE estado_registro WHEN \'VALIDADO\' THEN 0 WHEN \'BORRADOR\' THEN 1 ELSE 2 END,
                      COALESCE(fecha,fecha_stock) DESC,id DESC
             LIMIT '.$perPage.' OFFSET '.$offset
        )->fetchAll();

        $counts=['BORRADOR'=>0,'VALIDADO'=>0,'OBSERVADO'=>0];
        $countRows=\db()->query(
            "SELECT estado_registro,COUNT(*) total FROM (
                SELECT estado_registro FROM documentos_cabecera WHERE estado_registro IN ('BORRADOR','VALIDADO','OBSERVADO')
                UNION ALL SELECT estado_registro FROM guias_cabecera WHERE estado_registro IN ('BORRADOR','VALIDADO','OBSERVADO')
                UNION ALL SELECT estado_registro FROM stock_cabecera WHERE estado_registro IN ('BORRADOR','VALIDADO','OBSERVADO')
             ) pending_states GROUP BY estado_registro"
        )->fetchAll();
        foreach($countRows as $row) $counts[(string)$row['estado_registro']]=(int)$row['total'];

        \view('backoffice.validation',[
            'rows'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages,'perPage'=>$perPage,
            'validationCounts'=>$counts,
        ]);
    }

    public function publications(): void
    {
        \require_role('ADMIN','SUPERVISOR','GERENCIA');
        $sql="SELECT p.id,p.modulo,p.fecha_publicacion,p.estado,u.nombre usuario,COUNT(dp.id) registros FROM publicaciones p JOIN usuarios u ON u.id=p.usuario_id LEFT JOIN detalle_publicacion dp ON dp.publicacion_id=p.id GROUP BY p.id";
        [$rows,$pagination]=$this->paginateSql($sql,'ORDER BY fecha_publicacion DESC');
        \view('backoffice.table',['section'=>'Control','title'=>'Registro de publicaciones','rows'=>$rows,'tabs'=>[],'active'=>'','base'=>'/publicaciones','pagination'=>$pagination]);
    }

    public function reports(): void
    {
        \require_role('ADMIN','SUPERVISOR','GERENCIA');
        $sql="SELECT e.id,e.nombre_archivo,e.tipo_dataset,e.formato,e.record_count,e.resultado,e.generated_at,u.nombre usuario FROM exportaciones e JOIN usuarios u ON u.id=e.usuario_id";
        [$rows,$pagination]=$this->paginateSql($sql,'ORDER BY generated_at DESC');
        $stockReport=new \App\Services\UnifiedStockService();
        $stockStatus=$stockReport->overview();
        \view('backoffice.reports',[
            'rows'=>$rows,'pagination'=>$pagination,
            'stockReportSummary'=>$stockStatus,
            'stockReportWarehouses'=>$stockReport->warehouses(),
            'stockMovimientosDisponibles'=>(new \App\Services\StockMovementService())->installed()
        ]);
    }

    public function audit(): void
    {
        \require_role('ADMIN','SUPERVISOR','GERENCIA');
        $sql="SELECT a.id,a.fecha_hora,u.nombre usuario,a.modulo,a.accion,a.entidad_id,a.resultado,a.ip FROM auditoria_acciones a JOIN usuarios u ON u.id=a.usuario_id";
        [$rows,$pagination]=$this->paginateSql($sql,'ORDER BY fecha_hora DESC');
        \view('backoffice.table',['section'=>'Trazabilidad','title'=>'Auditoría de acciones','rows'=>$rows,'tabs'=>[],'active'=>'','base'=>'/auditoria','pagination'=>$pagination]);
    }

    public function security(): void
    {
        \require_role('ADMIN');
        $users=\db()->query("SELECT u.id,u.nombre,u.email,u.foto_perfil,u.cargo,u.telefono,IF(u.estado=1,'ACTIVO','INACTIVO') estado,GROUP_CONCAT(r.nombre ORDER BY r.nombre SEPARATOR ', ') roles,u.created_at FROM usuarios u LEFT JOIN usuario_rol ur ON ur.usuario_id=u.id LEFT JOIN roles r ON r.id=ur.rol_id WHERE u.email NOT LIKE 'historico-%@pucchun.pe' GROUP BY u.id ORDER BY u.estado DESC,u.nombre")->fetchAll();
        $roles=\db()->query("SELECT r.id,r.nombre,r.descripcion,IF(r.estado=1,'ACTIVO','INACTIVO') estado,COUNT(DISTINCT CASE WHEN u.estado=1 AND u.email NOT LIKE 'historico-%@pucchun.pe' THEN ur.usuario_id END) usuarios,COUNT(DISTINCT rp.permiso_id) permisos FROM roles r LEFT JOIN usuario_rol ur ON ur.rol_id=r.id LEFT JOIN usuarios u ON u.id=ur.usuario_id LEFT JOIN rol_permiso rp ON rp.rol_id=r.id GROUP BY r.id ORDER BY r.id")->fetchAll();
        $sessionSql="SELECT b.fecha_hora,u.nombre usuario,b.ip,b.user_agent,b.accion FROM bitacora_acceso b LEFT JOIN usuarios u ON u.id=b.usuario_id";
        [$sessions,$sessionPagination]=$this->paginateSql($sessionSql,'ORDER BY fecha_hora DESC');
        \view('backoffice.security',['users'=>$users,'roles'=>$roles,'sessions'=>$sessions,'sessionPagination'=>$sessionPagination]);
    }

    public function evolution(): void
    {
        \require_role('ADMIN','SUPERVISOR','GERENCIA');

        $counts=[];
        $apiDataReady=true;
        $apiDataIssue=null;
        try{
            $service=new BayerSpanishService(\db());
            foreach(['facturas','guias','stock'] as $dataset){
                $counts[$dataset]=$service->countRows($dataset);
            }
            $summary=(new \App\Services\UnifiedStockService(\db()))->overview();
            $counts['stock_consolidado']=(int)$summary['total_filas'];
        }catch(\Throwable $error){
            $counts=[];
            $apiDataReady=false;
            $apiDataIssue=$error instanceof HttpException ? $error->getMessage() : 'No se pudo consultar la información de la API v2.';
            if(!($error instanceof HttpException))\log_event('api_panel_v2_error',['type'=>get_class($error)]);
        }

        $apiStorageReady=true;
        $apiStorageIssue=null;
        try{
            (new ApiTokenService())->assertStorageReady();
        }catch(HttpException $error){
            $apiStorageReady=false;
            $apiStorageIssue=$error->getMessage();
        }

        \view('backoffice.evolution',[
            'apiEnabled'=>(bool)\config('app.api_enabled'),
            'apiStorageReady'=>$apiStorageReady,
            'apiStorageIssue'=>$apiStorageIssue,
            'apiTokenTtl'=>(int)\config('app.api_token_ttl',28800),
            'apiBase'=>rtrim((string)\config('app.url'),'\/').'/api/v2/bayer',
            'apiAuthBase'=>rtrim((string)\config('app.url'),'\/').'/api/v2/auth',
            'apiCounts'=>$counts,
            'apiDataReady'=>$apiDataReady,
            'apiDataIssue'=>$apiDataIssue,
        ]);
    }
}
