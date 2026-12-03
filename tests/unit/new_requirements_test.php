<?php
declare(strict_types=1);

function req(bool $ok,string $message): void
{
    if(!$ok) throw new RuntimeException($message);
}

$root=dirname(__DIR__,2);
$read=static function(string $path)use($root):string{
    $content=file_get_contents($root.'/'.$path);
    if(!is_string($content)) throw new RuntimeException('No se pudo leer '.$path);
    return $content;
};

$docController=$read('app/Controllers/DocumentController.php');
$guideController=$read('app/Controllers/GuideController.php');
$docForm=$read('app/Views/documentos/form.php');
$guideForm=$read('app/Views/guias/form.php');
$docJs=$read('public/assets/js/documentos-captura.js');
$formsJs=$read('public/assets/js/forms.js');
$searchableJs=$read('public/assets/js/searchable-selects.js');
$navigationJs=$read('public/assets/js/navigation.js');
$stockForm=$read('app/Views/stock/form.php');
$masterForm=$read('app/Views/backoffice/master_form.php');
$guideIndex=$read('app/Views/guias/index.php');
$stockIndex=$read('app/Views/stock/index.php');
$routes=$read('routes/web.php');
$masterTable=$read('app/Views/backoffice/table.php');
$backofficeController=$read('app/Controllers/BackofficeController.php');
$bulk=$read('app/Views/components/bulk_workflow.php');
$exportPresentation=$read('app/Services/ExportPresentation.php');
$apiController=$read('app/Controllers/ApiController.php');
$apiEvolution=$read('app/Views/backoffice/evolution.php');
$appConfig=$read('config/app.php');
$lookupController=$read('app/Controllers/LookupController.php');
$masterRepo=$read('app/Repositories/MasterDataRepository.php');
$performanceMigration=$read('database/migrations/006_performance_indexes.sql');
$documentTypeMigration=$read('database/migrations/007_document_types.sql');
$voucherMigration=$read('database/migrations/008_estado_comprobante.sql');
$docIndex=$read('app/Views/documentos/index.php');
$docShow=$read('app/Views/documentos/show.php');
$documentScreen=$read('app/Services/DocumentScreenService.php');
$bayerDataService=$read('app/Services/BayerDataService.php');
req(!is_file($root.'/app/Services/OperationalNumberingService.php'),'No debe reutilizarse el numerador obsoleto sin control transaccional.');
req(is_file($root.'/app/Services/InternalNumberingService.php'),'El numerador transaccional debe existir.');

foreach([$docController,$guideController,$docForm,$guideForm,$docJs,$formsJs] as $content){
    req(!str_contains($content,'data-number-manual'),'No debe quedar el selector de numeración automática/manual.');
    req(!str_contains($content,'number_mode'),'No debe quedar number_mode en captura.');
    // La numeración ahora se asigna desde el servidor al guardar.

}
$fiscalCapture=$read('app/Views/components/fiscal_number_capture.php');
$softInit=$read('public/assets/js/soft-page-init.js');
$css=$read('public/assets/css/app.css');
req(str_contains($docForm,'components/fiscal_number_capture.php') && str_contains($guideForm,'components/fiscal_number_capture.php'),
    'Documentos y guías deben reutilizar el campo de numeración automática.');
req(str_contains($fiscalCapture,'readonly data-internal-number') && str_contains($fiscalCapture,'->preview(') && !str_contains($fiscalCapture,'name="numero_fiscal"'),
    'Mostrar vista previa de solo lectura y sin numeración manual.');
req(str_contains($css,'input[data-internal-number]') && str_contains($css,'background:#f1f7fc!important;color:#104572!important'),
    'Conservar los colores originales del número automático.');
req(str_contains($softInit,'data-fiscal-preview-url') && str_contains($softInit,"type?.addEventListener('change',refresh)") && str_contains($softInit,"branch?.addEventListener('change',refresh)"),
    'Actualizar vista previa al cambiar tipo de documento o sucursal.');
