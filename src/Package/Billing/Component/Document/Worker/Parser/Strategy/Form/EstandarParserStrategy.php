<?php

declare(strict_types=1);

/**
 * LibreDTE: Library for invoicing in Chile (Core).
 * Copyright (C) 2026 LibreDTE <https://www.libredte.cl>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace libredte\lib\Core\Package\Billing\Component\Document\Worker\Parser\Strategy\Form;

use Derafu\Array\ArrayPath;
use Derafu\Array\ArrayReader;
use Derafu\Array\Exception\ArrayException;
use Derafu\Backbone\Abstract\AbstractStrategy;
use Derafu\Backbone\Attribute\Strategy;
use Derafu\Date\Service\Notation\HtmlDateNotation;
use Derafu\Repository\Contract\RepositoryManagerInterface;
use Derafu\Value\ValueType;
use libredte\lib\Core\Package\Billing\Component\Document\Contract\ParserStrategyInterface;
use libredte\lib\Core\Package\Billing\Component\Document\Contract\TipoDocumentoInterface;
use libredte\lib\Core\Package\Billing\Component\Document\Exception\ParserException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Estrategia "billing.document.parser#strategy:form.estandar".
 *
 * Transforma los datos recibidos a través de un formulario de la vista estándar
 * de emisión de DTE a un arreglo PHP con la estructura oficial del SII.
 */
#[Strategy(name: 'form.estandar', worker: 'parser', component: 'document', package: 'billing')]
class EstandarParserStrategy extends AbstractStrategy implements ParserStrategyInterface
{
    /**
     * Constructor de la estrategia con sus dependencias.
     *
     * @param RepositoryManagerInterface $repositoryManager
     * @param HtmlDateNotation $dateNotation Notación AAAA-MM-DD de las fechas.
     */
    public function __construct(
        private RepositoryManagerInterface $repositoryManager,
        private HtmlDateNotation $dateNotation
    ) {
    }

    /**
     * Realiza la transformación de los datos del documento.
     *
     * @param string|array<string, mixed> $data Datos de entrada del formulario.
     * @return array<string, mixed> Arreglo transformado a la estructura oficial del
     * SII.
     */
    public function parse(string|array $data): array
    {
        // Decodificar datos si vienen en formato YAML.
        $data = $this->decodeData($data);

        // Validar datos mínimos requeridos.
        $this->validateMinimalData($data);

        // Validar el formato de las fechas.
        $this->validateDates($data);

        // Inicializar los datos del DTE.
        $dte = [];
        $this->setInitialDTE($data, $dte);

        // Procesar los datos adicionales del DTE.
        $this->processDTEData($data, $dte);

        // Retornar el DTE procesado.
        return ArrayReader::fromArray($dte, 'DTE')->toMap();
    }

    /**
     * Decodifica el formulario YAML y valida que sus campos tengan claves de texto.
     *
     * Los arreglos de entrada también se validan como mapas. Un documento YAML
     * vacío representa un mapa vacío; los campos internos pueden contener listas.
     *
     * @param string|array<string, mixed> $data Datos del formulario en YAML o como mapa.
     * @return array<string, mixed> Campos del formulario con sus valores originales.
     * @throws ParserException Si el YAML no es válido o los datos no son un mapa
     * con claves de texto.
     */
    private function decodeData(string|array $data): array
    {
        if (is_string($data)) {
            try {
                $data = Yaml::parse($data) ?? [];
            } catch (ParseException $e) {
                throw new ParserException([
                    'The provided YAML is invalid: {detail}',
                    'detail' => $e,
                ]);
            }
        }

        try {
            return ArrayReader::fromValue($data, 'form')->toMap();
        } catch (ArrayException $e) {
            throw new ParserException([
                'The form input data must be a mapping with string keys: {detail}',
                'detail' => $e,
            ], previous: $e);
        }
    }

    /**
     * Procesa los datos de un DTE y los agrega a la estructura proporcionada.
     *
     * Este método realiza diversas operaciones sobre los datos del DTE, como la
     * adición de pagos programados, datos de traslado, detalles y referencias.
     *
     * @param array<string, mixed> $data Datos del DTE a procesar.
     * @param array<array-key, mixed> &$dte Referencia al arreglo del DTE donde se agregarán los
     * datos.
     *
     * @return void
     */
    private function processDTEData(array $data, array &$dte): void
    {
        // Agregar pagos programados.
        $this->addScheduledPayment($data, $dte);

        // Agregar datos de traslado.
        $this->addTransferData($data, $dte);

        // Agregar indicador de servicio.
        $this->addServiceIndicator($data, $dte);

        // Agregar datos de exportación.
        $this->addExportData($data, $dte);

        // Agregar detalles y obtener valores afectos y exentos.
        [$n_itemAfecto, $n_itemExento] = $this->addDetails($data, $dte);

        // Procesar impuestos adicionales.
        $this->addAdditionalTaxes($data, $dte);

        // Procesar empresa constructora.
        $this->addConstructionCompany($data, $dte);

        // Agregar descuentos globales con valores afectos y exentos.
        $this->addGlobalDiscounts($data, $dte, $n_itemAfecto, $n_itemExento);

        // Agregar referencias.
        $this->addReferences($data, $dte);
    }

