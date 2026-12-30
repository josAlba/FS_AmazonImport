<?php

namespace FacturaScripts\Plugins\AmazonImport\Lib;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Lib\Accounting\InvoiceToAccounting;
use FacturaScripts\Dinamic\Lib\OperacionIVA;
use FacturaScripts\Dinamic\Model\FacturaCliente;
use FacturaScripts\Dinamic\Model\Cliente;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\Variante;
use FacturaScripts\Dinamic\Model\Impuesto;
use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Dinamic\Lib\BusinessDocumentCode;
use FacturaScripts\Plugins\AmazonImport\Model\AmazonRow;

class AmazonImportService
{
    const REF_SHIPPING = 'TRANSPORTE';
    const REF_GIFTWRAP = 'GIFTWRAP';

    /** Longitud máxima de una referencia en FacturaScripts */
    const MAX_REFERENCE = 30;

    /** @var SalesAccountsChecker */
    protected $accounts;

    /** @var DataBase */
    protected $dataBase;

    /** @var Impuesto[] */
    protected $taxes;

    /** @var int */
    protected $createdCount = 0;

    /** @var int */
    protected $updatedCount = 0;

    /** @var int */
    protected $skippedCount = 0;

    /** @var int */
    protected $failedCount = 0;

    /** @var int facturas que ya existían sin asiento y se han contabilizado */
    protected $accountedCount = 0;

    /** @var int facturas guardadas, pero sin asiento contable */
    protected $unaccountedCount = 0;

    public function __construct()
    {
        $this->accounts = new SalesAccountsChecker();
        $this->dataBase = new DataBase();
    }

    public function import(string $filePath, string $mode)
    {
        $orders = $this->parseReportFile($filePath);
        if (empty($orders)) {
            return;
        }

        $lastDate = $this->getLastInvoiceDate();
        $this->processOrdersList($orders, $mode, $lastDate);
        $this->reportResults();
    }

    protected function parseReportFile(string $filePath): array
    {
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            Tools::log()->error('error-opening-file');
            return [];
        }

        $headers = fgetcsv($handle, 0, "\t", '"', "\\");
        if (false === $headers) {
            fclose($handle);
            Tools::log()->error('invalid-empty-file');
            return [];
        }

