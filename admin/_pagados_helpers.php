<?php
/**
 * _pagados_helpers.php — Helpers compartidos por pagados.php y recibos_zip.php
 * Mantiene la definición de tablas/columnas y filtros en un solo lugar.
 */

function pag_mapa(): array
{
    return [
        'afiliado' => [
            'etiq'      => 'Afiliados',
            'tabla'     => 'facturas_pagadas_afiliado',
            'col_fact'  => 'FACTURA',
            'col_fecha' => 'fecha',
            'col_valor' => 'VALOR',
            'col_nit'   => 'NIT_CEDULA',
            'col_nom'   => 'NOMBRE_TRANSPORTADOR',
            'col_placa' => 'PLACA',
            'col_obs'   => 'OBSERVACION_1',
            'cols_buscar' => ['FACTURA', 'NIT_CEDULA', 'NOMBRE_TRANSPORTADOR', 'PLACA', 'DESCON', 'OBSERVACION_1'],
            'columnas'  => [
                ['fecha', 'Fecha', 10],
                ['FACTURA', 'Factura', 12],
                ['NIT_CEDULA', 'NIT/CC', 14],
                ['NOMBRE_TRANSPORTADOR', 'Nombre', 24],
                ['PLACA', 'Placa', 9],
                ['DESCON', 'Concepto', 16],
                ['VALOR', 'Valor', 12],
            ],
            'columnas_exp' => [
                ['fecha', 'Fecha'],
                ['ALMACEN', 'Almacen'],
                ['FACTURA', 'Factura'],
                ['NIT_CEDULA', 'Nit_Cedula'],
                ['NOMBRE_TRANSPORTADOR', 'Nombre_Transportador'],
                ['PLACA', 'Placa'],
                ['FECHA_2', 'Fecha_Pago'],
                ['FECHA_VENC', 'Fecha_Venc'],
                ['ANULADA', 'Anulada'],
                ['VALOR', 'Valor'],
                ['CODCON', 'CodCon'],
                ['DESCON', 'Concepto'],
                ['PERFIL', 'Perfil'],
                ['OBSERVACION_1', 'Observacion_1'],
                ['OBSERVACION_2', 'Observacion_2'],
            ],
            'nombre_exp' => 'SISTEMA CONTROL  Facturas Pagadas Afiliados',
        ],
        'escolar' => [
            'etiq'      => 'Escolar',
            'tabla'     => 'facturas_pagadas',
            'col_fact'  => 'FACTURA/NOTA',
            'col_fecha' => 'FECHA',
            'col_valor' => 'VALOR_FACTURADO',
            'col_nit'   => 'NIT_CLIENTE',
            'col_nom'   => 'NOMBRE_CLIENTE',
            'col_placa' => null,
            'col_obs'   => null,
            'cols_buscar' => ['`FACTURA/NOTA`', 'NIT_CLIENTE', 'NOMBRE_CLIENTE', 'CONTRATO', 'NOMBRE_CONCEPTO', 'NOMBRE_ASESOR'],
            'columnas'  => [
                ['FECHA', 'Fecha', 10],
                ['`FACTURA/NOTA`', 'Factura/Nota', 14],
                ['NIT_CLIENTE', 'NIT', 14],
                ['NOMBRE_CLIENTE', 'Cliente', 22],
                ['NOMBRE_CONCEPTO', 'Concepto', 16],
                ['NOMBRE_ASESOR', 'Asesor', 14],
                ['VALOR_FACTURADO', 'Valor', 12],
            ],
            'columnas_exp' => [
                ['TIPO', 'Tipo Contrato'],
                ['CONTRATO_ASESOR', 'Asesor'],
                ['NOMBRE_ASESOR', 'Nombre Asesor'],
                ['NIT_CLIENTE', 'Nit'],
                ['NOMBRE_CLIENTE', 'Nombre'],
                ['CONTRATO', 'Contrato'],
                ['CONCEPTO', 'Concepto'],
                ['NOMBRE_CONCEPTO', 'Nombre Concepto'],
                ['CENTRO', 'Centro'],
                ['`FACTURA/NOTA`', 'Factura Nota'],
                ['FECHA', 'Fecha'],
                ['VALOR_FACTURADO', 'V.Facturado'],
                ['VALOR_PAGADO', 'V.Pagado'],
                ['UTILIDAD', 'Utilidad'],
            ],
            'nombre_exp' => 'SISTEMA CONTROL  Facturas Pagadas Escolar',
        ],
        'clientes' => [
            'etiq'      => 'Clientes',
            'tabla'     => 'facturas_pagadas_clientes',
            'col_fact'  => 'FACTURA_NOTA',
            'col_fecha' => 'FECHA_2',
            'col_valor' => 'VALOR_FACTURADO',
            'col_nit'   => 'NIT_CLIENTE',
            'col_nom'   => 'NOMBRE_CLIENTE',
            'col_placa' => null,
            'col_obs'   => null,
            'cols_buscar' => ['FACTURA_NOTA', 'NIT_CLIENTE', 'NOMBRE_CLIENTE', 'CONTRATO', 'NOMBRE_CONCEPTO', 'NOMBRE_ASESOR'],
            'columnas'  => [
                ['FECHA_2', 'Fecha', 10],
                ['FACTURA_NOTA', 'Factura/Nota', 14],
                ['NIT_CLIENTE', 'NIT', 14],
                ['NOMBRE_CLIENTE', 'Cliente', 22],
                ['NOMBRE_CONCEPTO', 'Concepto', 16],
                ['NOMBRE_ASESOR', 'Asesor', 14],
                ['VALOR_FACTURADO', 'Valor', 12],
            ],
            'columnas_exp' => [
                ['TIPO', 'Tipo Contrato'],
                ['CONTRATO_ASESOR', 'Asesor'],
                ['NOMBRE_ASESOR', 'Nombre Asesor'],
                ['NIT_CLIENTE', 'Nit'],
                ['NOMBRE_CLIENTE', 'Nombre'],
                ['CONTRATO', 'Contrato'],
                ['CONCEPTO', 'Concepto'],
                ['NOMBRE_CONCEPTO', 'Nombre Concepto'],
                ['CENTRO', 'Centro'],
                ['FACTURA_NOTA', 'Factura Nota'],
                ['FECHA_2', 'Fecha'],
                ['VALOR_FACTURADO', 'V.Facturado'],
                ['VALOR_PAGADO', 'V.Pagado'],
                ['UTILIDAD', 'Utilidad'],
            ],
            'nombre_exp' => 'SISTEMA CONTROL  Facturas Pagadas Clientes',
        ],
    ];
}

function pag_filtros(array $m, string $q, string $desde, string $hasta, string $origen): array
{
    $w = []; $p = [];
    if ($q !== '') {
        $or = [];
        foreach ($m['cols_buscar'] as $i => $c) {
            $ph = ':q' . $i;
            $or[] = "$c LIKE $ph";
            $p[$ph] = '%' . $q . '%';
        }
        $w[] = '(' . implode(' OR ', $or) . ')';
    }
    if ($desde !== '') { $w[] = "`{$m['col_fecha']}` >= :fd"; $p[':fd'] = $desde; }
    if ($hasta !== '') { $w[] = "`{$m['col_fecha']}` <= :fh"; $p[':fh'] = $hasta; }
    if ($origen === 'manual') {
        $w[] = "JSON_EXTRACT(`data`, '$.origen') = '\"soporte_manual\"'";
    } elseif ($origen === 'wompi') {
        $w[] = "(JSON_EXTRACT(`data`, '$.origen') IS NULL
                OR JSON_EXTRACT(`data`, '$.origen') <> '\"soporte_manual\"')";
    }
    return [$w ? ('WHERE ' . implode(' AND ', $w)) : '', $p];
}
