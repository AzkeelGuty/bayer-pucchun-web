<?php
$apiReady = $apiEnabled && $apiStorageReady && $apiDataReady;
$totalRows = $apiDataReady ? array_sum($apiCounts) : null;
$ttlHours = max(1, (int)round(((int)$apiTokenTtl) / 3600));
$datasets = [
    'facturas'=>[
        'title'=>'Documentos','icon'=>'bi-receipt',
        'types'=>'Facturas, boletas, notas de crédito y débito',
        'groups'=>['Distribuidor y sucursal','Documento, estado y medio de pago','Cliente y vendedor','Productos, cantidades, precios e importes','Ubicación de despacho'],
        'path'=>'/facturas',
    ],
    'guias'=>[
        'title'=>'Guías de remisión','icon'=>'bi-truck',
        'types'=>'Guías y documentos de origen',
        'groups'=>['Distribuidor y sucursal','Guía, estado y fecha','Documento de origen','Cliente y vendedor','Productos, cantidades y despacho'],
        'path'=>'/guias',
    ],
    'stock'=>[
        'title'=>'Stock e inventario','icon'=>'bi-box-seam',
        'types'=>'Registros de existencias publicadas',
        'groups'=>['Distribuidor y fecha de stock','Código, nombre y ubicación del almacén','Productos y unidades de medida','Cantidades, lotes y vencimientos'],
        'path'=>'/stock',
    ],
];
$totalFields=0;
foreach($datasets as $key=>&$dataset){
    $dataset['fields']=\App\Services\BayerSpanishService::fields($key);
    $totalFields+=count($dataset['fields']);
}
unset($dataset);
?>
<section class="page-header">
    <div>
        <div class="page-eyebrow"><i class="bi bi-plug"></i> INTEGRACIÓN BAYER</div>
        <h1 class="page-title">API REST Bayer v2</h1>
        <p class="page-subtitle">Documentos · Guías de remisión · Stock e inventario</p>
    </div>
</section>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-body">
                <div class="page-eyebrow mb-2"><i class="bi bi-activity"></i> ESTADO</div>
                <h5 class="mb-3"><?= $apiReady ? 'API operativa' : 'API pendiente de configuración' ?></h5>
                <div class="d-grid gap-2">
                    <div><strong>API habilitada:</strong> <?= $apiEnabled ? 'Sí' : 'No' ?></div>
                    <div><strong>Autenticación:</strong> Usuario + Bearer temporal</div>
                    <div><strong>Almacén de tokens:</strong> <?= $apiStorageReady ? 'Listo' : 'Pendiente' ?></div>
                    <div><strong>Duración del token:</strong> <?=e((string)$ttlHours)?> h</div>
                    <div><strong>Formato:</strong> JSON · Español</div>
                    <div><strong>Actualización:</strong> En cada consulta</div>
                    <div><strong>Alcance:</strong> Todos los registros publicados</div>
                </div>
                <?php if(!$apiReady): ?>
                    <div class="alert alert-warning mt-3 mb-0">
                        <?php if(!$apiEnabled): ?>
                            API deshabilitada. Revise la configuración.
                        <?php elseif(!$apiStorageReady): ?>
                            <?=e((string)($apiStorageIssue ?: 'Almacén de tokens no disponible.'))?>
                        <?php else: ?>
                            <?=e((string)$apiDataIssue)?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card h-100">
            <div class="card-body">
                <div class="page-eyebrow mb-2"><i class="bi bi-link-45deg"></i> ENDPOINT PRINCIPAL</div>
                <h5 class="mb-2">Extracción consolidada</h5>
                <div class="p-3 rounded border bg-light-subtle text-break">
                    <code>GET <?=e($apiBase)?>/todo</code>
                </div>
                <div class="row g-2 mt-2">
                    <div class="col-4"><div class="border rounded p-2 h-100"><small class="text-muted">Conjuntos</small><div class="fs-5 fw-semibold"><?=count($datasets)?></div></div></div>
                    <div class="col-4"><div class="border rounded p-2 h-100"><small class="text-muted">Campos</small><div class="fs-5 fw-semibold"><?=e((string)$totalFields)?></div></div></div>
                    <div class="col-4"><div class="border rounded p-2 h-100"><small class="text-muted">Total de filas API</small><div class="fs-5 fw-semibold"><?=e((string)($totalRows??'—'))?></div></div></div>
                </div>
                <div class="mt-3"><strong>1. Iniciar sesión:</strong> <code class="ms-1 text-break">POST <?=e($apiAuthBase)?>/login</code></div>
                <div class="mt-2"><strong>2. Consumir datos:</strong> <code class="ms-1 text-break">Authorization: Bearer &lt;token_temporal&gt;</code></div>
                <div class="mt-2"><strong>3. Cerrar sesión:</strong> <code class="ms-1 text-break">POST <?=e($apiAuthBase)?>/logout</code></div>
            </div>
        </div>
    </div>