    /**
     * Valida que las fechas indicadas en el formulario estén escritas como
     * AAAA-MM-DD.
     *
     * Una fecha vacía es una fecha que no se indicó. Las fechas se comparan
     * como texto (por ejemplo la de vencimiento con la de emisión), por eso el
     * formato no puede ser otro.
     *
     * @param array<string, mixed> $data Datos del formulario.
     * @throws ParserException Si una fecha indicada no es válida.
     */
    private function validateDates(array $data): void
    {
        foreach (['FchEmis', 'FchVenc', 'PeriodoDesde', 'PeriodoHasta', 'FchSalida', 'FchLlegada'] as $field) {
            $this->assertDate($data[$field] ?? null, $field);
        }

        // Fechas que se indican como lista, una por pago o por referencia.
        foreach (['FchPago', 'FchRef'] as $field) {
            $values = $data[$field] ?? null;
            if (!is_array($values)) {
                continue;
            }
            foreach ($values as $i => $value) {
                $this->assertDate($value, $field . '.' . $i);
            }
        }
    }

    /**
     * Verifica una fecha del formulario.
     *
     * @param mixed $value Valor indicado.
     * @param string $field Nombre del campo, para el mensaje de error.
     * @throws ParserException Si la fecha no es válida.
     */
    private function assertDate(mixed $value, string $field): void
    {
        $date = is_string($value) ? trim($value) : $value;
        if ($date === null || $date === '') {
            return;
        }

        if (!is_string($date) || !$this->dateNotation->isValid($date)) {
            throw new ParserException([
                'The date {date} of the field {field} must be in YYYY-MM-DD format.',
                'date' => is_scalar($date) ? (string) $date : get_debug_type($date),
                'field' => $field,
            ]);
        }
    }

    /**
     * Valida los datos mínimos requeridos para procesar el documento.
     *
     * Este método verifica que se proporcionen los datos mínimos necesarios
     * para generar el documento. Si falta algún dato obligatorio, lanza una
     * excepción.
     *
     * Reglas de validación:
     *
     *   - Si los datos están vacíos, no se permite acceso directo.
     *   - El tipo de documento (`TpoDoc`) es obligatorio.
     *   - Los campos mínimos varían según el tipo de documento.
     *
     * @param array<string, mixed> $data Datos del formulario enviados para procesar el
     * documento.
     * @throws ParserException Si falta algún dato obligatorio o el acceso es
     * directo.
     */
    private function validateMinimalData(array $data): void
    {
        // Si no se proporcionan datos, lanza una excepción indicando.
        if (empty($data)) {
            throw new ParserException(
                'Direct access to the preview is not allowed.'
            );
        }

        // Verificar que se haya indicado el tipo de documento.
        if (empty($data['TpoDoc'])) {
            throw new ParserException(
                'Must indicate the document type to issue.'
            );
        }

        // Definir los campos mínimos requeridos.
        $minimal_data = [
            'FchEmis',
            'GiroEmis',
            'Acteco',
            // 'DirOrigen', // Nota: Se de debe pasar en los datos.
            // 'CmnaOrigen', // Nota: Se de debe pasar en los datos.
            'RUTRecep',
            'RznSocRecep',
            'DirRecep',
            'NmbItem',
        ];

        // Para ciertos tipos de documento, se requieren campos adicionales.
        if (!in_array($data['TpoDoc'], [56, 61, 110, 111, 112])) {
            $minimal_data[] = 'GiroRecep';
            $minimal_data[] = 'CmnaRecep';
        }

        // Validar que todos los campos mínimos estén presentes.
        foreach ($minimal_data as $attr) {
            if (empty($data[$attr])) {
                throw new ParserException([
                    'Must indicate the field {field}.',
                    'field' => $attr,
                ]);
            }
        }
    }