req(str_contains($routes,'/guias/siguiente-numero'),'Guía debe actualizar la vista previa de su correlativo.');
req(str_contains($docController,'createAutoNumbered(') && str_contains($guideController,'createAutoNumbered('),
    'La captura debe reservar el correlativo real al guardar.');
req(str_contains($routes,'/documentos/siguiente-numero'),
    'La vista previa debe actualizarse al cambiar el tipo de documento.');

req(str_contains($guideForm,'data-destination-save-client'),'La guía debe permitir guardar la ubicación del cliente.');
req(str_contains($formsJs,'cliente-ubicacion') || str_contains($guideForm,'/guias/cliente-ubicacion'),'Debe existir el endpoint de ubicación del cliente.');
req(str_contains($formsJs,'Ubicación vinculada') || str_contains($formsJs,'ubicación del cliente'),'Debe actualizarse la ubicación del cliente desde el formulario.');

foreach(['documentos','guias','stock'] as $module){
    req(str_contains($routes,"'/'.\$path.'/estado-masivo'") || str_contains($routes,"/$module/estado-masivo"),'Falta ruta masiva para '.$module);
    req(str_contains($bulk,"bulk_workflow_controls"),'Falta componente de workflow masivo.');
}
req(str_contains($bulk,'Validar todo') && str_contains($bulk,'Publicar todo'),'Faltan botones Validar todo/Publicar todo.');

foreach(['/maestros/nuevo','/maestros/guardar','/maestros/editar','/maestros/actualizar','/maestros/eliminar','/maestros/importar','/maestros/plantilla'] as $route){
    req(str_contains($routes,$route),'Falta ruta de catálogo: '.$route);
}
foreach(['Agregar uno','Importar Excel','Plantilla XLSX','data-master-delete'] as $needle){
    req(str_contains($masterTable,$needle),'Falta acción de catálogo: '.$needle);
}
req(str_contains($backofficeController,'$perPage=15;'),'Todos los catálogos maestros deben paginar a 15 filas.');
req(str_contains($backofficeController,"'pagination'=>["),'El controlador debe enviar metadatos de paginación.');
req(!str_contains($backofficeController,"LIMIT 300';"),'Catálogos maestros no deben volver a cargar 300 filas por clic.');
req(str_contains($masterTable,'catalog-pagination'),'La vista debe mostrar navegación paginada.');
req(str_contains($masterTable,'La búsqueda se actualiza automáticamente mientras escribes.'),'Catálogos maestros debe explicar la búsqueda automática.');
req(str_contains($navigationJs,"[data-master-search-form] input[name=\"q\"]"),'La búsqueda maestra debe reaccionar al escribir.');
req(str_contains($navigationJs,'liveMasterSearch'),'La búsqueda maestra debe actualizar resultados sin navegación completa.');
req(str_contains($navigationJs,"freshDoc.querySelector('.data-table-card')"),'La búsqueda en vivo debe reemplazar solamente la tabla de resultados.');
req(str_contains($navigationJs,'history.replaceState'),'La búsqueda automática no debe llenar el historial del navegador.');
req(str_contains($navigationJs,'input.focus({preventScroll:true})'),'La búsqueda automática debe mantener el foco en el campo.');
req(str_contains($navigationJs,"const delay=input.value.trim()==='' ? 60 : 110;"),'La búsqueda automática debe usar debounce corto de tiempo real.');
req(str_contains($navigationJs,'masterSearchController?.abort()'),'La búsqueda automática debe cancelar consultas anteriores.');
req(str_contains($masterTable,"\$isMasterTable=(\$base??'')==='/maestros';"),'La paginación debe quedar aislada a Catálogos maestros.');
req(str_contains($masterTable,"\$searchQuery=\$isMasterTable ? trim((string)(\$q??'')) : '';"),'La vista compartida no debe asumir que q existe en Publicaciones/Auditoría.');
req(str_contains($masterTable,'50 registros por página') || str_contains($masterTable,'$perPage'),'La vista debe explicar la carga paginada.');
req(str_contains($guideForm,'Escribe inicio del departamento...') && str_contains($guideForm,'Escribe inicio de la provincia...') && str_contains($guideForm,'Escribe inicio del distrito...'),'Guías debe usar buscadores autocompletables por prefijo para el ubigeo.');
req(str_contains($guideForm,'Escribe código o inicio del vendedor...') && str_contains($guideForm,'Escribe código o inicio de la sucursal...'),'Guías debe permitir buscar vendedor y sucursal por prefijo.');
req(str_contains($stockForm,'Escribe código o inicio del almacén...') && str_contains($stockForm,'Escribe inicio del lote...'),'Stock debe usar autocompletado por prefijo para almacén y lote.');
req(str_contains($searchableJs,'function refresh(select)'),'Los selects buscables deben refrescar opciones dinámicas.');
req(str_contains($formsJs,'BP_SearchableSelects?.refresh?.(select)'),'Los cascados de ubigeo/lote deben sincronizar el buscador.');
req(str_contains($masterForm,'data-search-select'),'Los formularios maestros deben buscar relaciones sin scroll largo.');
req(str_contains($guideIndex,'Mostrando') && str_contains($stockIndex,'15 por página') && str_contains($stockIndex,'stock-product-totals'),'Guías y el inventario consolidado Stock deben conservar paginación e indicadores individuales.');
req(str_contains($backofficeController,'$perPage=15;'),'Backoffice debe limitar las tablas a 15 filas.');

