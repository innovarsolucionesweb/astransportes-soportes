<?php
/**
 * recibo.php — Recibo de pago unificado (PDF).
 *
 *  Una sola plantilla que detecta el origen del pago y muestra los
 *  datos correspondientes:
 *    - Wompi  → CUS, autorización, tarjeta/PSE, ID Wompi, QR Wompi.
 *    - Manual → banco/referencia del soporte, verificado por, QR manual.
 *
 *  Expone la función `recibo_generar_pdf($tipo, $id, $cfg, $fila): ?string`
 *  para que `recibos_zip.php` pueda generar muchos PDFs en memoria.
 *  Si se llama por URL (?tipo=...&id=...) descarga el PDF directamente.
 *
 *  No modifica el recibo del sistema viejo.
 */
declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

require_once __DIR__ . '/../includes/cartera.php';

/* ============== Datos del emisor ============== */
define('RECIBO_EMPRESA',    'AS Transportes');
define('RECIBO_NIT',        'NIT 811.036.515-9');
define('RECIBO_DIRECCION',  'Av. 33 #76-82, Laureles');
define('RECIBO_TELEFONO',   'Tel. 333 6025586');
define('RECIBO_CIUDAD',     'Medellín');
define('RECIBO_LOGO_WOMPI', '/home/wwwastra/libs/wompi_logo.png');
define('RECIBO_LOGO_AS',    __DIR__ . '/../assets/logo_as.png');
define('RECIBO_TCPDF',      '/home/wwwastra/libs/tcpdf/tcpdf.php');

function recibo_cfg_tipo(string $tipo): ?array
{
    $map = [
        'escolar' => [
            'tabla'   => 'facturas_pagadas',
            'nit'     => 'NIT_CLIENTE', 'nombre' => 'NOMBRE_CLIENTE',
            'factura' => '`FACTURA/NOTA`', 'valor' => ['VALOR_PAGADO', 'VALOR_FACTURADO'],
            'placa'   => null, 'titulo' => 'Factura escolar',
        ],
        'afiliado' => [
            'tabla'   => 'facturas_pagadas_afiliado',
            'nit'     => 'NIT_CEDULA', 'nombre' => 'NOMBRE_TRANSPORTADOR',
            'factura' => 'FACTURA', 'valor' => ['VALOR'],
            'placa'   => 'PLACA', 'titulo' => 'Factura afiliado',
        ],
        'clientes' => [
            'tabla'   => 'facturas_pagadas_clientes',
            'nit'     => 'NIT_CLIENTE', 'nombre' => 'NOMBRE_CLIENTE',
            'factura' => 'FACTURA_NOTA', 'valor' => ['VALOR_PAGADO', 'VALOR_FACTURADO'],
            'placa'   => null, 'titulo' => 'Factura cliente',
        ],
    ];
    return $map[$tipo] ?? null;
}

/**
 * Construye el PDF y devuelve la cadena binaria.
 * Devuelve null si la factura no se puede generar (JSON inválido, etc).
 *
 * @param array|null $fila  fila ya leída de la BD (opcional; si se omite, se lee).
 */