    /**
     * Crea la estructura inicial del DTE.
     *
     * Este método genera un arreglo con la estructura inicial del DTE,
     * incluyendo información del encabezado, emisor, receptor y otros datos
     * generales que se requieren para procesar el documento.
     *
     * Estructura del DTE:
     * - Encabezado:
     *   - IdDoc: Información del documento, como tipo y folio.
     *   - Emisor: Detalles del emisor, como RUT y dirección.
     *   - Receptor: Detalles del receptor, como RUT y razón social.
     *   - RUTSolicita: Información del solicitante, si aplica.
     *
     * @param array<string, mixed> $data Datos de entrada para generar la estructura del DTE.
     * @param array<array-key, mixed> &$dte Referencia donde se almacenará la estructura generada.
     *
     * @return void
     */
    private function setInitialDTE(array $data, array &$dte): void
    {
        $input = ArrayReader::fromArray($data, 'form');

        // Crear la estructura base del DTE.
        $dte = [
            'Encabezado' => [
                'IdDoc' => [
                    'TipoDTE' => $data['TpoDoc'],
                    'Folio' => array_key_exists('Folio', $data)
                        ? $data['Folio']
                        : null
                    ,
                    'FchEmis' => $data['FchEmis'],
                    'TpoTranCompra' => !empty($data['TpoTranCompra'])
                        ? $data['TpoTranCompra']
                        : null
                    ,
                    'TpoTranVenta' => !empty($data['TpoTranVenta'])
                        ? $data['TpoTranVenta']
                        : null
                    ,
                    'FmaPago' => !empty($data['FmaPago'])
                        ? $data['FmaPago']
                        : null
                    ,
                    'FchCancel' => (
                        !empty($data['FchVenc'])
                        && $data['FchVenc'] < $data['FchEmis']
                    )
                        ? $data['FchVenc']
                        : null
                    ,
                    'PeriodoDesde' => !empty($data['PeriodoDesde'])
                        ? $data['PeriodoDesde']
                        : null
                    ,
                    'PeriodoHasta' => !empty($data['PeriodoHasta'])
                        ? $data['PeriodoHasta']
                        : null
                    ,
                    'MedioPago' => !empty($data['MedioPago'])
                        ? $data['MedioPago']
                        : null
                    ,
                    'TpoCtaPago' => !empty($data['TpoCtaPago'])
                        ? $data['TpoCtaPago']
                        : null
                    ,
                    'NumCtaPago' => !empty($data['NumCtaPago'])
                        ? $data['NumCtaPago']
                        : null
                    ,
                    'BcoPago' => !empty($data['BcoPago'])
                        ? $data['BcoPago']
                        : null
                    ,
                    'TermPagoGlosa' => !empty($data['TermPagoGlosa'])
                        ? $data['TermPagoGlosa']
                        : null
                    ,
                    'FchVenc' => (
                        !empty($data['FchVenc'])
                        && $data['FchVenc'] > $data['FchEmis']
                    )
                        ? $data['FchVenc']
                        : null
                    ,
                ],
                'Emisor' => [
                    'RUTEmisor' => !empty($data['RUTEmisor'])
                        ? $data['RUTEmisor']
                        : null
                    ,
                    'RznSoc' => (
                        $data['RznSoc']
                        ?? $data['RznSocEmisor']
                        ?? null
                    ) ?: null,
                    'GiroEmis' => $data['GiroEmis'],
                    'Telefono' => !empty($data['TelefonoEmisor'])
                        ? $data['TelefonoEmisor']
                        : null
                    ,
                    'CorreoEmisor' => !empty($data['CorreoEmisor'])
                        ? $data['CorreoEmisor']
                        : null
                    ,
                    'Acteco' => $input->requireAsInt('Acteco'),
                    'CdgSIISucur' => !empty($data['CdgSIISucur'])
                        ? $data['CdgSIISucur']
                        : null
                    ,
                    'DirOrigen' => !empty($data['DirOrigen'])
                        ? $data['DirOrigen']
                        : null
                    ,
                    'CmnaOrigen' => !empty($data['CmnaOrigen'])
                        ? $data['CmnaOrigen']
                        : null
                    ,
                    'CdgVendedor' => !empty($data['CdgVendedor'])
                        ? $data['CdgVendedor']
                        : null
                    ,
                ],
                'Receptor' => [
                    'RUTRecep' => !empty($data['RUTRecep'])
                        ? $data['RUTRecep']
                        : null
                    ,
                    'CdgIntRecep' => !empty($data['CdgIntRecep'])
                        ? $data['CdgIntRecep']
                        : null
                    ,
                    'RznSocRecep' => !empty($data['RznSocRecep'])
                        ? $data['RznSocRecep']
                        : null
                    ,
                    'GiroRecep' => !empty($data['GiroRecep'])
                        ? $data['GiroRecep']
                        : null
                    ,
                    'Contacto' => !empty($data['Contacto'])
                        ? $data['Contacto']
                        : null
                    ,
                    'CorreoRecep' => !empty($data['CorreoRecep'])
                        ? $data['CorreoRecep']
                        : null
                    ,
                    'DirRecep' => !empty($data['DirRecep'])
                        ? $data['DirRecep']
                        : null
                    ,
                    'CmnaRecep' => !empty($data['CmnaRecep'])
                        ? $data['CmnaRecep']
                        : null
                    ,
                    'CiudadRecep' => !empty($data['CiudadRecep'])
                        ? $data['CiudadRecep']
                        : null
                    ,
                ],
                'RUTSolicita' => !empty($data['RUTSolicita'])
                    ? str_replace('.', '', $input->requireAsString('RUTSolicita'))
                    : null
                ,
            ],
        ];
    }