        // quitamos la marca BOM y los espacios
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$headers[0]);
        $headers = array_map('trim', $headers);
        $colMap = array_flip($headers);

        $orders = [];
        while (($data = fgetcsv($handle, 0, "\t", '"', "\\")) !== false) {
            $data = array_map([$this, 'cleanValue'], $data);
            if (count($data) < 5) {
                continue;
            }

            $row = new AmazonRow($data, $colMap);
            $orderId = $row->getOrderId();
            if (empty($orderId)) {
                continue;
            }

            if (!isset($orders[$orderId])) {
                $orders[$orderId] = [];
            }
            $orders[$orderId][] = $row;
        }
        fclose($handle);

        return $orders;
    }

    /**
     * Amazon puede entregar el informe en Windows-1252, que la base de datos rechazaría.
     */
    protected function cleanValue(?string $value): string
    {
        $value = (string)$value;
        if (false === mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }

        return trim($value);
    }

    /**
     * Fecha de la última factura de la serie y empresa en las que se va a facturar.
     */
    protected function getLastInvoiceDate(): ?string
    {
        $fc = new FacturaCliente();
        $where = [
            new DataBaseWhere('codserie', $fc->codserie),
            new DataBaseWhere('idempresa', $fc->idempresa)
        ];
        $lastInvoice = $fc->all($where, ['fecha' => 'DESC', 'idfactura' => 'DESC'], 0, 1);
        return $lastInvoice ? $lastInvoice[0]->fecha : null;
    }

    protected function processOrdersList(array $orders, string $mode, ?string $lastDate)
    {
        $this->createdCount = 0;
        $this->updatedCount = 0;
        $this->skippedCount = 0;
        $this->failedCount = 0;
        $this->accountedCount = 0;
        $this->unaccountedCount = 0;

        // Ordenar pedidos por fecha de compra para mantener secuencia temporal
        uasort($orders, function ($a, $b) {
            return strtotime($a[0]->getPurchaseDate()) <=> strtotime($b[0]->getPurchaseDate());
        });

        foreach ($orders as $orderId => $rows) {
            $this->processSingleOrder((string)$orderId, $rows, $mode, $lastDate);
        }
    }

    protected function processSingleOrder(string $orderId, array $rows, string $mode, ?string &$lastDate): bool
    {
        $existing = $this->findExistingInvoice($orderId);
        $isNew = empty($existing);

        if ($mode === 'update' && $isNew) {
            $this->skippedCount++;
            return false;
        }
        if ($mode !== 'update' && !$isNew) {
            return $this->processExistingInvoice($existing[0]);
        }

        // Todo el pedido va en una transacción: si algo falla no queda una factura a medias,
        // que en la siguiente importación se daría por buena
        $invoiceDate = $lastDate;
        $inv = $isNew ? new FacturaCliente() : $existing[0];
        $this->dataBase->beginTransaction();
        $saved = $isNew ?
            $this->createInvoice($inv, $rows, $invoiceDate) :
            $this->updateInvoice($inv, $rows);
        if (false === $saved) {
            $this->rollback();
            $this->failedCount++;
            Tools::log()->error('amazon-order-error', ['%order%' => $orderId]);
            return false;
        }
        $this->dataBase->commit();

        if ($isNew) {
            $lastDate = $invoiceDate;
            $this->createdCount++;
        } else {
            $this->updatedCount++;
        }

        if ($this->isUnaccounted($inv)) {
            $this->unaccountedCount++;
        }
        return true;
    }

    /**
     * El pedido ya está facturado: no se toca la factura, pero si se quedó sin asiento se contabiliza.
     */
    protected function processExistingInvoice(FacturaCliente $inv): bool
    {
        if (empty($inv->total)) {
            Tools::log()->warning('amazon-invoice-without-total', ['%order%' => $inv->codigo]);
        }

        if ($this->isUnaccounted($inv)) {
            $this->dataBase->beginTransaction();
            if ($this->generateAccounting($inv)) {
                $this->dataBase->commit();
                $this->accountedCount++;
                return true;
            }

            $this->rollback();
            $this->unaccountedCount++;
        }

        $this->skippedCount++;
        return false;
    }

    protected function rollback(): void
    {
        $this->dataBase->rollback();

        // las cuentas creadas en la transacción ya no existen
        $this->accounts->reset();
    }

    protected function createInvoice(FacturaCliente $inv, array $rows, ?string &$lastDate): bool
    {
        if (false === $this->initInvoiceHeader($inv, $rows[0], $lastDate)) {
            return false;
        }

        // el asiento se genera al guardar los totales, así que las cuentas deben existir antes
        $this->accounts->check($inv->codejercicio);

        return $inv->save() && $this->addLines($inv, $rows) && $this->finalizeInvoice($inv);
    }

    protected function updateInvoice(FacturaCliente $inv, array $rows): bool
    {
        if (false === $inv->editable) {
            Tools::log()->warning('non-editable-document');
            return false;
        }

        $this->accounts->check($inv->codejercicio);

        $oldEntry = $inv->idasiento;
        $oldNet = $inv->neto;
        $oldTax = $inv->totaliva;
        if (false === $this->clearInvoiceLines($inv)
            || false === $this->addLines($inv, $rows)
            || false === $this->finalizeInvoice($inv)) {
            return false;
        }

        // El núcleo solo rehace el asiento cuando cambia el total. Si cambia el reparto
        // entre base e IVA con el mismo total, tenemos que rehacerlo nosotros.
        $changed = abs($inv->neto - $oldNet) >= 0.005 || abs($inv->totaliva - $oldTax) >= 0.005;
        if ($changed && !empty($oldEntry) && $inv->idasiento == $oldEntry) {
            $entry = $inv->getAccountingEntry();
            $entry->editable = true;
            if ($entry->exists() && false === $entry->delete()) {
                return false;
            }
            $inv->idasiento = null;
            return $this->generateAccounting($inv);
        }

        // sin cambios en el total, una factura que no tenía asiento sigue sin él
        if (empty($oldEntry) && $this->isUnaccounted($inv)) {
            $this->generateAccounting($inv);
        }
        return true;
    }

    protected function addLines(FacturaCliente $inv, array $rows): bool
    {
        foreach ($rows as $row) {
            if (false === $this->createInvoiceLineFromRow($inv, $row)) {
                return false;
            }
        }

        return $this->addExtraShippingCosts($inv, $rows);
    }

    protected function isUnaccounted(FacturaCliente $inv): bool
    {
        return empty($inv->idasiento) && !empty($inv->total);
    }

    protected function generateAccounting(FacturaCliente $inv): bool
    {
        if (false === $this->accounts->check($inv->codejercicio)) {
            return false;
        }

        $generator = new InvoiceToAccounting();
        $generator->generate($inv);
        return !empty($inv->idasiento) && $inv->save();
    }

    protected function findExistingInvoice(string $orderId): array
    {
        $invoice = new FacturaCliente();
        $where = [new DataBaseWhere('codigo', $orderId)];
        return $invoice->all($where);
    }

    protected function initInvoiceHeader(FacturaCliente $inv, AmazonRow $row, ?string &$lastDate): bool
    {
        $orderId = $row->getOrderId();
        $inv->observaciones = "Amazon Order: " . $orderId;

        // Las facturas deben tener fechas correlativas: usamos la del pedido,
        // salvo que ya haya facturas posteriores
        $time = strtotime($row->getPurchaseDate()) ?: time();
        $date = date('d-m-Y', $time);
        if (!empty($lastDate) && strtotime($lastDate) > strtotime($date)) {
            $date = date('d-m-Y', strtotime($lastDate));
        }

        // Fecha y hora van en campos separados. Con la hora dentro de la fecha, el núcleo rechaza
        // las facturas del 31 de diciembre. Además, setDate() asigna el ejercicio (y lo crea si falta).
        if (false === $inv->setDate($date, date('H:i:s', $time))) {
            return false;
        }
        $lastDate = $date;

        $customer = $this->findOrCreateCustomer($row->getBuyerEmail(), $row->getBuyerName(), $row->getBuyerPhone());
        if (null === $customer) {
            return false;
        }

        $inv->codcliente = $customer->codcliente;
        if (false === $inv->updateSubject()) {
            return false;
        }
        $inv->cifnif = $inv->cifnif ?: 'VARIOUS';

        // Generar número secuencial para la factura
        BusinessDocumentCode::setNewNumber($inv);

        // Usar ID de Amazon como código para poder identificar pedidos existentes
        $inv->codigo = $orderId;
        return true;
    }

    protected function clearInvoiceLines(FacturaCliente $inv): bool
    {
        foreach ($inv->getLines() as $line) {
            if (false === $line->delete()) {
                return false;
            }
        }

        return true;
    }

    protected function createInvoiceLineFromRow(FacturaCliente $inv, AmazonRow $row): bool
    {
        $sku = $this->getReference($row->getSku());
        $qty = $row->getQuantity();
        $pvpUnitario = $row->getUnitPriceNet();
        $ivaPercent = $this->getVatPercent($row->getTotalPrice(), $row->getTaxAmount(), $qty);

        $product = $this->getOrCreateProductWithStock($sku, $row->getProductName(), $qty, $pvpUnitario, $ivaPercent);

        $line = $inv->getNewLine();
        $line->actualizastock = 0;
        $line->idproducto = null;
        $line->referencia = $sku ?: $product->referencia;
        $line->descripcion = $row->getProductName() ?: ($product->descripcion ?: $sku);
        $line->cantidad = $qty;
        $line->pvpunitario = $pvpUnitario;
        $line->iva = $ivaPercent;
        $line->codimpuesto = $this->getTaxCodeFromPercentage($ivaPercent);
        return $line->save();
    }

    /**
     * Amazon admite SKU de 40 caracteres y FacturaScripts referencias de 30.
     * Los más largos se acortan añadiendo un hash para que sigan siendo únicos.
     */
    protected function getReference(string $sku): string
    {
        $reference = (string)Tools::noHtml($sku);
        if (mb_strlen($reference) <= self::MAX_REFERENCE) {
            return $reference;
        }

        return mb_substr($reference, 0, self::MAX_REFERENCE - 9) . '-' . substr(md5($sku), 0, 8);
    }

    protected function getOrCreateProductWithStock(string $sku, string $name, float $qty, float $netPrice, float $ivaPercent): Producto
    {
        $product = new Producto();
        if (empty($sku)) {
            return $product;
        }

        $variant = new Variante();
        if ($variant->loadWhereEq('referencia', $sku)) {
            $product->load($variant->idproducto);
            return $product;
        }

        if (!$product->loadWhereEq('referencia', $sku)) {
            $product->referencia = $sku;
            $product->descripcion = $name;
            $product->precio = $netPrice;
            $product->stockfis = $qty;
            $product->codimpuesto = $this->getTaxCodeFromPercentage($ivaPercent);
            $product->save();
        }
        return $product;
    }

    protected function addExtraShippingCosts(FacturaCliente $inv, array $rows): bool
    {
        $shipping = ['price' => 0, 'tax' => 0];
        $gift = ['price' => 0, 'tax' => 0];

        foreach ($rows as $row) {
            $shipping['price'] += $row->getShippingPrice();
            $shipping['tax'] += $row->getShippingTax();
            $gift['price'] += $row->getGiftWrapPrice();
            $gift['tax'] += $row->getGiftWrapTax();
        }

        if ($shipping['price'] > 0 && false === $this->createExtraLine($inv, self::REF_SHIPPING, 'Transporte', $shipping)) {
            return false;
        }

        if ($gift['price'] > 0 && false === $this->createExtraLine($inv, self::REF_GIFTWRAP, 'Envoltorio para regalo', $gift)) {
            return false;
        }

        return true;
    }

    protected function createExtraLine(FacturaCliente $inv, string $ref, string $desc, array $costData): bool
    {
        $price = $costData['price'];
        $tax = $costData['tax'];
        
        // Calcular precio neto
        $net = ($tax > 0) ? $price - $tax : $price / 1.21;
        
        // Calcular porcentaje de IVA
        $ivaPercent = $this->getVatPercent($price, $tax);

        $line = $inv->getNewLine();
        $line->actualizastock = 0;
        $line->referencia = $ref;
        $line->descripcion = $desc;
        $line->cantidad = 1;
        $line->pvpunitario = $net;
        $line->iva = $ivaPercent;
        $line->codimpuesto = $this->getTaxCodeFromPercentage($ivaPercent);
        return $line->save();
    }

    protected function finalizeInvoice(FacturaCliente $inv): bool
    {
        // Recalcular totales usando Calculator
        $lines = $inv->getLines();
        return \FacturaScripts\Core\Lib\Calculator::calculate($inv, $lines, true);
    }

    protected function findOrCreateCustomer(string $email, string $name, string $phone): ?Cliente
    {
        $name = mb_substr($name, 0, 100) ?: 'Cliente de Amazon';
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : '';

        // Sin email no podemos buscar por él: coincidiría con cualquier cliente que no lo tenga.
        // Buscamos solo entre los clientes sin email ni NIF creados por este plugin.
        $where = $email ?
            [new DataBaseWhere('email', $email)] :
            [
                new DataBaseWhere('nombre', Tools::noHtml($name)),
                new DataBaseWhere('email', ''),
                new DataBaseWhere('cifnif', 'VARIOUS')
            ];

        $cliente = new Cliente();
        if ($cliente->loadWhere($where)) {
            return $cliente;
        }

        $cliente = new Cliente();
        $cliente->nombre = $name;
        $cliente->razonsocial = $name; // Required for invoice nombrecliente field
        $cliente->email = $email;
        $cliente->telefono1 = mb_substr($phone, 0, 30);
        $cliente->cifnif = 'VARIOUS';
        return $cliente->save() ? $cliente : null;
    }

    /**
     * @return Impuesto[]
     */
    protected function getTaxes(): array
    {
        if (null === $this->taxes) {
            $this->taxes = (new Impuesto())->all([], ['codimpuesto' => 'ASC'], 0, 0);
        }

        return $this->taxes;
    }

    /**
     * Deduce el tipo de IVA a partir del importe con IVA y la cuota.
     *
     * No basta con dividir: Amazon redondea la cuota a céntimos, y en importes pequeños
     * un 21% puede parecer un 20% o un 22%. Buscamos el tipo real que da esa cuota.
     */
    protected function getVatPercent(float $gross, float $tax, float $quantity = 1): float
    {
        $net = $gross - $tax;
        if ($tax <= 0 || $net <= 0) {
            // Amazon no desglosa el IVA: asumimos 21% incluido
            return 21.0;
        }

        $rates = [21.0, 10.0, 4.0];
        foreach ($this->getTaxes() as $impuesto) {
            if ($impuesto->tipo == Impuesto::TYPE_PERCENTAGE && $impuesto->iva > 0) {
                $rates[] = (float)$impuesto->iva;
            }
        }

        // medio céntimo de redondeo por unidad
        $tolerance = 0.005 * max(1, $quantity) + 0.0001;
        foreach ($rates as $rate) {
            if (abs($gross * $rate / (100 + $rate) - $tax) <= $tolerance) {
                return $rate;
            }
        }

        return round($tax / $net * 100);
    }

    protected function getTaxCodeFromPercentage(float $ivaPercent): string
    {
        // IVA, IGIC e IPSI comparten porcentajes (IPSI10 e IVA10, por ejemplo), así que el
        // porcentaje no basta. Por orden: activo, impuesto por defecto, operación de IVA
        // y, para impuestos sin operación asignada, código que empiece por IVA.
        $defaultCode = Tools::settings('default', 'codimpuesto');
        $bestCode = null;
        $bestScore = -1;
        foreach ($this->getTaxes() as $impuesto) {
            if (abs($impuesto->iva - $ivaPercent) >= 0.001) {
                continue;
            }

            $score = ($impuesto->activo ? 8 : 0)
                + ($impuesto->codimpuesto === $defaultCode ? 4 : 0)
                + ($impuesto->operacion === OperacionIVA::ES_OPERATION_01 ? 2 : 0)
                + (0 === strpos($impuesto->codimpuesto, 'IVA') ? 1 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestCode = $impuesto->codimpuesto;
            }
        }
        if (null !== $bestCode) {
            return $bestCode;
        }

        // Default tax codes based on common IVA percentages
        $defaultTaxes = [
            21.0 => 'IVA21',
            10.0 => 'IVA10',
            4.0 => 'IVA4',
            0.0 => 'IVA0'
        ];
        
        // Find closest match
        $closestCode = 'IVA21'; // Default
        $closestDiff = PHP_FLOAT_MAX;
        
        foreach ($defaultTaxes as $percentage => $code) {
            $diff = abs($percentage - $ivaPercent);
            if ($diff < $closestDiff) {
                $closestDiff = $diff;
                $closestCode = $code;
            }
        }
        
        return $closestCode;
    }

    protected function reportResults()
    {
        if ($this->createdCount > 0) {
            Tools::log()->notice('🚀 ' . $this->createdCount . ' facturas creadas correctamente.');
        }
        if ($this->updatedCount > 0) {
            Tools::log()->notice('🔄 ' . $this->updatedCount . ' facturas actualizadas.');
        }
        if ($this->accountedCount > 0) {
            Tools::log()->notice('📒 ' . $this->accountedCount . ' facturas que ya existían sin asiento se han contabilizado.');
        }
        if ($this->skippedCount > 0) {
            Tools::log()->warning('⏭️ ' . $this->skippedCount . ' facturas omitidas (ya existen o modo no compatible).');
        }
        if ($this->unaccountedCount > 0) {
            Tools::log()->warning('📒 ' . $this->unaccountedCount . ' facturas siguen sin asiento contable. Revisa los avisos anteriores.');
        }
        if ($this->failedCount > 0) {
            Tools::log()->error('❌ ' . $this->failedCount . ' pedidos no se han podido importar. Revisa los avisos anteriores.');
        }

        if (0 === $this->createdCount + $this->updatedCount + $this->accountedCount + $this->skippedCount + $this->failedCount) {
            Tools::log()->warning('🔍 No se han encontrado facturas en el informe.');
        }
    }
}