function recibo_generar_pdf(string $tipo, int $id, ?array $cfg = null, ?array $fila = null): ?string
{
    if ($tipo === 'afiliados') { $tipo = 'afiliado'; }
    $cfg = $cfg ?? recibo_cfg_tipo($tipo);
    if (!$cfg || $id <= 0) { return null; }

    if ($fila === null) {
        $pdoCar = cartera_db();
        if (!$pdoCar) { return null; }
        $st = $pdoCar->prepare("SELECT * FROM {$cfg['tabla']} WHERE id = :id LIMIT 1");
        $st->execute([':id' => $id]);
        $fila = $st->fetch();
        if (!$fila) { return null; }
    }

    $factCol = trim($cfg['factura'], '`');
    $payload = is_string($fila['data'] ?? null) ? json_decode($fila['data'], true) : null;
    $esManual = is_array($payload) && (($payload['origen'] ?? '') === 'soporte_manual');

    /* ------- Comunes ------- */
    $valor = null; $fechaPago = ''; $referencia = ''; $estadoTexto = 'APROBADA';
    $nombreCliente = (string) ($fila[trim($cfg['nombre'], '`')] ?? '');
    $nitCliente    = (string) ($fila[trim($cfg['nit'], '`')] ?? '');
    $facturaNum    = (string) ($fila[$factCol] ?? '');
    $placa         = $cfg['placa'] !== null ? (string) ($fila[$cfg['placa']] ?? '') : '';

    /* Wompi */
    $txId = ''; $metodo = ''; $banco = ''; $moneda = 'COP';
    $emailPagador = ''; $telPagador = ''; $cus = ''; $autorizacion = '';
    $ultimos4 = ''; $bancoEmisor = ''; $tipoTarjeta = ''; $cuotas = 0;
    $titularTarjeta = ''; $descripcionPago = '';

    /* Manual */
    $bancoManual = ''; $refManual = ''; $verificadoPor = ''; $soporteId = 0;
    $aplicadoAt = '';

    if ($esManual) {
        $bancoManual   = (string) ($payload['banco']      ?? '');
        $refManual     = (string) ($payload['referencia'] ?? '');
        $fechaPago     = (string) ($payload['fecha_pago'] ?? '');
        $valor         = isset($payload['valor_pago']) && is_numeric($payload['valor_pago'])
                         ? (float) $payload['valor_pago'] : null;
        $verificadoPor = (string) ($payload['verificado_por'] ?? '');
        $soporteId     = (int)    ($payload['soporte_id']     ?? 0);
        $aplicadoAt    = (string) ($payload['aplicado_at']    ?? '');
        $referencia    = $refManual !== '' ? $refManual : $facturaNum;

        if ($soporteId > 0) {
            try {
                $stp = db()->prepare(
                    'SELECT nombre_estudiante, telefono FROM pagos WHERE id = :id LIMIT 1'
                );
                $stp->execute([':id' => $soporteId]);
                if ($sp = $stp->fetch()) {
                    $estu = trim((string) ($sp['nombre_estudiante'] ?? ''));
                    $telPagador   = trim((string) ($sp['telefono'] ?? ''));
                    if ($estu !== '' && $nombreCliente === '') { $nombreCliente = $estu; }
                }
            } catch (Throwable $e) { /* el recibo igual sale */ }
        }
        if ($valor === null) {
            foreach ($cfg['valor'] as $cv) {
                if (!empty($fila[$cv])) { $valor = (float) preg_replace('/[^0-9.]/', '', (string) $fila[$cv]); break; }
            }
        }
        if ($fechaPago === '') {
            foreach (['fecha_creacion', 'fecha', 'FECHA_2', 'FECHA'] as $cf) {
                if (!empty($fila[$cf])) { $fechaPago = (string) $fila[$cf]; break; }
            }
        }
    } else {
        /* Lógica Wompi original */
        $tx = is_array($payload) ? ($payload['data']['transaction'] ?? null) : null;
        if (!is_array($tx) || empty($tx['id'])) { return null; }

        $txId       = (string) ($tx['id'] ?? '');
        $referencia = (string) ($tx['reference'] ?? '');
        $estadoTx   = strtoupper((string) ($tx['status'] ?? ''));
        $metodo     = (string) ($tx['payment_method_type'] ?? 'No definido');
        $extra      = $tx['payment_method']['extra'] ?? [];
        $banco      = (string) ($extra['financial_institution_name'] ?? ($extra['brand'] ?? ''));
        $moneda     = (string) ($tx['currency'] ?? 'COP');

        $clienteTx       = is_array($tx['customer_data'] ?? null) ? $tx['customer_data'] : [];
        $nombrePagadorTx = trim((string) ($clienteTx['full_name'] ?? ($extra['fullName'] ?? '')));
        $emailPagador    = trim((string) ($tx['customer_email'] ?? ($extra['email'] ?? '')));
        $telPagador      = trim((string) ($clienteTx['phone_number'] ?? ($extra['cellphoneNumber'] ?? '')));

        $mapTipoId = ['CedulaDeCiudadania' => 'CC', 'CedulaDeExtranjeria' => 'CE',
                      'TarjetaDeIdentidad' => 'TI', 'Pasaporte' => 'PA', 'NIT' => 'NIT'];
        $tipoIdRaw = (string) ($extra['identificationType'] ?? ($tx['payment_method']['user_legal_id_type'] ?? ''));
        $numIdTx   = (string) ($extra['identificationNumber'] ?? ($tx['payment_method']['user_legal_id'] ?? ''));
        $tipoIdTx  = $mapTipoId[$tipoIdRaw] ?? $tipoIdRaw;

        $cus          = (string) ($extra['traceability_code'] ?? ($extra['trazabilityCode'] ?? ''));
        $autorizacion = (string) ($extra['authorizationID'] ?? ($extra['auth_code'] ?? ($extra['external_identifier'] ?? '')));
        if ($autorizacion === $cus) { $autorizacion = ''; }
        $ultimos4        = (string) ($extra['last_four'] ?? '');
        $bancoEmisor     = trim((string) ($extra['issuer'] ?? ''));
        $mapTipoTarjeta  = ['CREDIT' => 'Crédito', 'DEBIT' => 'Débito'];
        $tipoTarjetaRaw  = strtoupper(trim((string) ($extra['card_type'] ?? '')));
        $tipoTarjeta     = $mapTipoTarjeta[$tipoTarjetaRaw] ?? '';
        $cuotas          = (int) ($tx['payment_method']['installments'] ?? 0);
        $titularTarjeta  = trim((string) ($extra['card_holder'] ?? ''));
        $descripcionPago = (string) ($tx['payment_method']['payment_description'] ?? ($extra['paymentDescription'] ?? ''));

        if (isset($tx['amount_in_cents']) && is_numeric($tx['amount_in_cents'])) {
            $valor = ((float) $tx['amount_in_cents']) / 100;
        } else {
            foreach ($cfg['valor'] as $cv) {
                if (!empty($fila[$cv])) { $valor = (float) preg_replace('/[^0-9.]/', '', (string) $fila[$cv]); break; }
            }
        }
        $fechaPago = (string) ($tx['finalized_at'] ?? $tx['created_at'] ?? '');
        if ($fechaPago !== '' && ($ts = strtotime($fechaPago)) !== false) {
            $dt = new DateTime('@' . $ts);
            $dt->setTimezone(new DateTimeZone('America/Bogota'));
            $fechaPago = $dt->format('d/m/Y h:i a');
        }
        if ($fechaPago === '') {
            foreach (['fecha_creacion', 'fecha', 'FECHA_2'] as $cf) {
                if (!empty($fila[$cf])) { $fechaPago = (string) $fila[$cf]; break; }
            }
        }
        $mapEstados = ['APPROVED' => 'APROBADA', 'DECLINED' => 'RECHAZADA',
                       'VOIDED' => 'ANULADA', 'ERROR' => 'ERROR', 'PENDING' => 'PENDIENTE'];
        $estadoTexto = $mapEstados[$estadoTx] ?? ($estadoTx !== '' ? $estadoTx : 'N/D');

        if ($nombrePagadorTx !== '') { $nombreCliente = $nombrePagadorTx; }
        if ($numIdTx !== '') { $nitCliente = trim($tipoIdTx . ' ' . $numIdTx); }
    }

    /* Formato de fecha YYYY-MM-DD */
    if ($fechaPago !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $fechaPago)) {
        $ts = strtotime($fechaPago);
        if ($ts !== false) { $fechaPago = date('d/m/Y', $ts); }
    }

    /* ------- PDF ------- */
    if (!is_file(RECIBO_TCPDF)) { return null; }
    require_once RECIBO_TCPDF;

    $pdf = new TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('AS Transportes - Panel de cartera');
    $pdf->SetAuthor(RECIBO_EMPRESA);
    $pdf->SetTitle('Recibo de pago ' . ($referencia ?: $facturaNum));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(18, 16, 18);
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->AddPage();

    $y = 16;
    $logoIzq = $esManual
        ? (is_file(RECIBO_LOGO_AS) ? RECIBO_LOGO_AS : '')
        : (is_file(RECIBO_LOGO_WOMPI) ? RECIBO_LOGO_WOMPI : '');
    if ($logoIzq !== '') { $pdf->Image($logoIzq, 18, $y + 2, 36); }

    $pdf->SetY($y);
    $pdf->SetFont('helvetica', 'B', 15);
    $pdf->Cell(0, 7, RECIBO_EMPRESA, 0, 1, 'R');
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(0, 5, RECIBO_NIT, 0, 1, 'R');
    $lineaContacto = trim(implode(' - ', array_filter([RECIBO_DIRECCION, RECIBO_TELEFONO, RECIBO_CIUDAD])));
    if ($lineaContacto !== '') { $pdf->Cell(0, 5, $lineaContacto, 0, 1, 'R'); }

    $pdf->Ln(4);
    $pdf->SetFont('helvetica', 'B', 13);
    $pdf->SetFillColor(40, 53, 110);
    $pdf->SetTextColor(255, 255, 255);
    $titulo = $esManual ? '  RECIBO DE PAGO - SOPORTE MANUAL' : '  RECIBO DE PAGO ELECTRONICO - WOMPI';
    $pdf->Cell(0, 9, $titulo, 0, 1, 'L', true);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Ln(3);

    $prefijo = $esManual ? 'M-' : 'W-';
    $pdf->SetFont('helvetica', '', 10);
    $lineaNum = 'Recibo No: ' . $prefijo . $id;
    if ($referencia !== '' && $referencia !== $facturaNum) {
        $lineaNum .= '  (Ref. ' . $referencia . ')';
    }
    $pdf->Cell(95, 6, $lineaNum, 0, 0, 'L');
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 6, 'Estado: ' . $estadoTexto, 0, 1, 'R');
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 6, 'Fecha del pago: ' . ($fechaPago !== '' ? $fechaPago : 'N/D'), 0, 1, 'L');
    $pdf->Ln(2);

    $fila_recibo = function (TCPDF $pdf, string $titulo, string $valorCelda): void {
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->SetFillColor(243, 244, 248);
        $pdf->Cell(58, 8, '  ' . $titulo, 1, 0, 'L', true);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 8, '  ' . $valorCelda, 1, 1, 'L');
    };

    $fila_recibo($pdf, 'Recibido de',    $nombreCliente !== '' ? $nombreCliente : 'N/D');
    $fila_recibo($pdf, 'Identificacion', $nitCliente    !== '' ? $nitCliente    : 'N/D');
    if ($emailPagador !== '') { $fila_recibo($pdf, 'Email',    $emailPagador); }
    if ($telPagador   !== '') { $fila_recibo($pdf, 'Telefono', $telPagador); }

    $fila_recibo($pdf, 'Concepto', $cfg['titulo'] . ($facturaNum !== '' ? ' No. ' . $facturaNum : ''));
    if (!$esManual && $descripcionPago !== '') {
        $fila_recibo($pdf, 'Descripcion', $descripcionPago);
    }
    if ($placa !== '') { $fila_recibo($pdf, 'Placa', $placa); }

    if ($esManual) {
        $fila_recibo($pdf, 'Metodo de pago', 'Manual (soporte enviado por el cliente)');
        if ($bancoManual !== '') { $fila_recibo($pdf, 'Banco / Entidad',     $bancoManual); }
        if ($refManual   !== '') { $fila_recibo($pdf, 'Referencia del pago', $refManual); }
        if ($soporteId > 0)      { $fila_recibo($pdf, 'Soporte recibido',    'No. ' . $soporteId); }
        if ($verificadoPor !== '') {
            $verLinea = $verificadoPor . ($aplicadoAt !== '' ? '  (' . substr($aplicadoAt, 0, 16) . ')' : '');
            $fila_recibo($pdf, 'Verificado por', $verLinea);
        }
    } else {
        $fila_recibo($pdf, 'Metodo de pago',
            $metodo . ($banco !== '' ? ' - ' . $banco : '') . ($ultimos4 !== '' ? ' **** ' . $ultimos4 : ''));
        if ($bancoEmisor !== '') { $fila_recibo($pdf, 'Banco emisor', $bancoEmisor); }
        if ($tipoTarjeta !== '') {
            $fila_recibo($pdf, 'Tipo de tarjeta',
                $tipoTarjeta . ($cuotas > 0 ? ' - ' . $cuotas . ' cuota(s)' : ''));
        }
        if ($titularTarjeta !== '' && mb_strtolower($titularTarjeta, 'UTF-8') !== mb_strtolower($nombreCliente, 'UTF-8')) {
            $fila_recibo($pdf, 'Titular tarjeta', $titularTarjeta);
        }
        if ($cus          !== '') { $fila_recibo($pdf, 'CUS (PSE)',           $cus); }
        if ($autorizacion !== '') { $fila_recibo($pdf, 'Autorizacion',        $autorizacion); }
        $fila_recibo($pdf, 'Referencia',            $referencia !== '' ? $referencia : 'N/D');
        $fila_recibo($pdf, 'ID Transaccion Wompi',  $txId);
        $fila_recibo($pdf, 'Moneda',                $moneda);
    }

    $valorTexto = $valor !== null ? '$ ' . number_format($valor, 0, ',', '.') : 'N/D';
    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->SetFillColor(243, 244, 248);
    $pdf->Cell(58, 11, '  VALOR PAGADO', 1, 0, 'L', true);
    $pdf->Cell(0, 11, '  ' . $valorTexto, 1, 1, 'L');

    $pdf->Ln(6);
    $yPie = $pdf->GetY();

    $qrData = ($esManual ? 'MANUAL' : 'WOMPI')
        . '|ID:'     . ($esManual ? ($prefijo . $id) : $txId)
        . '|REF:'    . $referencia
        . '|FACT:'   . $facturaNum
        . '|VALOR:'  . ($valor !== null ? (string) round($valor) : '')
        . '|MONEDA:' . $moneda
        . '|ESTADO:' . $estadoTexto
        . '|FECHA:'  . $fechaPago;
    if (method_exists($pdf, 'write2DBarcode')) {
        try {
            $pdf->write2DBarcode($qrData, 'QRCODE,M', 171.5, $yPie, 26, 26, ['border' => 0, 'padding' => 1], 'N');
        } catch (Throwable $e) { /* sin QR si falla */ }
    }

    $pdf->SetY($yPie);
    $pdf->SetFont('helvetica', '', 8.5);
    $pdf->SetTextColor(95, 95, 95);
    $nota = $esManual
        ? ('Pago registrado mediante soporte enviado por el cliente y verificado por cartera. '
           . 'Este documento es un comprobante del pago registrado en el sistema y no reemplaza la factura. '
           . 'El codigo QR contiene los datos del recibo para verificacion rapida. Generado el '
           . date('d/m/Y h:i a') . '.')
        : ('Pago procesado a traves de la pasarela Wompi (Bancolombia). Este documento es un comprobante del pago '
           . 'registrado en el sistema y no reemplaza la factura. El codigo QR contiene los datos de la transaccion '
           . 'para verificacion rapida. Generado el ' . date('d/m/Y h:i a') . '.');
    $pdf->MultiCell(146, 4.5, $nota, 0, 'L');

    /* Output 'S' devuelve el binario como string */
    return $pdf->Output('recibo.pdf', 'S');
}