    /**
     * Agrega información de pagos programados al DTE.
     *
     * Este método verifica si la forma de pago es una venta a crédito
     * (`FmaPago == 2`) y, si no es una boleta, añade información de los
     * pagos programados al DTE.
     *
     * Comportamiento:
     *
     *   - Si no hay pagos definidos, usa la fecha de vencimiento (`FchVenc`) y
     *     añade una glosa indicando que la fecha de pago es igual al
     *     vencimiento.
     *   - Si hay pagos definidos, procesa las fechas, montos y glosas de los
     *     pagos.
     *
     * @param array<string, mixed> $data Datos de entrada que incluyen información de pagos.
     * @param array<array-key, mixed> &$dte Arreglo del DTE en el cual se agregarán los pagos.
     *
     * @return void
     */
    private function addScheduledPayment(array $data, array &$dte): void
    {
        $input = ArrayReader::fromArray($data, 'form');
        $tipoDte = ArrayReader::fromArray($dte)->requireAsInt('Encabezado.IdDoc.TipoDTE');

        // Agregar pagos programados si es venta a crédito y no es boleta.
        if (
            !empty($data['FmaPago'])
            && $data['FmaPago'] == 2
            && !in_array($tipoDte, [39, 41])
        ) {
            // Si no hay pagos explícitos se copia la fecha de vencimiento y el
            // monto total se determinará en el proceso de normalización
            if (empty($data['FchPago'])) {
                if (!empty($data['FchVenc']) && $data['FchVenc'] > $data['FchEmis']) {
                    $dte = ArrayPath::set($dte, ['Encabezado', 'IdDoc', 'MntPagos'], [
                        'FchPago' => $data['FchVenc'],
                        'GlosaPagos' => 'Fecha de pago igual al vencimiento',
                    ]);
                }
            }
            // Si hay montos a pagar programados explícitamente.
            else {
                $fchPago = $input->requireArray('FchPago');
                $pagos = [];
                $n_pagos = count($fchPago);
                for ($i = 0; $i < $n_pagos; $i++) {
                    $montoPago = $input->get('MntPago.' . $i, ValueType::mixed());
                    $glosaPagos = $input->get('GlosaPagos.' . $i, ValueType::mixed());
                    $pagos[] = [
                        'FchPago' => $fchPago[$i] ?? null,
                        'MntPago' => !empty($montoPago)
                            ? (int) round(ValueType::toFloat()->parse($montoPago, 'MntPago', 'form'))
                            : null,
                        'GlosaPagos' => !empty($glosaPagos)
                            ? $glosaPagos
                            : null,
                    ];
                }
                $dte = ArrayPath::set($dte, ['Encabezado', 'IdDoc', 'MntPagos'], $pagos);
            }
        }
    }

    /**
     * Agrega datos de traslado al DTE.
     *
     * Verifica si el documento es una guía de despacho (`TipoDTE == 52`).
     * Si es así, añade detalles de traslado, como patente, transportista,
     * chofer y destino.
     *
     * Comportamiento:
     *
     *   - Si se especifica `IndTraslado`, este se agrega al DTE.
     *   - Si hay información de transporte (patente, transportista, chofer o
     *     destino), esta se incluye en la sección de transporte del DTE.
     *
     * @param array<string, mixed> $data Datos de entrada que incluyen información de traslado.
     * @param array<array-key, mixed> &$dte Arreglo del DTE al cual se agregará la información.
     *
     * @return void
     */
    private function addTransferData(array $data, array &$dte): void
    {
        $input = ArrayReader::fromArray($data, 'form');
        $tipoDte = ArrayReader::fromArray($dte)->requireAsInt('Encabezado.IdDoc.TipoDTE');

        // Si no es guía de despacho no se agregan los datos de transporte.
        if ($tipoDte != 52) {
            return;
        }

        // Si no hay información relevante de transporte se retorna.
        $dte = ArrayPath::set(
            $dte,
            ['Encabezado', 'IdDoc', 'IndTraslado'],
            $data['IndTraslado'] ?? null
        );
        if (!(
            !empty($data['Patente'])
            || !empty($data['RUTTrans'])
            || (!empty($data['RUTChofer']) && !empty($data['NombreChofer']))
            || !empty($data['DirDest'])
            || !empty($data['CmnaDest'])
        )) {
            return;
        }

        // Añadir la información de transporte.
        $dte = ArrayPath::set($dte, ['Encabezado', 'Transporte'], [
            'Patente' => !empty($data['Patente'])
                ? $data['Patente']
                : null,
            'PatenteCarro' => !empty($data['PatenteCarro'])
                ? $data['PatenteCarro']
                : null,
            'RUTTrans' => !empty($data['RUTTrans'])
                ? str_replace('.', '', $input->requireAsString('RUTTrans'))
                : null,
            'Chofer' => (
                !empty($data['RUTChofer']) && !empty($data['NombreChofer'])
            ) ? [
                    'RUTChofer' => str_replace(
                        '.',
                        '',
                        $input->requireAsString('RUTChofer')
                    ),
                    'NombreChofer' => $data['NombreChofer'],
                ]
                : null,
            'DirDest' => !empty($data['DirDest'])
                ? $data['DirDest']
                : null,
            'CmnaDest' => !empty($data['CmnaDest'])
                ? $data['CmnaDest']
                : null,
            'FchSalida' => !empty($data['FchSalida'])
                ? $data['FchSalida']
                : null,
            // Si la hora viene como HH:MM se completa con los segundos.
            'HraSalida' => !empty($data['HraSalida'])
                ? preg_replace(
                    '/^(\d{2}:\d{2})$/',
                    '$1:00',
                    $input->requireAsString('HraSalida')
                )
                : null,
            'FchLlegada' => !empty($data['FchLlegada'])
                ? $data['FchLlegada']
                : null,
        ]);
    }

