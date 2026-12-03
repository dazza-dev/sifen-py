# SIFEN Paraguay 🇵🇾

Paquete para generar, firmar y enviar documentos electrónicos (Factura, Autofactura, Nota de crédito, Nota de débito y Nota de remisión) y eventos al SIFEN de la DNIT (Paraguay).

## Instalación

Mientras los paquetes no tengan versión publicada, se instalan desde GitHub (`dev-main`, ya declarados en `repositories`):

```bash
composer require dazza-dev/sifen-py:dev-main
```

## Uso

```php
use DazzaDev\SifenPy\Client;

$client = new Client(true); // true (pruebas), false (producción)

$client->setCertificate([
    'path' => '/ruta/certificado.p12',
    'password' => 'clave',
]);

// En pruebas, si no se configura, se usa el CSC genérico de la Guía de Pruebas (0001)
$client->setCsc(id: '0001', code: 'ABCD0000000000000000000000000000');

// Opcional: guarda XML firmados y respuestas en {ruta}/{ruc}/{AAAA-MM}/{cdc}.xml
$client->setFilePath(__DIR__.'/documentos');

$client->setDocumentType('invoice'); // invoice, self-invoice, credit-note, debit-note, delivery-note
$client->setDocumentData($documentData);

// Síncrono
$document = $client->sendDocument();
$document->cdc;
$document->qrUrl;
$document->response->isApproved();
$document->response->messages;

// Sin enviar (contingencia o lote armado a mano)
$document = $client->generateDocument();

// Lote: hasta 50 documentos del mismo tipo
$batch = $client->sendBatch('invoice', [$data1, $data2]);
$result = $client->searchBatch($batch->response->batchNumber);

// Consultas
$client->search($cdc);
$client->searchRuc('80069563');

// Eventos: cancellation, disablement, nomination, transport-update,
// receipt-notification, conformity, disconformity, unawareness
$event = $client->sendEvent('cancellation', [
    'id' => 1,
    'cdc' => $cdc,
    'reason' => 'Error en el precio',
]);
```

Cada método de envío acepta un último parámetro opcional `requestId` (`dId`, 1 a 15 dígitos). Si no se pasa, se usa la hora actual en milisegundos.

El `id` de cada evento (1 a 10 dígitos) lo asigna quien llama y debe ser único por emisor.

## Catálogos

```php
use DazzaDev\SifenPy\Listing;

Listing::catalogs();            // ['afectaciones-iva', 'ciudades', 'monedas', ...]
Listing::get('tipos-documento'); // [['code' => 1, 'name' => 'Factura electrónica'], ...]
```

## Matriz de pruebas

Ejecuta en `sifen-test` la matriz mínima de la Guía de Pruebas con datos reales del contribuyente:

```php
use DazzaDev\SifenPy\TestMatrix;

$rows = (new TestMatrix($client))->run([
    'invoice' => $invoiceData,
    'credit-note' => $creditNoteData,
    'debit-note' => $debitNoteData,
    'self-invoice' => $selfInvoiceData,
    'delivery-note' => $deliveryNoteData,
]);

file_put_contents('reporte.csv', TestMatrix::toCsv($rows));
```

Por cada tipo: 5 envíos síncronos válidos y 5 con errores (timbrado, establecimiento, vigencia, fecha futura y CDC duplicado), un lote válido y uno con errores, 3 consultas por CDC. Después: 5 cancelaciones, inutilizaciones (2 FE, 1 NCE, 1 NDE, 1 AFE) y consulta de los lotes. Las notas referencian una factura aprobada en la misma corrida. Con `setFilePath()` cada XML y respuesta queda guardado como evidencia.

Los eventos como receptor, el KuDE y la consulta por QR quedan marcados como manuales.

## Flujo de `sendDocument()`

1. `sifen-xml-generator` arma el XML y lo valida contra el XSD.
2. `sifen-signer` lo firma con el certificado.
3. Se calcula la URL del QR con el `DigestValue` y el CSC, y se agrega `gCamFuFD/dCarQR` al final de `rDE`.
4. Se valida el XML firmado contra `siRecepDE_v150.xsd` y se guarda.
5. `sifen-sender` lo envía por TLS mutuo con el mismo certificado y se guarda la respuesta junto al XML.

## Paquetes

- [SIFEN XML Generator](https://github.com/dazza-dev/sifen-xml-generator)
- [SIFEN Signer](https://github.com/dazza-dev/sifen-signer)
- [SIFEN Sender](https://github.com/dazza-dev/sifen-sender)

## Tests

```bash
composer test
composer analyse
```

## Contribuciones

Contribuciones son bienvenidas. Si encuentras algún error o tienes ideas para mejoras, por favor abre un issue o envía un pull request. Asegúrate de seguir las guías de contribución.

## Autor

SIFEN Paraguay fue creado por [DAZZA](https://github.com/dazza-dev).

## Licencia

Este proyecto está licenciado bajo la [Licencia MIT](https://opensource.org/licenses/MIT).