req(str_contains($routes,"/lookups"),'Debe existir endpoint interno de búsquedas bajo demanda.');
req(str_contains($lookupController,"'productos'=>") && str_contains($lookupController,"'clientes'=>"),'Lookup remoto debe cubrir productos y clientes.');
req(str_contains($lookupController,"'provincias'=>") && str_contains($lookupController,"'distritos'=>"),'Lookup remoto debe cubrir ubigeo dependiente.');
req(str_contains($searchableJs,'remoteCache') && str_contains($searchableJs,'fetch('),'Autocompletado debe consultar bajo demanda y reutilizar resultados.');
req(str_contains($searchableJs,'160'),'Autocompletado remoto debe usar debounce para evitar consultas por cada tecla.');
req(str_contains($searchableJs,'limit: Math.max(5, Math.min(20'),'Autocompletado remoto debe limitar las coincidencias.');
req(str_contains($searchableJs,'prefix.startsWith(term)'),'Selects locales deben filtrar únicamente por inicio.');
req(str_contains($lookupController,'if($chars<=1) $limit=min($limit,8);'),'Una sola letra debe devolver un máximo pequeño de coincidencias.');
req(!str_contains($lookupController,"'%'.\$q.'%'"),'Lookups remotos no deben buscar substrings intermedios.');
req(!str_contains($backofficeController,"'%'.\$q.'%'"),'Catálogos maestros deben buscar por prefijo.');
req(!str_contains($bayerDataService,"'%'.\$q.'%'"),'Portal Bayer debe buscar por prefijo.');
req(!str_contains($guideForm,'window.BP_PRODUCTS') && !str_contains($guideForm,'window.BP_GEO'),'Guías no debe incrustar miles de productos/ubigeos en el HTML.');
req(!str_contains($stockForm,'window.BP_PRODUCTS') && !str_contains($stockForm,'window.BP_LOTES'),'Stock no debe incrustar catálogos completos en JavaScript.');
req(str_contains($docForm,"/lookups?type=productos") && str_contains($docForm,"/lookups?type=clientes"),'Documentos debe buscar productos y clientes en servidor.');
req(!str_contains($docForm,"/lookups?type=sucursales"),'Sucursal en Documentos debe ser lista directa, no autocompletado remoto.');
req(!str_contains($docForm,"'tipo_documento_id'=>['Buscar tipo de documento"),'Tipo de documento debe ser lista directa, no buscador.');
req(str_contains($documentScreen,"WHERE codigo IN ('FAC','BOL','NCR','NDB')"),'Documentos debe mostrar Factura, Boleta, Nota de crédito y Nota de débito.');
req(str_contains($documentScreen,'$m->sucursales()'),'Documentos debe cargar las sucursales activas para el selector directo.');
req(str_contains($documentTypeMigration,"('FAC','Factura','01')") && str_contains($documentTypeMigration,"('BOL','Boleta','03')"),'Migración 007 debe asegurar Factura y Boleta.');
req(str_contains($documentTypeMigration,"VALUES (7,'Factura y Boleta"),'Migración 007 debe quedar registrada.');
req(str_contains($voucherMigration,"estado_comprobante ENUM('VIGENTE','ANULADO')"),'Migración 008 debe agregar estado comercial del comprobante.');
req(str_contains($voucherMigration,"('NCR','Nota de crédito','07')") && str_contains($voucherMigration,"('NDB','Nota de débito','08')"),'Migración 008 debe incorporar notas de crédito y débito.');
req(str_contains($voucherMigration,"VALUES (8,'Estado comercial del comprobante"),'Migración 008 debe quedar registrada.');
req(str_contains($docForm,'header[estado_comprobante]') && str_contains($docForm,'Vigente') && str_contains($docForm,'Anulado'),'Captura de documentos debe permitir estado VIGENTE/ANULADO.');
req(str_contains($docIndex,'doc_state') && str_contains($docIndex,'Comprobante'),'Listado de documentos debe filtrar y mostrar estado comercial.');
req(str_contains($routes,"/documentos/estado-comprobante"),'Debe existir ruta para actualizar el estado comercial después de guardar.');
req(str_contains($docShow,'Actualizar comprobante'),'Detalle del documento debe permitir cambiar vigencia comercial.');
req(str_contains($bayerDataService,'dc.estado_comprobante documentStatus'),'Dataset de ventas debe exponer documentStatus.');
req(str_contains($apiController,"'document_status'"),'API debe aceptar filtro document_status.');
req(str_contains($exportPresentation,"'documentStatus' => 'Estado del comprobante'"),'Exportaciones deben etiquetar el estado del comprobante.');
req(str_contains($guideForm,"/lookups?type=productos") && str_contains($guideForm,"/lookups?type=clientes"),'Guías debe buscar productos y clientes en servidor.');
req(str_contains($stockForm,"/lookups?type=productos") && str_contains($stockForm,"/lookups?type=almacenes"),'Stock debe buscar productos y almacenes en servidor.');
req(str_contains($masterRepo,'productosByIds') && str_contains($masterRepo,'clientesByIds'),'Formularios deben poder cargar solamente maestros seleccionados.');
req(!str_contains($guideController,'->productos()'),'Guías no debe cargar todos los productos al abrir/guardar.');
req(!str_contains($read('app/Controllers/StockController.php'),'->productos()'),'Stock no debe cargar todos los productos al abrir/guardar.');
req(str_contains($docController,'catalogsFor('),'Documentos debe usar catálogos mínimos por selección.');
req(str_contains($masterForm,"/lookups?type=ubicaciones"),'Ubicación habitual de maestros debe buscarse bajo demanda.');
req(str_contains($performanceMigration,'ix_productos_estado_nombre') && str_contains($performanceMigration,'ix_documentos_cliente_fecha'),'Migración 006 debe crear índices de búsqueda e historial.');
req(str_contains($performanceMigration,"VALUES (6,'Indices de rendimiento"),'Migración 006 debe quedar registrada.');