    /**
     * Agrega el indicador de servicio al DTE.
     *
     * Procesa `IndServicio` para determinar si debe incluirse en el DTE,
     * ajustándolo según el tipo de documento (`TipoDTE`) y validando su valor.
     *
     * Comportamiento:
     *
     *   - Si el DTE es una boleta (39 o 41), invierte los valores 1 y 2 de
     *     `IndServicio`.
     *   - Valida el valor de `IndServicio` según el tipo de documento
     *     (`TipoDTE`).
     *   - Asigna el indicador de servicio al DTE solo si el valor es válido.
     *
     * @param array<string, mixed> $data Datos de entrada que incluyen el indicador de
     * servicio.
     * @param array<array-key, mixed> &$dte Arreglo del DTE al cual se agregará el indicador.
     *
     * @return void
     */
    private function addServiceIndicator(array $data, array &$dte): void
    {
        $tipoDte = ArrayReader::fromArray($dte)->requireAsInt('Encabezado.IdDoc.TipoDTE');

        // Si no hay indicador de servicio se retorna.
        if (empty($data['IndServicio'])) {
            return;
        }

        // Cambiar el tipo de indicador en boletas
        // (Valores invertidos respecto a facturas).
        if (in_array($tipoDte, [39, 41])) {
            if ($data['IndServicio'] == 1) {
                $data['IndServicio'] = 2;
            } elseif ($data['IndServicio'] == 2) {
                $data['IndServicio'] = 1;
            }
        }

        // Quitar indicador de servicio si se pasó para un tipo de documento que
        // no corresponde.
        if (in_array($tipoDte, [39, 41])) {
            if (!in_array($data['IndServicio'], [1, 2, 3, 4])) {
                $data['IndServicio'] = null;
            }
        } elseif (
            in_array($tipoDte, [110, 111, 112])
        ) {
            if (!in_array($data['IndServicio'], [1, 3, 4, 5])) {
                $data['IndServicio'] = null;
            }
        } else {
            if (!in_array($data['IndServicio'], [1, 2, 3])) {
                $data['IndServicio'] = null;
            }
        }

        // Asignar el indicador de servicio al DTE si es válido.
        if ($data['IndServicio']) {
            $dte = ArrayPath::set(
                $dte,
                ['Encabezado', 'IdDoc', 'IndServicio'],
                $data['IndServicio']
            );
        }
    }

    /**
     * Agrega información de exportación al DTE.
     *
     * Verifica si el tipo de documento es de exportación (`TipoDTE` 110, 111 o
     * 112).
     *
     * Si corresponde, añade datos como la identificación del receptor
     * extranjero, moneda y tipo de cambio.
     *
     * Comportamiento:
     *
     *   - Añade el número de identificación (`NumId`) y nacionalidad del
     *     receptor.
     *   - Establece el tipo de moneda (`TpoMoneda`) y, si aplica, el tipo de
     *     cambio (`TpoCambio`).
     *
     * @param array<string, mixed> $data Datos que incluyen información de exportación.
     * @param array<array-key, mixed> &$dte Estructura del DTE donde se agregarán los datos.
     *
     * @return void
     */
    private function addExportData(array $data, array &$dte): void
    {
        $input = ArrayReader::fromArray($data, 'form');
        $tipoDte = ArrayReader::fromArray($dte)->requireAsInt('Encabezado.IdDoc.TipoDTE');

        // Si no es documento de exportación se retorna.
        if (!in_array($tipoDte, [110, 111, 112])) {
            return;
        }

        // Agregar datos de exportación.
        if (!empty($data['NumId'])) {
            $dte = ArrayPath::set(
                $dte,
                ['Encabezado', 'Receptor', 'Extranjero', 'NumId'],
                $data['NumId']
            );
        }
        if (!empty($data['Nacionalidad'])) {
            $dte = ArrayPath::set(
                $dte,
                ['Encabezado', 'Receptor', 'Extranjero', 'Nacionalidad'],
                $data['Nacionalidad']
            );
        }
        $dte = ArrayPath::set(
            $dte,
            ['Encabezado', 'Totales', 'TpoMoneda'],
            $data['TpoMoneda'] ?? null
        );
        if (!empty($data['TpoCambio'])) {
            $dte = ArrayPath::set($dte, ['Encabezado', 'OtraMoneda'], [
                'TpoMoneda' => 'PESO CL',
                'TpoCambio' => $input->requireAsFloat('TpoCambio'),
            ]);
        }
    }

