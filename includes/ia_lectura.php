<?php
/**
 * ia_lectura.php — Lectura de comprobantes con Gemini, reutilizable.
 *
 * leer_comprobante_ia(int $id): bool
 *   Lee el archivo del soporte $id, extrae valor/banco/fecha/referencia(s)
 *   y los guarda en la tabla `pagos`. NO cambia el estado ni decide nada:
 *   solo rellena los campos como PROPUESTA para que la persona confirme.
 *
 * Se usa en dos momentos:
 *   - automáticamente al subir el soporte (procesar.php)
 *   - manualmente con el botón "Leer con IA" (admin/leer_ia.php)
 *
 * Devuelve true si pudo leer y guardar; false si la IA no está configurada,
 * el archivo no existe o la API falló (el soporte queda igual, sin romperse).
 */

require_once __DIR__ . '/functions.php';

function leer_comprobante_ia(int $id): bool
{
    $cfg = config('gemini');
    if (empty($cfg['api_key'])) {
        return false;
    }

    $st = db()->prepare('SELECT * FROM pagos WHERE id = :id LIMIT 1');
    $st->execute([':id' => $id]);
    $f = $st->fetch();
    if (!$f) {
        return false;
    }

    $ruta = rtrim(config('app')['ruta_uploads'], '/') . '/' . basename($f['archivo_guardado']);
    if (!is_file($ruta)) {
        return false;
    }

    $prompt = 'Eres un asistente que lee comprobantes de pago bancarios colombianos '
        . '(Bancolombia, Nequi, Daviplata, Davivienda, BBVA, Banco de Bogota, Wompi, transferencias PSE, corresponsales bancarios, etc.). '
        . 'Una factura de AS Transportes suele tener un codigo como E56468, M59020 o similar; '
        . 'NO confundas ese codigo de factura con el numero de autorizacion ni con el CUS. '
        . 'Devuelve EXCLUSIVAMENTE un objeto JSON, sin texto adicional, con estas claves: '
        . '"valor_pago" (numero entero en pesos colombianos; el formato colombiano usa PUNTO para miles y COMA para decimales; '. 'ejemplos: "$193.000" debe devolverse como 193000, "$193.000,00" tambien como 193000 (sin centavos), '. '"$1.450" como 1450, "$19.300.000" como 19300000; NUNCA pegues los digitos del centavo al final del numero; null si no aparece), '
        . '"banco" (nombre de la entidad; null si no aparece), '
        . '"fecha_pago" (formato YYYY-MM-DD; CRITICO: en Colombia las fechas en comprobantes usan formato DD/MM/AAAA o DD-MM-AAAA, p.ej. "11/06/2026" significa 11 de junio de 2026 (NO 6 de noviembre); cuando veas una fecha con barras o guiones, interpreta el primer numero como DIA y el segundo como MES; si el resultado seria una fecha futura (despues de hoy), casi seguro estas interpretando al reves: intercambia dia y mes; null si no aparece), '
        . '"referencia" (la referencia que el PAGADOR escribio para identificar su pago, normalmente en un campo "Referencia" o "Concepto"; '. 'NO debe ser la cuenta destino donde se deposito el dinero (las cuentas de AS Transportes son 10617055390 y 43678324181), '. 'NO debe ser el numero de autorizacion ni CUS; null si no aparece), '
        . 'NO el numero de autorizacion; null si no aparece), '
        . '"autorizacion" (numero de autorizacion o aprobacion; null si no aparece), '
        . '"referencias_posibles" (array con TODOS los codigos/numeros que parezcan referencia, '
        . 'factura, comprobante o autorizacion vistos en el documento, como strings; [] si ninguno).';

    $payload = [
        'contents' => [[
            'parts' => [
                ['inline_data' => [
                    'mime_type' => $f['archivo_mime'] ?: 'image/jpeg',
                    'data'      => base64_encode(file_get_contents($ruta)),
                ]],
                ['text' => $prompt],
            ],
        ]],
        'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0],
    ];

    $modelo = $cfg['modelo'] ?? '';
    if ($modelo === '' || $modelo === 'gemini-2.0-flash') {
        $modelo = 'gemini-2.5-flash-lite';
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
         . rawurlencode($modelo) . ':generateContent?key=' . urlencode($cfg['api_key']);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 40,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || !$resp) {
        db()->prepare('UPDATE pagos SET ocr_estado = "error", ocr_json = :j WHERE id = :id')
            ->execute([':j' => substr((string) $resp, 0, 4000), ':id' => $id]);
        return false;
    }

    $data  = json_decode($resp, true);
    $texto = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    $campos = json_decode($texto, true);

    if (!is_array($campos)) {
        db()->prepare('UPDATE pagos SET ocr_estado = "error", ocr_json = :j WHERE id = :id')
            ->execute([':j' => substr($resp, 0, 4000), ':id' => $id]);
        return false;
    }

    $valor = _ia_normalizar_valor_co($campos['valor_pago'] ?? null);
    $fecha = !empty($campos['fecha_pago']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $campos['fecha_pago'])
           ? $campos['fecha_pago'] : null;
    $refPref = isset($campos['referencia']) && $campos['referencia'] !== null
             ? limpiar((string) $campos['referencia'], 120) : null;

    db()->prepare(
        'UPDATE pagos SET valor_pago = :v, banco = :b, fecha_pago = :fp, referencia = :r,
             ocr_estado = "procesado", ocr_json = :j
         WHERE id = :id'
    )->execute([
        ':v'  => $valor,
        ':b'  => isset($campos['banco']) ? limpiar((string) $campos['banco'], 120) : null,
        ':fp' => $fecha,
        ':r'  => $refPref,
        ':j'  => substr($texto, 0, 4000),
        ':id' => $id,
    ]);

    return true;
}