/* ============== Modo URL: descargar un recibo individual ============== */
if (php_sapi_name() !== 'cli' && basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    // Sesion requerida SOLO cuando se accede por URL (no cuando recibos_zip.php nos incluye)
    require_once __DIR__ . '/auth.php';

    $tipo = (string) ($_GET['tipo'] ?? '');
    if ($tipo === 'afiliados') { $tipo = 'afiliado'; }
    $id   = (int) ($_GET['id'] ?? 0);

    $cfg = recibo_cfg_tipo($tipo);
    if (!$cfg || $id <= 0) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Parámetros no válidos.';
        exit;
    }

    $bin = recibo_generar_pdf($tipo, $id, $cfg);
    if ($bin === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'No fue posible generar el recibo (la factura no existe o no tiene datos válidos).';
        exit;
    }

    /* Nombre del archivo descargable */
    $pdoCar = cartera_db();
    $ref = 'M-' . $id;
    if ($pdoCar) {
        try {
            $factCol = trim($cfg['factura'], '`');
            $st = $pdoCar->prepare("SELECT `$factCol` AS f FROM {$cfg['tabla']} WHERE id = :id LIMIT 1");
            $st->execute([':id' => $id]);
            if ($r = $st->fetch()) { $ref = (string) ($r['f'] ?? $ref); }
        } catch (Throwable $e) { /* nombre por defecto */ }
    }
    $nombreArchivo = preg_replace('/[^A-Za-z0-9\-_]/', '_', $ref) . '.pdf';

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}