    /**
     * Agrega detalles al DTE.
     *
     * Procesa y agrega los detalles del documento, como información de los
     * ítems, precios, impuestos, descuentos, entre otros. Clasifica los ítems
     * en afectos o exentos según sus características.
     *
     * Comportamiento:
     *
     *   - Procesa cada ítem verificando códigos, impuestos y descuentos.
     *   - Si el documento es una boleta (`TipoDTE == 39`), ajusta precios y
     *     descuentos incluyendo el IVA.
     *   - Valida que las boletas no contengan impuestos adicionales.
     *   - Clasifica los ítems como afectos o exentos.
     *
     * @param array<string, mixed> $data Datos que incluyen los detalles de los ítems.
     * @param array<array-key, mixed> &$dte Estructura del DTE donde se agregarán los detalles.
     *
     * @return array{int, int} Arreglo con:
     *   - El número de ítems afectos.
     *   - El número de ítems exentos.
     *
     * @throws ParserException Si se detectan impuestos adicionales en una
     * boleta.
     */
    private function addDetails(array $data, array &$dte): array
    {
        $input = ArrayReader::fromArray($data, 'form');
        $tipoDte = ArrayReader::fromArray($dte)->requireAsInt('Encabezado.IdDoc.TipoDTE');

        // Inicializar contadores y lista de detalles.
        $n_detalles = count($input->requireArray('NmbItem'));
        $detalles = [];
        $n_itemAfecto = 0;
        $n_itemExento = 0;

        // Obtener el IVA.
        $iva_sii = $this->getTax($input->requireAsInt('TpoDoc'));

        // Procesar cada ítem.
        for ($i = 0; $i < $n_detalles; $i++) {
            $detalle = [];

            // Agregar código del ítem.
            $vlrCodigo = $input->get('VlrCodigo.' . $i, ValueType::mixed());
            if (!empty($vlrCodigo)) {
                $tpoCodigo = $input->get('TpoCodigo.' . $i, ValueType::mixed());
                if (!empty($tpoCodigo)) {
                    $TpoCodigo = $tpoCodigo;
                } else {
                    $TpoCodigo = 'INT1';
                }
                $detalle['CdgItem'] = [
                    'TpoCodigo' => $TpoCodigo,
                    'VlrCodigo' => $vlrCodigo,
                ];
            }

            // Agregar otros datos del ítem.
            $item_data_keys = [
                'IndExe',
                'NmbItem',
                'DscItem',
                'QtyItem',
                'UnmdItem',
                'PrcItem',
                'CodImpAdic',
            ];
            $float_keys = ['QtyItem', 'PrcItem'];
            $int_keys = ['IndExe', 'CodImpAdic'];
            foreach ($item_data_keys as $key) {
                $raw = $input->get($key . '.' . $i, ValueType::mixed());
                if ($raw !== null) {
                    $value = trim(ValueType::toString()->parse($raw, $key, 'form'));
                    if (!empty($value)) {
                        if (in_array($key, $float_keys) && is_numeric($value)) {
                            $value = (float) $value;
                        } elseif (in_array($key, $int_keys) && is_numeric($value)) {
                            $value = (int) $value;
                        }
                        $detalle[$key] = $value;
                    }
                }
            }

            // Si es boleta y el ítem no es exento, agregar IVA al precio.
            if (
                $tipoDte == 39
                && (!isset($detalle['IndExe']) || $detalle['IndExe'] == false)
            ) {
                // IVA.
                $iva = round(
                    ValueType::toFloat()->parse($detalle['PrcItem'] ?? 0, 'PrcItem', 'form') * ($iva_sii / 100)
                );

                // Impuesto adicional (no se permiten impuestos adicionales en
                // boletas).
                if (!empty($detalle['CodImpAdic'])) {
                    throw new ParserException(
                        'It is not possible to generate a receipt with additional taxes through LibreDTE. This use case is not supported.',
                    );
                } else {
                    $adicional = 0;
                }

                // Agregar al precio (si el ítem tiene precio).
                if (isset($detalle['PrcItem'])) {
                    $detalle['PrcItem'] = ValueType::toFloat()->parse($detalle['PrcItem'], 'PrcItem', 'form') + $iva + $adicional;
                }
            }

            // Agregar descuentos.
            $valorDR = $input->get('ValorDR.' . $i, ValueType::mixed());
            $tpoValor = $input->get('TpoValor.' . $i, ValueType::mixed());
            if (!empty($valorDR) && !empty($tpoValor)) {
                if ($tpoValor == '%') {
                    $detalle['DescuentoPct'] = round(
                        ValueType::toFloat()->parse($valorDR, 'ValorDR', 'form'),
                        2
                    );
                } else {
                    $detalle['DescuentoMonto'] = (int) round(
                        ValueType::toFloat()->parse($valorDR, 'ValorDR', 'form')
                    );

                    // Si es boleta y el item no es exento se le agrega el IVA
                    // al descuento.
                    if (
                        $tipoDte == 39
                        && (!isset($detalle['IndExe']) || !$detalle['IndExe'])
                    ) {
                        $iva_descuento = round(
                            $detalle['DescuentoMonto'] * ($iva_sii / 100)
                        );
                        $detalle['DescuentoMonto'] += (int) $iva_descuento;
                    }
                }
            }

            // Agregar detalle al listado.
            $detalles[] = $detalle;

            // Contabilizar item afecto o exento.
            if (empty($detalle['IndExe'])) {
                $n_itemAfecto++;
            } elseif ($detalle['IndExe'] == 1) {
                $n_itemExento++;
            }
        }

        $dte = ArrayPath::set($dte, ['Detalle'], $detalles);

        return [$n_itemAfecto, $n_itemExento];
    }