/**
 * Normaliza un valor monetario colombiano a entero de pesos.
 *
 * Reglas del formato colombiano:
 *  - Punto (.) = separador de miles  ->  "193.000" = 193000
 *  - Coma  (,) = separador decimal   ->  "193.000,00" = 193000 (se descartan los centavos)
 *
 * Casos que maneja:
 *   193000              -> 193000   (entero/float ya limpio)
 *   "193000"            -> 193000
 *   "193.000"           -> 193000   (miles)
 *   "193.000,00"        -> 193000   (miles + decimal coma)
 *   "193000,50"         -> 193000   (decimal coma sin miles)
 *   "193000.00"         -> 193000   (decimal punto al final, formato US)
 *   "$ 193.000"         -> 193000   (con simbolo de moneda)
 *   "19.300.000"        -> 19300000 (millones con puntos)
 *   null, "", "abc"     -> null
 */
function _ia_normalizar_valor_co($v): ?int
{
    if ($v === null || $v === '') { return null; }
    if (is_int($v))   { return $v; }
    if (is_float($v)) { return (int) round($v); }

    $s = trim((string) $v);
    if ($s === '') { return null; }

    // Quitar simbolos de moneda y espacios
    $s = str_replace(['$', ' '], '', $s);
    // Quitar nbsp (no-break space) por si viene del HTML/PDF
    $s = str_replace("\xC2\xA0", '', $s);

    // Si tiene coma -> formato colombiano con decimal: cortar desde la coma
    if (strpos($s, ',') !== false) {
        $s = explode(',', $s)[0];      // descartar parte decimal
        $s = str_replace('.', '', $s); // puntos restantes son miles
    } else {
        // Sin coma: puede ser "193.000" (miles) o "193000.00" (formato US decimal)
        // Heuristica: si hay UN solo punto seguido de exactamente 1 o 2 digitos -> decimal punto, descartar
        if (preg_match('/^-?\d+\.\d{1,2}$/', $s)) {
            $s = explode('.', $s)[0];
        } else {
            // Caso normal: puntos = miles
            $s = str_replace('.', '', $s);
        }
    }

    // Asegurar que solo queden digitos
    $s = preg_replace('/[^\d]/', '', $s);
    if ($s === '' || $s === null) { return null; }

    return (int) $s;
}