req(str_contains($exportPresentation,"\\public_path(ltrim(\$relative, '/'))"),'PDF/XLSX deben resolver logos desde la raíz pública real de cPanel.');
req(!str_contains($exportPresentation,"base_path('public/'"),'Exportaciones no deben asumir que el Document Root es /public.');

req(!str_contains($routes,'/api/v1/'),'La API pública utiliza exclusivamente rutas v2.');
req(str_contains($routes,"/api/v2/auth/login") && str_contains($routes,"/api/v2/auth/logout"),'Faltan endpoints de login/logout API.');
req(str_contains($routes,"postApi('/api/v2/auth/login"),'El login API debe aceptar POST sin CSRF de sesión web.');
req(str_contains($apiController,'ApiTokenService') && str_contains($apiController,'Primero inicie sesión'),'La API debe exigir token emitido tras login.');
req(!str_contains($appConfig,"'api_token' =>"),'No debe quedar token API fijo compartido en configuración.');
req(!str_contains($apiEvolution,'Token configurado:'),'El panel API no debe seguir mostrando el token fijo antiguo.');
req(!str_contains($apiEvolution,'API_TOKEN'),'El panel API no debe pedir API_TOKEN en .env.');
req(str_contains($apiEvolution,'Usuario + Bearer temporal'),'El panel API debe explicar la autenticación nueva.');
req(str_contains($apiEvolution,'/login'),'El panel API debe mostrar el endpoint de login.');
req(str_contains($apiEvolution,'/todo') && str_contains($apiEvolution,'/facturas') && str_contains($apiEvolution,'/guias') && str_contains($apiEvolution,'/stock'),'Panel debe anunciar rutas v2.');
req(!str_contains($apiEvolution,'/sales') && !str_contains($apiEvolution,'/shipments') && !str_contains($apiEvolution,'/inventory'),'No mostrar rutas de extracción antiguas.');
req(str_contains($apiEvolution,'estado_documento=1'),'Panel debe explicar filtros españoles.');
$apiPanelController=$read('app/Controllers/BackofficeController.php');
req(str_contains($apiPanelController,"'/api/v2/bayer'") && str_contains($apiPanelController,'->countRows('),'Panel debe usar rutas y contadores v2.');
req(str_contains($apiPanelController,"'/api/v2/auth'") && !str_contains($apiPanelController,'/api/v1/'),'El panel debe mostrar la autenticación v2.');
req(!str_contains($apiEvolution,'/api/v1/'),'La vista no debe anunciar autenticación v1.');
req(str_contains($apiEvolution,'/todo?inventario=completo') && str_contains($apiEvolution,'/stock-consolidado') && str_contains($apiEvolution,'UnifiedStockService::apiFields()'),'Panel presenta los cuatro conjuntos con campos reales.');
req(str_contains($apiPanelController,"counts['stock_consolidado']"),'Panel incluye contador del inventario consolidado.');
req(!str_contains($apiController,'/api/v1/') && str_contains($apiController,"VERSION = 'v2'"),'Controlador y respuesta de autenticación deben usar v2.');
req(str_contains($apiController,"'unidad_medida'=>"),'El contrato debe anunciar la unidad de medida.');

$portalData=$read('app/Views/dashboard/bayer/data.php');
$portalController=$read('app/Controllers/BayerController.php');
$exportController=$read('app/Controllers/ExportController.php');
$apiXlsx=$read('app/Services/SimpleXlsxExporter.php');
req(str_contains($portalController,'BayerSpanishService::fields(') && str_contains($portalController,'->countRows(') && str_contains($portalData,'Datos API v2') && str_contains($portalData,'Reporte operativo'),'Portal debe ofrecer contrato v2 y conservar reportes operativos.');
req(str_contains($exportController,'BayerSpanishService::fields(') && str_contains($apiXlsx,"$"."apiFields===null&&in_array"),'Excel v2 conserva encabezados sin aplicar agrupación operativa.');

echo "Nuevos requisitos UI/rutas: OK\n";