    /**
     * Agrega información de impuestos adicionales al DTE.
     *
     * Identifica impuestos adicionales en los detalles del documento
     * (`Detalle`) y los agrega a los totales (`Totales`) del DTE con su código
     * y tasa.
     *
     * Comportamiento:
     *
     *   - Busca impuestos únicos en los ítems (`CodImpAdic`).
     *   - Obtiene la tasa de cada impuesto de los datos de entrada.
     *   - Si hay impuestos adicionales, los agrega en `ImptoReten`.
     *
     * @param array<string, mixed> $data Datos con tasas de impuestos adicionales.
     * @param array<array-key, mixed> &$dte Estructura del DTE para agregar los impuestos.
     *
     * @return void
     */
    private function addAdditionalTaxes(array $data, array &$dte): void
    {
        $input = ArrayReader::fromArray($data, 'form');

        // Si hay impuestos adicionales se copian los datos a totales para que
        // se calculen los montos.
        $CodImpAdic = [];
        foreach (ArrayReader::fromArray($dte)->getReaders('Detalle') ?? [] as $d) {
            $codigo = $d->getAsInt('CodImpAdic');
            if (!empty($codigo) && !in_array($codigo, $CodImpAdic)) {
                $CodImpAdic[] = $codigo;
            }
        }

        // Crear el arreglo de impuestos retenidos con sus tasas.
        $ImptoReten = [];
        foreach ($CodImpAdic as $codigo) {
            if (!empty($data['impuesto_adicional_tasa_' . $codigo])) {
                $ImptoReten[] = [
                    'TipoImp' => $codigo,
                    'TasaImp' => $input->requireAsFloat(
                        'impuesto_adicional_tasa_' . $codigo
                    ),
                ];
            }
        }

        // Agregar impuestos adicionales a los totales si existen.
        if ($ImptoReten) {
            $dte = ArrayPath::set($dte, ['Encabezado', 'Totales', 'ImptoReten'], $ImptoReten);
        }
    }

    /**
     * Marca el DTE como perteneciente a una empresa constructora.
     *
     * Verifica si el emisor es una empresa constructora. Si se cumplen las
     * condiciones, añade la clave `CredEC` en los totales del DTE, indicando
     * derecho a un crédito del 65%.
     *
     * Condiciones:
     *
     *   - La configuración `constructora` debe estar habilitada en los datos.
     *   - El tipo de documento (`TipoDTE`) debe ser factura, guía o nota.
     *   - El campo `CredEC` debe estar presente en los datos de entrada.
     *
     * @param array<string, mixed> $data Datos que incluyen configuración del emisor.
     * @param array<array-key, mixed> &$dte Estructura del DTE donde se marcará `CredEC`.
     *
     * @return void
     */
    private function addConstructionCompany(array $data, array &$dte): void
    {
        $tipoDte = ArrayReader::fromArray($dte)->requireAsInt('Encabezado.IdDoc.TipoDTE');

        // Si la empresa es constructora se marca para obtener el crédito del
        // 65%.
        $config_extra_constructora = !empty($data['constructora'])
            ? $data['constructora']
            : null
        ;
        if (
            $config_extra_constructora
            && in_array($tipoDte, [33, 52, 56, 61])
            && !empty($data['CredEC'])
        ) {
            $dte = ArrayPath::set($dte, ['Encabezado', 'Totales', 'CredEC'], true);
        }
    }