</div>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-4 mb-3">
    <h5 class="mb-0"><i class="bi bi-database-check me-2"></i>Datos disponibles en API v2</h5>
    <span class="small text-muted">Filas por producto · Sin límite de extracción · JSON</span>
</div>
<div class="row g-4">
    <?php foreach($datasets as $key=>$dataset): ?>
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-body d-flex flex-column">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <h5 class="mb-1"><i class="bi <?=e($dataset['icon'])?> me-2"></i><?=e($dataset['title'])?></h5>
                    <span class="badge bg-light text-dark border"><?=count($dataset['fields'])?> campos</span>
                </div>
                <small class="text-muted"><?=e($dataset['types'])?></small>
                <div class="mt-3 mb-2">
                    <span class="fs-3 fw-semibold"><?=e((string)($apiCounts[$key]??'—'))?></span>
                    <span class="small text-muted ms-1">filas disponibles</span>
                </div>
                <div class="rounded border bg-light-subtle p-2 mb-3 text-break">
                    <code>GET <?=e($apiBase.$dataset['path'])?></code>
                </div>
                <div class="d-grid gap-2 mb-3">
                    <?php foreach($dataset['groups'] as $group): ?>
                    <div class="small"><i class="bi bi-check2 me-2 text-success"></i><?=e($group)?></div>
                    <?php endforeach; ?>
                </div>
                <details class="border-top pt-3 mt-auto">
                    <summary class="fw-semibold small">Ver <?=count($dataset['fields'])?> campos de extracción</summary>
                    <div class="d-flex flex-wrap gap-1 mt-2">
                        <?php foreach($dataset['fields'] as $field): ?>
                        <code class="border rounded px-2 py-1 small text-break"><?=e($field)?></code>
                        <?php endforeach; ?>
                    </div>
                </details>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<div class="card mt-4">
    <div class="card-body">
        <h5><i class="bi bi-boxes me-2"></i>Inventario consolidado · Pucchún y Bayer</h5>
        <div class="row g-2 mt-1">
            <div class="col-lg-6"><div class="border rounded p-2 text-break"><small class="d-block text-muted">Inventario completo, por origen</small><code>GET <?=e($apiBase)?>/stock-consolidado</code></div></div>
            <div class="col-lg-6"><div class="border rounded p-2 text-break"><small class="d-block text-muted">Documentos, guías, stock físico e inventario consolidado</small><code>GET <?=e($apiBase)?>/todo?inventario=completo</code></div></div>
        </div>
        <div class="small text-muted mt-2">Cantidades sin reporte: null · Stock físico conserva lotes y vencimientos · Saldos separados por origen.</div>
    </div>
</div>

<div class="row g-4 mt-1">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-body">
                <h5><i class="bi bi-funnel me-2"></i>Filtros opcionales</h5>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-2">
                        <thead><tr><th>Parámetro</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>desde / hasta</code></td><td>Rango de fechas</td></tr>
                            <tr><td><code>sucursal</code></td><td>Código de sucursal</td></tr>
                            <tr><td><code>busqueda</code></td><td>Documento, producto, cliente o almacén</td></tr>
                            <tr><td><code>estado_documento</code></td><td>Facturas: 1 (Vigente), 0 (Anulado)</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="rounded border bg-light-subtle p-2 text-break">
                    <code>?desde=2026-09-01&amp;hasta=2026-09-30&amp;sucursal=PUC-CHI&amp;busqueda=maiz&amp;estado_documento=1</code>
                </div>
                <div class="small text-muted mt-2">Sin filtros: todos los registros publicados.</div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-body">
                <h5><i class="bi bi-braces me-2"></i>Estructura de respuesta</h5>
                <div class="d-grid gap-2 mt-3">
                    <div class="border rounded p-2"><code>metadatos</code><div class="small text-muted">Versión, fecha de consulta y total de registros</div></div>
                    <div class="border rounded p-2"><code>datos</code><div class="small text-muted">Facturas · Guías · Stock</div></div>
                    <div class="small"><strong>Numeración:</strong> identificador registrado o confirmado.</div>
                    <div class="small"><strong>Validación fiscal:</strong> según información registrada.</div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card mt-4">
    <div class="card-body">
        <h5><i class="bi bi-arrow-repeat me-2"></i>Flujo de integración</h5>
        <div class="architecture-flow mt-3">
            <div class="architecture-node"><span><i class="bi bi-pencil-square"></i> ERP PUCCHÚN</span><strong>Registro</strong><small>Documentos, guías y stock</small></div><i>→</i>
            <div class="architecture-node"><span><i class="bi bi-check-circle"></i> PUBLICACIÓN</span><strong>Datos autorizados</strong><small>Validación y publicación</small></div><i>→</i>
            <div class="architecture-node"><span><i class="bi bi-key"></i> API REST v2</span><strong>Consulta Bearer</strong><small>JSON actualizado</small></div><i>→</i>
            <div class="architecture-node"><span><i class="bi bi-database-check"></i> BAYER</span><strong>Extracción automática</strong><small>Frecuencia definida por Bayer</small></div>
        </div>
    </div>
</div>
