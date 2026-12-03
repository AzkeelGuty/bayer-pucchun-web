# API Bayer v2 en español

La API REST utiliza exclusivamente la versión v2. Nueva entrega: Bearer obtenido en /api/v2/auth/login y GET /api/v2/bayer/todo, /facturas, /guias, /stock. Facturas incluye los tipos comerciales existentes (factura, boleta, notas). La respuesta usa metadatos y datos. Filtros desde, hasta, sucursal, busqueda y estado_documento (1 vigente, 0 anulado); también acepta nombres v2.

Aplicar database/migrations/019_integracion_bayer_espanol.sql después de 018. Completar Empresas (RUC y razón social reales), Vendedores (DNI, nombres y apellidos), Sucursales (nombre y ubicación), Almacenes (nombre y ubicación opcional). No se rellenan datos desconocidos con datos ficticios.

Facturas: 24 campos. Estado comercial numérico 1/0; precio_unitario es el valor registrado e importe_linea es cantidad por precio_unitario, sin agregar IGV adicional. Origen de despacho explícito o ubicación de sucursal; nunca ubicación del cliente.

Guías: 21 campos. Tipo de documento cliente DNI/RUC cuando corresponda. Origen de despacho separado del destino. EMISION_EXTERNA_DECLARADA expresa un registro del administrador, no un CDR validado. Número de documento de origen confirmado o identificador registrado en el ERP. Si no existe origen, nulo. Sin referencia fiscal confirmada, estado_sunat es nulo.

Stock: 11 campos. Sin columnas de sucursal, unidad o significado redundantes de cantidad. Almacén con su nombre real y ubicación propia registrada; no se presupone que se encuentre en la ubicación de la sucursal. Lote y vencimiento opcionales.

Se entregan todas las líneas PUBLICADAS. Si no hay referencia confirmada, se conserva el identificador original del ERP (incluidos INT-* históricos); no acredita emisión fiscal. Facturas aceptadas en PRODUCCION toman serie y correlativo de la emisión; comprobantes y GRE emitidos fuera del ERP se registran en el detalle (ADMIN, publicado) con confirmación expresa. La extracción comercial no depende de la emisión. No se utilizan números de BETA ni se presentan documentos sin confirmación como emitidos. Los identificadores internos se mantienen para la integridad de la base. Las series se validan por tipo. No se transforma un correlativo interno en fiscal. Emisión automática GRE y boletas aún no implementada: registrar los documentos efectivamente emitidos por otra vía. No se activa SUNAT en producción.

## Captura y pantallas
Aplicar la migración 020 después de la 019. La captura es de solo lectura: al guardar el sistema reserva una serie y correlativo por RUC, tipo y serie. Los listados y detalles muestran el número reservado con estado pendiente hasta que exista emisión real. Los documentos históricos no se renumeran. Para referencias de comprobantes emitidos externamente, el administrador conserva la opción en el detalle. La API v2 conserva el identificador del registro mientras no haya una referencia fiscal confirmada. No añade leyendas de emisión al campo numero_documento.

Series iniciales configurables en el .env privado: SUNAT_SERIE_FACTURA=F001, SUNAT_SERIE_BOLETA=B001, SUNAT_SERIE_GUIA=T001, SUNAT_SERIE_NOTA_CREDITO=FC01, SUNAT_SERIE_NOTA_DEBITO=FD01. Estas últimas son ejemplos de series de notas relacionadas a facturas; la emisión de notas requiere validar su documento de origen. Configurar las series reales antes de usar producción. Los correlativos iniciales se configuran con SUNAT_CORRELATIVO_INICIAL, SUNAT_CORRELATIVO_BOLETA, SUNAT_CORRELATIVO_GUIA, SUNAT_CORRELATIVO_NOTA_CREDITO y SUNAT_CORRELATIVO_NOTA_DEBITO. No iniciar en 1 si la serie ya se utiliza fuera del ERP. El sistema respeta los números existentes conocidos por la base. Si el RUC de la sucursal es ficticio o falta, no se reserva número. La emisión real sigue su flujo y la factura reutiliza su reserva cuando coincide con la configuración de producción. No se habilita la emisión automáticamente.

## Consulta y exportación desde el portal
En Vista Portal Bayer → Datos, la opción Datos API v2 utiliza los mismos criterios y encabezados que el servicio REST. Excel, JSON y TXT utilizan esta estructura; el Excel conserva los encabezados aunque no haya filas. La opción Reporte operativo mantiene las consultas y los formatos anteriores (incluye PDF y guías agrupadas). En el panel API REST / ERP, los contadores corresponden a filas de la v2 y no a todas las cabeceras publicadas.

## Configuración del distribuidor
El valor inicial del RUC es 00000000000. El administrador lo reemplaza en Catálogos maestros → Empresas → Editar, junto con la razón social. La API consulta estos datos automáticamente, sin cambios de código ni SQL. Mientras el RUC sea provisional, ambos campos se devuelven como nulos. No sustituir el RUC de una empresa con documentos emitidos por el de otra empresa.

Autenticación y revocación: POST /api/v2/auth/login y POST /api/v2/auth/logout. Información: GET /api/v2/bayer. El encabezado X-API-Version indica v2 en todas las respuestas.

## Inventario consolidado (consulta complementaria)
`GET /api/v2/bayer/stock-consolidado` devuelve todas las filas del consolidado Pucchún y Bayer sin paginación, con `origen`, `codigo_producto`, `nombre_producto`, `unidad_medida`, `cantidad`, `fecha_stock`, `codigo_almacen`, `nombre_almacen`, `estado_stock`. Las existencias sin reporte son nulas; el período mensual Bayer no se convierte en fecha diaria. No se suman los saldos de ambos orígenes. Los filtros de fecha, sucursal y búsqueda son opcionales. `GET /api/v2/bayer/todo?inventario=completo` agrega `stock_consolidado` a las tres colecciones originales. El contrato estándar de 56 campos, incluyendo stock físico con lotes y vencimientos, no cambia.