    /**
     * Agrega descuentos globales al DTE.
     *
     * Procesa los descuentos globales definidos en los datos de entrada y
     * los aplica a ítems afectos, exentos o ambos.
     *
     * En boletas (`TipoDTE == 39`), ajusta valores en moneda para incluir el
     * IVA.
     *
     * Comportamiento:
     *
     *   - Valida el tipo (`TpoValor_global`) y el monto (`ValorDR_global`) del
     *     descuento.
     *   - Aplica descuentos globales a ítems afectos, exentos o ambos.
     *
     * @param array<string, mixed> $data         Datos con información del descuento global.
     * @param array<array-key, mixed> &$dte         Estructura del DTE para agregar los descuentos.
     * @param int   $n_itemAfecto Número de ítems afectos en el documento.
     * @param int   $n_itemExento Número de ítems exentos en el documento.
     *
     * @return void
     */
    private function addGlobalDiscounts(
        array $data,
        array &$dte,
        int $n_itemAfecto,
        int $n_itemExento
    ): void {
        $input = ArrayReader::fromArray($data, 'form');
        $tipoDte = ArrayReader::fromArray($dte)->requireAsInt('Encabezado.IdDoc.TipoDTE');

        // Si no hay descuentos globales se retorna.
        if (empty($data['ValorDR_global']) || empty($data['TpoValor_global'])) {
            return;
        }

        // Obtener el IVA.
        $iva_sii = $this->getTax($input->requireAsInt('TpoDoc'));

        // Agregar descuentos globales.
        $TpoValor_global = $data['TpoValor_global'];
        $ValorDR_global = $input->requireAsFloat('ValorDR_global');

        // Un descuento global en monto no se puede repartir entre ítems afectos
        // y exentos.
        if ($TpoValor_global == '$' && $n_itemAfecto && $n_itemExento) {
            throw new ParserException(
                'It is not possible to generate a document with a global amount discount that has both taxable and exempt items through LibreDTE. This use case is not supported.'
            );
        }

        // Si el descuento es porcentual, redondearlo a 2 decimales.
        if ($TpoValor_global == '%') {
            $ValorDR_global = round($ValorDR_global, 2);
        }

        // Para boletas con valor en moneda, ajustar con el IVA.
        if (
            $tipoDte == 39
            && $TpoValor_global == '$'
        ) {
            $ValorDR_global = round($ValorDR_global * (1 + $iva_sii / 100));
        }

        // Agregar descuentos globales al DTE.
        $descuentos = [];
        if ($n_itemAfecto) {
            $descuentos[] = [
                'TpoMov' => 'D',
                'TpoValor' => $TpoValor_global,
                'ValorDR' => $ValorDR_global,
            ];
        }
        if ($n_itemExento) {
            $descuentos[] = [
                'TpoMov' => 'D',
                'TpoValor' => $TpoValor_global,
                'ValorDR' => $ValorDR_global,
                'IndExeDR' => 1,
            ];
        }
        $dte = ArrayPath::set($dte, ['DscRcgGlobal'], $descuentos);
    }

    /**
     * Agrega referencias al DTE.
     *
     * Procesa las referencias de los datos de entrada y las incluye en el DTE.
     * Cada referencia contiene información como tipo de documento, folio,
     * fecha, código de referencia y razón de referencia.
     *
     * Comportamiento:
     *
     *   - Recorre las referencias en los datos de entrada.
     *   - Si el folio es `0`, se marca como referencia global
     *     (`IndGlobal == 1`).
     *   - Añade las referencias procesadas al arreglo `Referencia` del DTE.
     *
     * @param array<string, mixed> $data Datos con información de las referencias.
     * @param array<array-key, mixed> &$dte Estructura del DTE donde se agregarán las referencias.
     *
     * @return void
     */
    private function addReferences(array $data, array &$dte): void
    {
        $input = ArrayReader::fromArray($data, 'form');

        // Si no hay referencias se retorna.
        if ($input->get('TpoDocRef.0', ValueType::mixed()) === null) {
            return;
        }

        // Procesar cada referencia.
        $n_referencias = count($input->requireArray('TpoDocRef'));
        $referencias = [];
        for ($i = 0; $i < $n_referencias; $i++) {
            $folioRef = $input->get('FolioRef.' . $i, ValueType::mixed());
            $codRef = $input->get('CodRef.' . $i, ValueType::mixed());
            $razonRef = $input->get('RazonRef.' . $i, ValueType::mixed());
            $referencias[] = [
                'TpoDocRef' => $input->get('TpoDocRef.' . $i, ValueType::mixed()),
                'IndGlobal' => (is_numeric($folioRef) && $folioRef == 0)
                    ? 1
                    : null
                ,
                'FolioRef' => $folioRef,
                'FchRef' => $input->get('FchRef.' . $i, ValueType::mixed()),
                'CodRef' => !empty($codRef)
                    ? $codRef
                    : null
                ,
                'RazonRef' => !empty($razonRef)
                    ? $razonRef
                    : null
                ,
            ];
        }
        $dte = ArrayPath::set($dte, ['Referencia'], $referencias);
    }

    /**
     * Obtiene la tasa de impuesto predeterminada para un tipo de documento.
     *
     * Este método consulta el repositorio de tipos de documentos para obtener
     * la tasa de IVA predeterminada asociada al tipo de documento especificado.
     *
     * Comportamiento:
     *
     *   - Si no se encuentra el tipo de documento, retorna `null`.
     *   - Si se encuentra, retorna la tasa predeterminada de IVA.
     *
     * @param int $documentType ID del tipo de documento a consultar.
     * @return float|null La tasa de IVA del documento si tiene una asociada.
     * @throws ParserException Si el documento solicitado no fue encontrado.
     */
    private function getTax(int $documentType): ?float
    {
        // Buscar el documento en el repositorio.
        $result = $this->repositoryManager
            ->getRepository(TipoDocumentoInterface::class)
            ->find($documentType)
        ;

        // Retornar null si no se encuentra ningún resultado.
        if (empty($result)) {
            throw new ParserException([
                'Could not retrieve VAT for document type {type}.',
                'type' => $documentType,
            ]);
        }

        // Retornar el tax.
        return $result->getDefaultTasaIVA();
    }
}
