# AmazonImport para FacturaScripts

Plugin que importa los pedidos de Amazon Seller Central en FacturaScripts y genera las facturas de venta, con sus clientes, productos, IVA y asientos contables.

[![Última versión](https://img.shields.io/github/v/release/josAlba/FS_AmazonImport)](https://github.com/josAlba/FS_AmazonImport/releases/latest)
[![Licencia: GPL v3](https://img.shields.io/badge/licencia-GPLv3-blue.svg)](LICENSE)

## Características

- Crea una factura por pedido, con el ID de Amazon como código para no duplicarla al repetir la importación.
- Crea los clientes y productos que no existan.
- Calcula el tipo de IVA a partir de la cuota del informe, e incluye portes y envoltorio para regalo.
- Genera el asiento contable y crea las cuentas y subcuentas de venta que falten en el ejercicio.
- Contabiliza las facturas de Amazon que se quedaron sin asiento en importaciones anteriores.
- Importa cada pedido completo o no lo importa: un error no deja facturas a medias.

## Requisitos

| Componente | Versión |
|---|---|
| FacturaScripts | 2025.81 o superior |
| PHP | 8.0 o superior, con la extensión `mbstring` |

Cada ejercicio debe tener importado su plan contable. Sin él se crean las facturas, pero no los asientos.

## Instalación

1. Descarga `AmazonImport-X.Y.zip` desde la [última versión publicada](https://github.com/josAlba/FS_AmazonImport/releases/latest).
2. En FacturaScripts, entra como administrador en **Administrador → Plugins** y sube el ZIP.
3. Activa **AmazonImport**.

Para actualizar, sube el ZIP de la nueva versión del mismo modo. Haz antes una copia de seguridad de la base de datos.

## Uso

1. Descarga el informe de pedidos de Amazon Seller Central en formato de texto separado por tabuladores (`.txt` o `.tsv`).
2. Abre **Importar → Amazon Import** y selecciona el archivo.
3. Elige el modo de importación y pulsa **Importar pedidos de Amazon**.

| Modo | Pedidos nuevos | Pedidos ya facturados |
|---|---|---|
| Añadir solo pedidos nuevos | Crea la factura | No cambia la factura. Si no tiene asiento, lo genera |
| Actualizar pedidos existentes | Los omite | Rehace las líneas, los totales y, si cambian los importes, el asiento |

Al terminar se muestra cuántas facturas se han creado, actualizado, contabilizado, omitido o han fallado.

## Formato del archivo

La primera fila debe contener los nombres de las columnas. Se admiten las codificaciones UTF-8 y Windows-1252.

| Columna | Contenido |
|---|---|
| `order-id` | ID del pedido |
| `purchase-date` | Fecha de compra |
| `buyer-email` | Email del comprador (puede estar vacío) |
| `buyer-name` | Nombre del comprador |
| `buyer-phone-number` | Teléfono (opcional) |
| `sku` | Referencia del producto |
| `product-name` | Descripción |
| `quantity-purchased` | Unidades |
| `item-price` | Importe total de la línea, IVA incluido |
| `item-tax` | Cuota de IVA de la línea |
| `shipping-price`, `shipping-tax` | Portes e IVA de los portes (opcional) |
| `gift-wrap-price`, `gift-wrap-tax` | Envoltorio e IVA del envoltorio (opcional) |

## Criterios de importación

**Fechas.** La factura lleva la fecha del pedido. Si la serie ya tiene una factura posterior, usa la fecha de esa última factura, aunque sea de otro ejercicio. Importa los pedidos en orden para que cada factura quede en su periodo.

**IVA.** Si el informe trae la cuota, se busca el tipo que la produce y se compensa el redondeo a céntimos. Si la cuota es cero o no viene, se considera que el precio incluye un 21 %.

**Clientes.** Se buscan por email. Si el pedido no lo incluye, se busca por nombre entre los clientes sin email ni NIF creados por el plugin. Los clientes nuevos llevan `VARIOUS` como NIF.

**Productos.** Se buscan por SKU. FacturaScripts admite referencias de 30 caracteres, así que los SKU más largos se acortan y terminan en un código único. Las facturas importadas no descuentan stock.

**Descuentos.** Las columnas de promociones de Amazon no se tienen en cuenta.

## Contabilidad

Antes de generar los asientos, el plugin comprueba estas cuentas especiales en los ejercicios abiertos que tengan plan contable:

| Cuenta especial | Cuenta por defecto | Uso |
|---|---|---|
| `CLIENT` | 430 | Clientes |
| `IVAREP` | 477 | IVA repercutido |
| `VENTAS` | 700 | Ventas de mercaderías |

Si falta alguna, marca como especial la cuenta por defecto, o la crea, y añade su subcuenta cuando hace falta (por ejemplo, `7000000000`). Respeta las cuentas especiales que ya estén configuradas y muestra un aviso con cada cambio.

## Solución de problemas

| Mensaje | Qué hacer |
|---|---|
| Subcuenta de ventas no encontrada / `sales-goods-lines-error` | Instala la versión 1.4 o superior y vuelve a importar el mismo archivo en modo **Añadir**. Se generarán los asientos pendientes |
| El ejercicio todavía no tiene plan contable | Importa el plan contable desde la ficha del ejercicio y repite la importación |
| La factura del pedido tiene total 0 | Importa el archivo en modo **Actualizar** para rehacerla |
| No se ha podido importar el pedido | Consulta el aviso anterior, que indica la causa, y repite la importación. Los pedidos correctos no se duplican |

## Desarrollo

```
Controller/AmazonImport.php      Pantalla de importación
Lib/AmazonImportService.php      Lectura del informe y creación de facturas
Lib/SalesAccountsChecker.php     Comprobación y creación de cuentas contables
Model/AmazonRow.php              Acceso a las columnas del informe
Translation/, View/              Textos y plantilla
```

Para generar el ZIP instalable a partir de una etiqueta:

```bash
git archive --format=zip --prefix=AmazonImport/ -o AmazonImport-1.4.zip v1.4
```

## Soporte

Abre una [incidencia](https://github.com/josAlba/FS_AmazonImport/issues) con la versión de FacturaScripts, la del plugin y los mensajes del registro. No adjuntes informes reales de Amazon, porque contienen datos personales de tus clientes.

## Licencia

Copyright © 2026 JosAlba

Este programa es software libre y se distribuye bajo los términos de la [GNU General Public License, versión 3](LICENSE), sin ninguna garantía.
