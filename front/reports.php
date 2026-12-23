<?php
declare(strict_types=1);

use GlpiPlugin\Hh\Dashboard;
use GlpiPlugin\Hh\Reports;
use GlpiPlugin\Hh\RepairAnalytics;
use GlpiPlugin\Hh\Rights;
use GlpiPlugin\Hh\RepairWorkflow;
use GlpiPlugin\Hh\RepairAlerts;

include('../../../inc/includes.php');

Session::checkLoginUser();

global $DB;
Rights::require(Rights::REPORTS);

$year = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT);
$year = ($year !== false && $year >= 2000 && $year <= 2100) ? (int) $year : (int) date('Y');
$search = trim((string) ($_GET['q'] ?? ''));
$assetTypes = Reports::getAssetTypes();
$typeFilter = trim((string) ($_GET['itemtype'] ?? ''));
$subtypeFilter = trim((string) ($_GET['subtype'] ?? ''));
$modelFilter = trim((string) ($_GET['model'] ?? ''));

// Initial dashboard view: Phone + HANDHELD. Explicit user selections always win.
if (!array_key_exists('itemtype', $_GET) && in_array('Phone', $assetTypes, true)) {
    $typeFilter = 'Phone';
}
$baseInventory = Reports::getInventory($search, $typeFilter !== '' ? $typeFilter : null);
// Keep the selected GLPI class constraint explicit for native and custom asset classes.
if ($typeFilter !== '') {
    $baseInventory = array_values(array_filter(
        $baseInventory,
        static fn(array $asset): bool => ($asset['itemtype'] ?? '') === $typeFilter
    ));
}

// Build one option per real dropdown ID, using only assets from the selected GLPI class.
$subtypeOptions = [];
foreach ($baseInventory as $asset) {
    $id = (int) ($asset['subtype_id'] ?? 0);
    $name = trim((string) ($asset['subtype_name'] ?? ''));
    if ($id > 0 && $name !== '') {
        $subtypeOptions[$asset['itemtype'] . ':' . $id] = $name;
    }
}
asort($subtypeOptions, SORT_NATURAL | SORT_FLAG_CASE);

// Initial subtype is HANDHELD, but only when it exists for the selected GLPI class.
if (!array_key_exists('subtype', $_GET) && $typeFilter === 'Phone') {
    foreach ($subtypeOptions as $key => $label) {
        $normalizedLabel = mb_strtolower((string) preg_replace('/[\\s_-]+/u', '', trim($label)));
        if ($normalizedLabel === 'handheld') {
            $subtypeFilter = $key;
            break;
        }
    }
}
if ($subtypeFilter !== '' && !array_key_exists($subtypeFilter, $subtypeOptions)) {
    $subtypeFilter = '';
}

// Model options are unique model IDs and are constrained by both selected GLPI class and subtype.
$modelOptions = [];
foreach ($baseInventory as $asset) {
    $subtypeKey = ($asset['itemtype'] ?? '') . ':' . (int) ($asset['subtype_id'] ?? 0);
    $id = (int) ($asset['model_id'] ?? 0);
    $name = trim((string) ($asset['model_name'] ?? ''));
    if ($id > 0 && $name !== '' && ($subtypeFilter === '' || $subtypeFilter === $subtypeKey)) {
        $modelOptions[$asset['itemtype'] . ':' . $id] = $name;
    }
}
asort($modelOptions, SORT_NATURAL | SORT_FLAG_CASE);
if ($modelFilter !== '' && !array_key_exists($modelFilter, $modelOptions)) {
    $modelFilter = '';
}
$inventory = array_values(array_filter($baseInventory, static function (array $asset) use ($subtypeFilter, $modelFilter): bool {
    $subtypeKey = $asset['itemtype'] . ':' . (int) $asset['subtype_id'];
    $modelKey = $asset['itemtype'] . ':' . (int) $asset['model_id'];
    return ($subtypeFilter === '' || $subtypeFilter === $subtypeKey)
        && ($modelFilter === '' || $modelFilter === $modelKey);
}));

// All location charts follow the exact same filters as the inventory table.
$locationInventory = $inventory;
$assetsByLocation = [];
foreach ($locationInventory as $locationAsset) {
    $locationName = trim((string) ($locationAsset['location_name'] ?? ''));
    if ($locationName === '') {
        $locationName = 'Sin ubicación';
    }
    $assetsByLocation[$locationName][] = $locationAsset;
}

// Enriquecer el análisis por ubicación con fechas de compra y reparaciones aprobadas.
// La ubicación atribuida es la actual del activo, no necesariamente la que tenía al dañarse.
$locationPurchaseDates = [];
$locationItemTypes = [];
$locationItemIds = [];
foreach ($locationInventory as $locationAsset) {
    $locationItemTypes[(string)$locationAsset['itemtype']] = (string)$locationAsset['itemtype'];
    $locationItemIds[(int)$locationAsset['id']] = (int)$locationAsset['id'];
}
if ($locationItemTypes !== [] && $locationItemIds !== [] && $DB->tableExists('glpi_infocoms')) {
    foreach ($DB->request([
        'SELECT' => ['itemtype', 'items_id', 'buy_date'],
        'FROM' => 'glpi_infocoms',
        'WHERE' => [
            'itemtype' => array_values($locationItemTypes),
            'items_id' => array_values($locationItemIds),
        ],
    ]) as $info) {
        $key = (string)$info['itemtype'] . ':' . (int)$info['items_id'];
        $locationPurchaseDates[$key] = trim((string)($info['buy_date'] ?? ''));
    }
}
$locationRepairAnalytics = RepairAnalytics::getExecutedRepairSummary($locationInventory);
$locationAgeSummary = [];
$locationAgeTotals = ['3' => 0, '4' => 0, '5' => 0, '6' => 0, '7_plus' => 0];
$locationRepairSummary = [];
$locationToday = new \DateTimeImmutable('today');
foreach ($assetsByLocation as $locationName => $locationAssets) {
    $ageBuckets = ['3' => 0, '4' => 0, '5' => 0, '6' => 0, '7_plus' => 0];
    $repairs = 0;
    $assetsWithRepairs = 0;
    foreach ($locationAssets as $locationAsset) {
        $assetKey = (string)$locationAsset['itemtype'] . ':' . (int)$locationAsset['id'];
        $purchaseDate = trim((string)($locationPurchaseDates[$assetKey] ?? ''));
        if ($purchaseDate !== '' && $purchaseDate !== '0000-00-00') {
            try {
                $purchase = new \DateTimeImmutable($purchaseDate);
                if ($purchase <= $locationToday) {
                    // Completed calendar years: 3 means 3 to less than 4 years.
                    $completedYears = $purchase->diff($locationToday)->y;
                    if ($completedYears >= 7) {
                        $ageBuckets['7_plus']++;
                    } elseif ($completedYears >= 3) {
                        $ageBuckets[(string)$completedYears]++;
                    }
                }
            } catch (\Throwable $e) {
                // Invalid purchase dates are excluded from age buckets.
            }
        }
        $assetRepairs = (int)($locationRepairAnalytics['by_asset'][$assetKey]['repair_count'] ?? 0);
        $repairs += $assetRepairs;
        if ($assetRepairs > 0) $assetsWithRepairs++;
    }
    foreach ($ageBuckets as $bucket => $count) {
        $locationAgeTotals[$bucket] += $count;
    }
    $locationAgeSummary[] = [
        'name' => (string)$locationName,
        'total' => count($locationAssets),
        'buckets' => $ageBuckets,
    ];
    $locationRepairSummary[] = [
        'name' => (string)$locationName,
        'total' => count($locationAssets),
        'repairs' => $repairs,
        'assets_repaired' => $assetsWithRepairs,
    ];
}
usort($locationAgeSummary, static function (array $a, array $b): int {
    $aTotal = array_sum($a['buckets']);
    $bTotal = array_sum($b['buckets']);
    return ($bTotal <=> $aTotal) ?: strnatcasecmp($a['name'], $b['name']);
});
usort($locationRepairSummary, static function (array $a, array $b): int {
    return ($b['repairs'] <=> $a['repairs'])
        ?: ($b['assets_repaired'] <=> $a['assets_repaired'])
        ?: strnatcasecmp($a['name'], $b['name']);
});
$locationSummary = [];
foreach ($assetsByLocation as $locationName => $locationAssets) {
    $counts = RepairWorkflow::getDashboardCounts($locationAssets);
    $locationSummary[] = [
        'name' => (string) $locationName,
        'total' => count($locationAssets),
        'operational' => (int) $counts['free'] + (int) $counts['assigned'],
        'damaged' => (int) $counts['damaged'],
        'repair' => (int) $counts['systems'] + (int) $counts['supplier'],
        'other' => (int) $counts['other'],
    ];
}
usort($locationSummary, static function (array $a, array $b): int {
    return ($b['total'] <=> $a['total']) ?: strnatcasecmp($a['name'], $b['name']);
});
// Los indicadores de puntos solo corresponden al filtro explícito Hand Held.
$isHandheldView = false;
if ($typeFilter === 'Phone' && $subtypeFilter !== '') {
    $selectedSubtype = (string) ($subtypeOptions[$subtypeFilter] ?? '');
    $normalizedSubtype = mb_strtolower((string) preg_replace('/[\\s_-]+/u', '', trim($selectedSubtype)));
    $isHandheldView = $normalizedSubtype === 'handheld';
}
// Status indicators use exactly the same filtered inventory as the table.
// The year selector applies to historical analysis, not today's current asset state.
$workflowCounts = RepairWorkflow::getDashboardCounts($inventory);
$repairAnalytics = RepairAnalytics::getExecutedRepairSummary($inventory);
$activeRepairsByAsset = RepairAnalytics::getActiveRepairAssets($inventory);
$monthlyRepairs = RepairAnalytics::getMonthlyCompletedRepairs($year, $inventory);
$maxMonthlyRepairs = max(1, ...$monthlyRepairs);
$partHistory = $repairAnalytics['part_history'];
foreach ($inventory as &$asset) {
    $key = $asset['itemtype'] . ':' . (int)$asset['id'];
    $stats = $repairAnalytics['by_asset'][$key] ?? [];
    $asset['repair_count'] = (int)($stats['repair_count'] ?? 0);
    $asset['approved_quote_count'] = (int)($stats['approved_quote_count'] ?? 0);
    $asset['completed_repairs'] = (int)($stats['completed_repairs'] ?? 0);
    $asset['parts_units'] = (float)($stats['parts_units'] ?? 0);
    $asset['parts_lines'] = (int)($stats['parts_lines'] ?? 0);
    $asset['last_returned_at'] = (string)($stats['last_returned_at'] ?? '');
    $asset['currently_in_repair'] = isset($activeRepairsByAsset[$key]);
    $asset['active_repair_guide'] = (string)($activeRepairsByAsset[$key]['guide_number'] ?? '');
}
unset($asset);

// Asset age is calculated from the GLPI purchase date. Five years is a review threshold,
// not an automatic replacement rule; assets without a purchase date remain unclassified.
$today = new \DateTimeImmutable('today');
$repairPolicy = RepairAlerts::getPolicy();
$renewalYears = (int) $repairPolicy['renewal_years'];
$assetsFiveYearsOrOlder = 0;
$assetsWithPurchaseDate = 0;
foreach ($inventory as &$asset) {
    $asset['age_years'] = null;
    $asset['age_label'] = 'Sin fecha de compra';
    $purchaseDate = trim((string) ($asset['purchase_date'] ?? ''));
    if ($purchaseDate !== '' && $purchaseDate !== '0000-00-00') {
        try {
            $purchase = new \DateTimeImmutable($purchaseDate);
            if ($purchase <= $today) {
                $age = $purchase->diff($today);
                $asset['age_years'] = $age->y + ($age->m / 12) + ($age->d / 365.25);
                $asset['age_label'] = number_format($asset['age_years'], 1) . ' años';
                $assetsWithPurchaseDate++;
                if ($asset['age_years'] >= $renewalYears) {
                    $assetsFiveYearsOrOlder++;
                    $asset['age_label'] .= ' · Revisar renovación';
                }
            }
        } catch (\Throwable $e) {
            $asset['age_label'] = 'Fecha no válida';
        }
    }
}
unset($asset);
$months = Reports::getPointMovements($year);
$totalAssets = count($inventory);
$totalAssetsInRepair = count($activeRepairsByAsset);
$repairedAssets = count(array_filter($inventory, static fn(array $asset): bool => $asset['approved_quote_count'] > 0));
$totalRepairs = array_sum(array_column($inventory, 'repair_count'));
$totalPoints = array_sum(array_column($inventory, 'points_consumed'));
$totalCompletedRepairs = array_sum(array_column($inventory, 'completed_repairs'));
$totalPartsUnits = array_sum(array_column($inventory, 'parts_units'));
$totalPartLines = count($partHistory);
$totalPurchased = array_sum(array_column($months, 'purchased'));
$totalConsumed = array_sum(array_column($months, 'consumed'));
$maxPoints = max(1.0, ...array_column($months, 'consumed'), ...array_column($months, 'purchased'));

$ageBuckets = ['< 1 año' => 0, '1–2 años' => 0, '3–4 años' => 0, '5–6 años' => 0, '7+ años' => 0, 'Sin fecha' => 0];
$warrantyBuckets = ['Vigente' => 0, 'Vencida' => 0, 'Sin información' => 0];
$modelRepairs = [];
$mostRepairedAssets = [];
foreach ($inventory as $asset) {
    $age = $asset['age_years'];
    if ($age === null) $ageBuckets['Sin fecha']++;
    elseif ($age < 1) $ageBuckets['< 1 año']++;
    elseif ($age < 3) $ageBuckets['1–2 años']++;
    elseif ($age < 5) $ageBuckets['3–4 años']++;
    elseif ($age < 7) $ageBuckets['5–6 años']++;
    else $ageBuckets['7+ años']++;
    $end = trim((string) ($asset['warranty_end'] ?? ''));
    if ($end === '' || $end === '0000-00-00') $warrantyBuckets['Sin información']++;
    elseif ($end >= $today->format('Y-m-d')) $warrantyBuckets['Vigente']++;
    else $warrantyBuckets['Vencida']++;
    $model = trim((string) ($asset['model_name'] ?? '')) ?: 'Modelo no especificado';
    if (!isset($modelRepairs[$model])) $modelRepairs[$model] = ['model'=>$model,'repairs'=>0];
    $modelRepairs[$model]['repairs'] += (int) ($asset['repair_count'] ?? 0);
    if ((int) ($asset['repair_count'] ?? 0) > 0) $mostRepairedAssets[] = $asset;
}
usort($modelRepairs, static fn(array $a,array $b): int => $b['repairs'] <=> $a['repairs']);
$modelRepairs = array_slice($modelRepairs, 0, 8);
usort($mostRepairedAssets, static fn(array $a,array $b): int => (int)$b['repair_count'] <=> (int)$a['repair_count']);
$mostRepairedAssets = array_slice($mostRepairedAssets, 0, 8);
$maxAgeBucket = max(1, ...array_values($ageBuckets));
$maxWarrantyBucket = max(1, ...array_values($warrantyBuckets));
$assetTypeCounts = [];
$assetModelCounts = [];
$contractTypeCounts = [];
foreach ($inventory as $asset) {
    $typeLabel = trim((string) ($asset['subtype_name'] ?? '')) ?: 'Tipo no especificado';
    $modelLabel = trim((string) ($asset['model_name'] ?? '')) ?: 'Modelo no especificado';
    $contractLabels = array_unique(array_filter(array_map(
        'trim',
        explode(',', trim((string) ($asset['contract_type'] ?? 'Sin contrato')) ?: 'Sin contrato')
    )));
    if ($contractLabels === []) {
        $contractLabels = ['Sin contrato'];
    }
    $assetTypeCounts[$typeLabel] = ($assetTypeCounts[$typeLabel] ?? 0) + 1;
    $assetModelCounts[$modelLabel] = ($assetModelCounts[$modelLabel] ?? 0) + 1;
    foreach ($contractLabels as $contractLabel) {
        $contractTypeCounts[$contractLabel] = ($contractTypeCounts[$contractLabel] ?? 0) + 1;
    }
}
arsort($assetTypeCounts);
arsort($assetModelCounts);
arsort($contractTypeCounts);
$assetTypeCounts = array_slice($assetTypeCounts, 0, 8, true);
$assetModelCounts = array_slice($assetModelCounts, 0, 8, true);
$contractTypeCounts = array_slice($contractTypeCounts, 0, 8, true);
$maxAssetTypeCount = max(1, ...array_values($assetTypeCounts ?: [0]));
$maxAssetModelCount = max(1, ...array_values($assetModelCounts ?: [0]));
$maxContractTypeCount = max(1, ...array_values($contractTypeCounts ?: [0]));


/** Build a dependency-free Office Open XML workbook using PHP's ZipArchive extension. */
function hhXlsxColumnName(int $number): string
{
    $name = '';
    while ($number > 0) {
        $number--;
        $name = chr(65 + ($number % 26)) . $name;
        $number = intdiv($number, 26);
    }
    return $name;
}

function hhXlsxSheetXml(array $rows): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    $xml .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
    $xml .= '<sheetFormatPr defaultRowHeight="16"/><sheetData>';
    $lastColumn = 1;
    foreach ($rows as $rowIndex => $row) {
        $excelRow = $rowIndex + 1;
        $xml .= '<row r="' . $excelRow . '">';
        foreach (array_values($row) as $columnIndex => $value) {
            $column = $columnIndex + 1;
            $lastColumn = max($lastColumn, $column);
            $reference = hhXlsxColumnName($column) . $excelRow;
            if ($rowIndex === 0) {
                $style = ' s="1"';
            } else {
                $style = '';
            }
            if (is_int($value) || is_float($value)) {
                $number = is_finite((float)$value) ? (string)$value : '0';
                $xml .= '<c r="' . $reference . '"' . $style . '><v>' . $number . '</v></c>';
            } else {
                $text = htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= '<c r="' . $reference . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . $text . '</t></is></c>';
            }
        }
        $xml .= '</row>';
    }
    $xml .= '</sheetData>';
    if (count($rows) > 0) {
        $xml .= '<autoFilter ref="A1:' . hhXlsxColumnName($lastColumn) . count($rows) . '"/>';
    }
    $xml .= '</worksheet>';
    return $xml;
}

function hhDownloadXlsx(string $filename, array $sheets): void
{
    if (!class_exists(ZipArchive::class)) {
        http_response_code(500);
        exit('No se puede generar el archivo XLSX: la extensión PHP ZipArchive no está habilitada en este servidor.');
    }
    $temporaryFile = tempnam(sys_get_temp_dir(), 'hhxlsx_');
    if ($temporaryFile === false) {
        http_response_code(500);
        exit('No se pudo preparar el archivo XLSX.');
    }
    $zip = new ZipArchive();
    $opened = $zip->open($temporaryFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($opened !== true) {
        @unlink($temporaryFile);
        http_response_code(500);
        exit('No se pudo crear el libro de Excel.');
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    foreach (array_keys($sheets) as $index => $unused) {
        $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . ($index + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $contentTypes .= '</Types>';
    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $relationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach (array_keys($sheets) as $index => $sheetName) {
        $number = $index + 1;
        $safeName = htmlspecialchars((string)$sheetName, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $workbook .= '<sheet name="' . $safeName . '" sheetId="' . $number . '" r:id="rId' . $number . '"/>';
        $relationships .= '<Relationship Id="rId' . $number . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $number . '.xml"/>';
        $zip->addFromString('xl/worksheets/sheet' . $number . '.xml', hhXlsxSheetXml($sheets[$sheetName]));
    }
    $workbook .= '</sheets></workbook>';
    $relationships .= '<Relationship Id="rId' . (count($sheets) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $zip->addFromString('xl/workbook.xml', $workbook);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $relationships);
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Aptos"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Aptos"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF174A73"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string)filesize($temporaryFile));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    readfile($temporaryFile);
    @unlink($temporaryFile);
    exit;
}


if (($_GET['export'] ?? '') === 'xlsx') {
    $monthLabels = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
    $inventoryRows = [[
        'Tipo elemento GLPI', 'Tipo de activo', 'Modelo', 'Activo', 'Activo fijo', 'Serie', 'Fabricante',
        'Fecha compra', 'Antigüedad (años)', 'Fin garantía', 'Tipo de contrato', 'Estado actual', 'Guía proveedor',
        'Reparaciones registradas', 'Cotizaciones aprobadas', 'Retornos confirmados', 'Repuestos (unidades)', 'Último retorno', 'Puntos consumidos'
    ]];
    foreach ($inventory as $asset) {
        $inventoryRows[] = [
            (string)$asset['type_name'], (string)$asset['subtype_name'], (string)$asset['model_name'],
            (string)$asset['name'], (string)$asset['otherserial'], (string)$asset['serial'],
            (string)$asset['manufacturer'], (string)$asset['purchase_date'],
            $asset['age_years'] === null ? '' : round((float)$asset['age_years'], 2),
            (string)$asset['warranty_end'], (string)($asset['contract_type'] ?? 'Sin contrato'), (string)($asset['status_name'] ?? ''),
            (string)$asset['active_repair_guide'], (int)$asset['repair_count'], (int)$asset['approved_quote_count'],
            (int)$asset['completed_repairs'], round((float)$asset['parts_units'], 2),
            (string)$asset['last_returned_at'], round((float)$asset['points_consumed'], 2),
        ];
    }
    $monthlyRows = [['Mes', 'Puntos comprados', 'Puntos consumidos', 'Balance', 'Reparaciones finalizadas']];
    foreach ($months as $index => $month) {
        $monthlyRows[] = [
            $monthLabels[$index], round((float)$month['purchased'], 2),
            round((float)$month['consumed'], 2),
            round((float)$month['purchased'] - (float)$month['consumed'], 2),
            (int)($monthlyRepairs[$index] ?? 0),
        ];
    }
    $partsRows = [['Tipo GLPI', 'ID activo', 'Cotización', 'Fecha retorno', 'Código repuesto', 'Repuesto', 'Cantidad', 'Puntos']];
    foreach ($partHistory as $line) {
        $partsRows[] = [
            (string)$line['itemtype'], (int)$line['items_id'], (string)$line['quote_name'],
            (string)$line['returned_at'], (string)$line['code'], (string)$line['description'],
            round((float)$line['quantity'], 2), round((float)$line['points'], 2),
        ];
    }
    $filterRows = [
        ['Parámetro', 'Valor'],
        ['Año de análisis', $year],
        ['Tipo de elemento GLPI', $typeFilter !== '' ? $typeFilter : 'Todos'],
        ['Tipo de activo', $subtypeFilter !== '' ? ($subtypeOptions[$subtypeFilter] ?? $subtypeFilter) : 'Todos'],
        ['Modelo', $modelFilter !== '' ? ($modelOptions[$modelFilter] ?? $modelFilter) : 'Todos'],
        ['Búsqueda', $search !== '' ? $search : 'Sin filtro'],
        ['Activos incluidos', count($inventory)],
        ['Reparación Sistemas', (int)$workflowCounts['systems']],
        ['Reparación Proveedor', (int)$workflowCounts['supplier']],
        ['Equipos de backup', (int)$workflowCounts['free']],
        ['Equipos dañados', (int)$workflowCounts['damaged']],
        ['Asignados / en uso', (int)$workflowCounts['assigned']],
        ['Otros / sin estado reconocido', (int)$workflowCounts['other']],
    ];
    hhDownloadXlsx(
        'Songa_inventario_' . $year . '_' . date('Ymd_His') . '.xlsx',
        ['Inventario' => $inventoryRows, 'Resumen mensual' => $monthlyRows, 'Repuestos' => $partsRows, 'Filtros y estado' => $filterRows]
    );
}

if (($_GET['export'] ?? '') === 'csv') {
    $filename = 'HH_inventario_' . $year . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    $output = fopen('php://output', 'wb');
    if ($output !== false) {
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['INVENTARIO Y REPARACIONES HH'], ';');
        fputcsv($output, ['Año de análisis', $year], ';');
        fputcsv($output, ['Tipo GLPI', hhCsvSafe($typeFilter), 'Tipo de activo', hhCsvSafe($subtypeFilter), 'Modelo', hhCsvSafe($modelFilter), 'Búsqueda', hhCsvSafe($search)], ';');
        fputcsv($output, [], ';');
        fputcsv($output, ['Tipo GLPI', 'Tipo activo', 'Modelo', 'Activo', 'Activo fijo', 'Serie', 'Fabricante', 'Fecha compra', 'Antigüedad años', 'Fin garantía', 'Tipo de contrato', 'Estado', 'Guía proveedor', 'Reparaciones registradas', 'Cotizaciones aprobadas', 'Retornos confirmados', 'Repuestos unidades', 'Último retorno', 'Puntos consumidos'], ';');
        foreach ($inventory as $asset) {
            fputcsv($output, [
                hhCsvSafe((string)$asset['type_name']), hhCsvSafe((string)$asset['subtype_name']), hhCsvSafe((string)$asset['model_name']), hhCsvSafe((string)$asset['name']),
                hhCsvSafe((string)$asset['otherserial']), hhCsvSafe((string)$asset['serial']), hhCsvSafe((string)$asset['manufacturer']), $asset['purchase_date'],
                $asset['age_years'] === null ? '' : number_format((float)$asset['age_years'], 2, '.', ''),
                $asset['warranty_end'], hhCsvSafe((string) ($asset['contract_type'] ?? 'Sin contrato')), hhCsvSafe((string) ($asset['status_name'] ?? '')),
                hhCsvSafe((string)$asset['active_repair_guide']), $asset['repair_count'], $asset['approved_quote_count'], $asset['completed_repairs'],
                number_format((float)$asset['parts_units'], 2, '.', ''), $asset['last_returned_at'],
                number_format((float)$asset['points_consumed'], 2, '.', ''),
            ], ';');
        }
        fputcsv($output, [], ';');
        fputcsv($output, ['RESUMEN MENSUAL DE PUNTOS Y REPARACIONES'], ';');
        fputcsv($output, ['Mes', 'Puntos comprados', 'Puntos consumidos', 'Balance', 'Reparaciones finalizadas'], ';');
        $monthLabels = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
        foreach ($months as $index => $month) {
            fputcsv($output, [
                $monthLabels[$index],
                number_format((float)$month['purchased'], 2, '.', ''),
                number_format((float)$month['consumed'], 2, '.', ''),
                number_format((float)$month['purchased'] - (float)$month['consumed'], 2, '.', ''),
                (int)($monthlyRepairs[$index] ?? 0),
            ], ';');
        }
        fputcsv($output, [], ';');
        fputcsv($output, ['DETALLE DE REPUESTOS CON RETORNO CONFIRMADO'], ';');
        fputcsv($output, ['Tipo GLPI', 'ID activo', 'Cotización', 'Fecha retorno', 'Código repuesto', 'Repuesto', 'Cantidad', 'Puntos'], ';');
        foreach ($partHistory as $line) {
            fputcsv($output, [
                hhCsvSafe((string)$line['itemtype']), $line['items_id'], hhCsvSafe((string)$line['quote_name']), $line['returned_at'],
                hhCsvSafe((string)$line['code']), hhCsvSafe((string)$line['description']), $line['quantity'], $line['points'],
            ], ';');
        }
        fclose($output);
    }
    exit;
}


function hhReportEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Prevent spreadsheet formula execution in text fields exported to CSV. */
function hhCsvSafe(string $value): string
{
    return preg_match('/^[\\t\\r ]*[=+\\-@]/', $value) === 1 ? "'" . $value : $value;
}

Html::header(__('Dashboard gerencial de activos y reparaciones', 'hh'), $_SERVER['PHP_SELF'], 'plugins', Dashboard::class);
?>
<style>
.hh-reports{font-size:12px}.hh-reports .kpi{border:1px solid var(--tblr-border-color);border-radius:8px;padding:10px;height:100%;background:var(--tblr-bg-surface)}.hh-reports .kpi-label{color:var(--tblr-muted);font-size:12px}.hh-reports .kpi-value{font-size:1.35rem;font-weight:700;line-height:1.2}.hh-reports .chart-bars{display:grid;grid-template-columns:repeat(12,minmax(22px,1fr));gap:8px;align-items:end;height:190px;padding:10px 4px 0}.hh-reports .chart-col{display:flex;flex-direction:column;align-items:center;justify-content:end;height:100%;gap:5px}.hh-reports .chart-pair{display:flex;align-items:end;justify-content:center;gap:3px;height:145px;width:100%}.hh-reports .chart-bar{width:12px;min-height:2px;border-radius:4px 4px 0 0}.hh-reports .chart-bar.purchase{background:var(--tblr-success)}.hh-reports .chart-bar.consumption{background:var(--tblr-danger)}.hh-reports .chart-month{font-size:10px;color:var(--tblr-muted)}.hh-reports .table{font-size:12px}.hh-reports .table th,.hh-reports .table td{vertical-align:middle;white-space:nowrap}
.hh-reports .analysis-card{border:1px solid var(--tblr-border-color);border-radius:10px;background:var(--tblr-bg-surface);height:100%}
.hh-reports .analysis-head{padding:14px 16px;border-bottom:1px solid var(--tblr-border-color);font-weight:700}
.hh-reports .analysis-body{padding:14px 16px}
.hh-reports .metric-row{display:grid;grid-template-columns:95px 1fr 35px;gap:9px;align-items:center;margin:11px 0;font-size:12px}
.hh-reports .metric-track{height:11px;background:var(--tblr-bg-surface-secondary);border-radius:20px;overflow:hidden}
.hh-reports .metric-fill{height:100%;border-radius:20px;background:var(--tblr-primary)}
.hh-reports .metric-fill.warning{background:var(--tblr-warning)}.hh-reports .metric-fill.danger{background:var(--tblr-danger)}.hh-reports .metric-fill.success{background:var(--tblr-success)}
.hh-reports .contract-fill-0{background:#206bc4}.hh-reports .contract-fill-1{background:#2fb344}
.hh-reports .contract-fill-2{background:#f59f00}.hh-reports .contract-fill-3{background:#d63939}
.hh-reports .contract-fill-4{background:#ae3ec9}.hh-reports .contract-fill-5{background:#0ca678}
.hh-reports .contract-fill-6{background:#f76707}.hh-reports .contract-fill-7{background:#4263eb}
.hh-reports .rank-row{display:flex;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px solid var(--tblr-border-color);font-size:12px}
.hh-reports .rank-row:last-child{border-bottom:0}
.hh-reports .location-chart-row{display:grid;grid-template-columns:minmax(130px,190px) minmax(120px,1fr) 54px;gap:12px;align-items:center;padding:11px 0;border-bottom:1px solid var(--tblr-border-color)}
.hh-reports .location-chart-row:last-child{border-bottom:0}
.hh-reports .location-chart-name{font-weight:650;overflow-wrap:anywhere}
.hh-reports .location-stack{display:flex;height:16px;overflow:hidden;border-radius:20px;background:var(--tblr-bg-surface-secondary)}
.hh-reports .location-segment{height:100%;min-width:0}
.hh-reports .location-segment.operational{background:var(--tblr-success)}
.hh-reports .location-segment.damaged{background:var(--tblr-danger)}
.hh-reports .location-segment.repair{background:var(--tblr-warning)}
.hh-reports .location-segment.other{background:var(--tblr-muted)}
.hh-reports .location-total{text-align:right;font-weight:750;font-size:14px}
.hh-reports .location-breakdown{grid-column:2/4;display:flex;flex-wrap:wrap;gap:5px 14px;margin-top:-6px;color:var(--tblr-muted);font-size:11px}
.hh-reports .location-legend{display:flex;flex-wrap:wrap;gap:8px 16px;font-size:11px;color:var(--tblr-muted)}
.hh-reports .location-legend span{display:inline-flex;align-items:center;gap:6px}
.hh-reports .location-dot{display:inline-block;width:9px;height:9px;border-radius:50%}
.hh-reports .location-dot.operational{background:var(--tblr-success)}
.hh-reports .location-dot.damaged{background:var(--tblr-danger)}
.hh-reports .location-dot.repair{background:var(--tblr-warning)}
.hh-reports .location-dot.other{background:var(--tblr-muted)}
@media(max-width:767px){.hh-reports .location-chart-row{grid-template-columns:minmax(90px,115px) minmax(80px,1fr) 38px;gap:7px}.hh-reports .location-chart-name{font-size:11px}.hh-reports .location-breakdown{grid-column:1/4;margin-top:0;gap:4px 10px}.hh-reports .location-total{font-size:12px}}

.hh-reports .repair-month-bars{display:grid;grid-template-columns:repeat(12,minmax(22px,1fr));gap:8px;align-items:end;height:155px;padding:10px 4px 0}
.hh-reports .repair-month-col{height:100%;display:flex;flex-direction:column;justify-content:end;align-items:center;gap:6px}
.hh-reports .repair-month-bar{width:min(24px,70%);min-height:2px;border-radius:5px 5px 0 0;background:var(--tblr-primary)}
.hh-reports .repair-month-label{font-size:10px;color:var(--tblr-muted)}
.hh-reports .kpi{box-shadow:0 2px 8px rgba(20,40,70,.045);transition:transform .18s ease,box-shadow .18s ease}
.hh-reports .kpi:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(20,40,70,.09)}
.hh-reports .card{border:1px solid var(--tblr-border-color);border-radius:12px;box-shadow:0 2px 10px rgba(20,40,70,.035);overflow:hidden}
.hh-reports .card-header{background:var(--tblr-bg-surface-secondary);min-height:48px}
.hh-reports .analysis-card{box-shadow:0 2px 8px rgba(20,40,70,.035)}
.hh-reports .table-responsive.hh-touch-scroll{position:relative;display:block;width:100%;max-width:100%;overflow-x:scroll!important;overflow-y:hidden!important;-webkit-overflow-scrolling:touch;overscroll-behavior-x:contain;touch-action:pan-y;scrollbar-width:thin;cursor:grab}
.hh-reports .table-responsive.hh-touch-scroll:active{cursor:grabbing}
.hh-reports .table-responsive.hh-touch-scroll table{width:max-content!important;min-width:100%;table-layout:auto}
.hh-reports .table-responsive.hh-touch-scroll th,.hh-reports .table-responsive.hh-touch-scroll td{white-space:nowrap}
.hh-reports .hh-scroll-top{height:24px;overflow-x:scroll;overflow-y:hidden;margin:0 14px 7px;border:1px solid var(--tblr-border-color);border-radius:10px;background:var(--tblr-bg-surface-secondary);-webkit-overflow-scrolling:touch;touch-action:pan-x;scrollbar-width:thin;cursor:ew-resize}
.hh-reports .hh-scroll-top-inner{height:1px}
.hh-reports .hh-table-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 16px;border-bottom:1px solid var(--tblr-border-color)}
.hh-reports .hh-table-hint{font-size:12px;color:var(--tblr-muted)}
.hh-reports .hh-section-toggle{display:inline-flex;align-items:center;gap:7px}
.hh-reports .hh-hero{padding:12px 14px;border-radius:14px;background:linear-gradient(115deg,var(--tblr-bg-surface),var(--tblr-bg-surface-secondary));border:1px solid var(--tblr-border-color)}
.hh-reports .hh-reports-subtitle{color:var(--tblr-muted);font-size:13px}
.hh-reports .hh-status-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px;margin-bottom:12px}
.hh-reports .hh-status-card{position:relative;min-height:94px;padding:10px 12px;border:1px solid var(--tblr-border-color);border-top:4px solid var(--tblr-primary);border-radius:12px;background:var(--tblr-bg-surface);box-shadow:0 3px 12px rgba(20,40,70,.055);transition:transform .18s ease,box-shadow .18s ease}
.hh-reports .hh-status-card:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(20,40,70,.09)}
.hh-reports .hh-status-card.systems{border-top-color:var(--tblr-primary)}
.hh-reports .hh-status-card.supplier{border-top-color:var(--tblr-info)}
.hh-reports .hh-status-card.free{border-top-color:var(--tblr-success)}
.hh-reports .hh-status-card.damaged{border-top-color:var(--tblr-danger)}
.hh-reports .hh-status-card.assigned{border-top-color:var(--tblr-warning)}
.hh-reports .hh-status-card.other{border-top-color:var(--tblr-muted)}
.hh-reports .hh-status-label{font-size:11px;font-weight:650;color:var(--tblr-muted);margin-bottom:5px}
.hh-reports .hh-status-value{font-size:1.45rem;line-height:1.05;font-weight:750;letter-spacing:-.025em;margin-bottom:5px}
.hh-reports .hh-status-note{font-size:10px;line-height:1.25;color:var(--tblr-muted)}
.hh-reports .hh-section-title{font-size:14px;font-weight:700;margin:0 0 10px;color:var(--tblr-body-color)}
@media(max-width:991px){.hh-reports .hh-status-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:767px){.hh-reports{font-size:11px}.hh-reports .hh-status-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}.hh-reports .hh-status-card{padding:9px;min-height:82px;border-top-width:3px}.hh-reports .hh-status-label{font-size:10px;margin-bottom:4px}.hh-reports .hh-status-value{font-size:1.25rem;margin-bottom:4px}.hh-reports .hh-status-note{font-size:9px}.hh-reports .hh-hero{padding:10px}.hh-reports .hh-hero h2{font-size:1.15rem}.hh-reports .card-header{min-height:38px;padding:8px 10px}.hh-reports .card-body{padding:10px}.hh-reports .analysis-head{padding:9px 11px}.hh-reports .analysis-body{padding:9px 11px}.hh-reports .hh-table-toolbar{padding:8px 10px}}
@page{size:landscape;margin:10mm}
@media(max-width:767px){.hh-reports .chart-bars{gap:3px}.hh-reports .chart-pair{gap:2px}.hh-reports .chart-bar{width:9px}.hh-reports .metric-row{grid-template-columns:82px 1fr 28px;gap:6px}.hh-reports .hh-table-hint{width:100%}}
@media print{
 body *{visibility:hidden!important}
 .hh-reports,.hh-reports *{visibility:visible!important}
 .hh-reports{position:absolute!important;left:0!important;top:0!important;width:100%!important;font-size:10px!important;background:#fff!important;color:#111!important}
 .hh-no-print,.navbar,.sidebar,#header,.glpi-breadcrumb,.hh-scroll-top,.hh-table-toolbar{display:none!important}
 .hh-reports .card,.hh-reports .analysis-card{break-inside:avoid;box-shadow:none!important}
 .hh-reports .table-responsive{display:block!important;overflow:visible!important;max-width:none!important}
 .hh-reports .table{font-size:8px!important;white-space:normal!important}
 .hh-reports .table th,.hh-reports .table td{white-space:normal!important}
 .hh-reports #hh-inventory-content[hidden],.hh-reports #hh-parts-content[hidden]{display:block!important}
 .hh-reports .hh-hero{background:#fff!important}
}

</style>
<div class="container-fluid hh-reports">
 <div class="hh-hero d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
  <div><h2 class="mb-1">Control de activos Songa</h2><div class="hh-reports-subtitle">Inventario, disponibilidad y reparaciones según los filtros seleccionados</div></div>
  <div class="d-flex gap-2 flex-wrap hh-no-print">
   <a class="btn btn-outline-success" href="?<?=hhReportEscape(http_build_query(array_merge($_GET, ['export' => 'xlsx'])))?>">Exportar Excel (.xlsx)</a>
   <a class="btn btn-outline-secondary" href="?<?=hhReportEscape(http_build_query(array_merge($_GET, ['export' => 'csv'])))?>">CSV</a>
   <button class="btn btn-outline-danger" type="button" onclick="window.print()">Imprimir / Guardar PDF</button>
   <a class="btn btn-outline-secondary" href="/plugins/hh/front/index.php">Volver a HH</a>
  </div>
 </div>
 <form method="get" class="card card-body mb-3 hh-no-print">
  <div class="row g-2 align-items-end">
   <div class="col-sm-2"><label class="form-label">Año de análisis</label><select class="form-select" name="year"><?php for($y=(int)date('Y');$y>=(int)date('Y')-5;$y--): ?><option value="<?=$y?>" <?=$year===$y?'selected':''?>><?=$y?></option><?php endfor; ?></select></div>
   <div class="col-sm-2"><label class="form-label">Tipo de elemento GLPI</label><select class="form-select" name="itemtype"><option value="">Todos</option><?php foreach($assetTypes as $type): ?><option value="<?=hhReportEscape($type)?>" <?=$typeFilter===$type?'selected':''?>><?=hhReportEscape($type::getTypeName(1))?></option><?php endforeach; ?></select></div>
   <div class="col-sm-2"><label class="form-label">Tipo de activo</label><select class="form-select" name="subtype"><option value="">Todos</option><?php foreach($subtypeOptions as $key=>$label): ?><option value="<?=hhReportEscape($key)?>" <?=$subtypeFilter===$key?'selected':''?>><?=hhReportEscape($label)?></option><?php endforeach; ?></select></div>
   <div class="col-sm-2"><label class="form-label">Modelo</label><select class="form-select" name="model"><option value="">Todos</option><?php foreach($modelOptions as $key=>$label): ?><option value="<?=hhReportEscape($key)?>" <?=$modelFilter===$key?'selected':''?>><?=hhReportEscape($label)?></option><?php endforeach; ?></select></div>
   <div class="col-sm-2"><label class="form-label">Buscar activo</label><input class="form-control" name="q" value="<?=hhReportEscape($search)?>" placeholder="Nombre, serie o activo fijo"></div>
   <div class="col-sm-2"><button class="btn btn-primary w-100" type="submit">Aplicar</button></div>
  </div>
 </form>
 <h3 class="hh-section-title">Estado actual del inventario <span class="text-muted fw-normal">· <?=number_format($workflowCounts['total'])?> activos según filtros</span></h3>
 <div class="hh-status-grid">
  <div class="hh-status-card systems"><div class="hh-status-label">Reparación Sistemas</div><div class="hh-status-value"><?=number_format($workflowCounts['systems'])?></div><div class="hh-status-note">Reparaciones internas</div></div>
  <div class="hh-status-card supplier"><div class="hh-status-label">Reparación Proveedor</div><div class="hh-status-value"><?=number_format($workflowCounts['supplier'])?></div><div class="hh-status-note">Equipos en manos de proveedores</div></div>
  <div class="hh-status-card free"><div class="hh-status-label">Equipos de backup</div><div class="hh-status-value"><?=number_format($workflowCounts['free'])?></div><div class="hh-status-note">Estado LIBRE · Disponibles</div></div>
  <div class="hh-status-card damaged"><div class="hh-status-label">Equipos dañados</div><div class="hh-status-value"><?=number_format($workflowCounts['damaged'])?></div><div class="hh-status-note">Estado DAÑADO</div></div>
  <div class="hh-status-card assigned"><div class="hh-status-label">Equipos asignados / en uso</div><div class="hh-status-value"><?=number_format($workflowCounts['assigned'])?></div><div class="hh-status-note">Estados ASIGNADO · PRÉSTAMO · RESERVADO</div></div>
  <div class="hh-status-card other"><div class="hh-status-label">Otros / sin estado reconocido</div><div class="hh-status-value"><?=number_format($workflowCounts['other'])?></div><div class="hh-status-note">No se suman como asignados · Revisar</div></div>
 </div>
 <h3 class="hh-section-title">Indicadores complementarios del módulo HH</h3>
 <div class="row g-3 mb-3">
  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">HH con guía pendiente de retorno</div><div class="kpi-value"><?=number_format($totalAssetsInRepair)?></div><div class="text-muted small">Seguimiento histórico de proveedores HH</div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Activos en inventario</div><div class="kpi-value"><?=number_format($totalAssets)?></div><div class="text-muted small">Con filtros de tipo, modelo y búsqueda aplicados</div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Activos con <?=$renewalYears?>+ años</div><div class="kpi-value"><?=number_format($assetsFiveYearsOrOlder)?></div><div class="text-muted small">Umbral <?=$renewalYears?> años · <?=$assetsWithPurchaseDate?> con fecha de compra</div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Activos con reparaciones aprobadas</div><div class="kpi-value"><?=number_format($repairedAssets)?></div><div class="text-muted small">Dentro del inventario filtrado</div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Reparaciones aprobadas</div><div class="kpi-value"><?=number_format($totalRepairs)?></div><div class="text-muted small">Cotizaciones aprobadas de tickets de reparación</div></div></div>
  <?php if ($isHandheldView): ?>  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Puntos asociados a reparaciones</div><div class="kpi-value"><?=number_format($totalPoints,2)?></div><div class="text-muted small">Suma de cotizaciones aprobadas</div></div></div><?php endif; ?>
  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Reparaciones con retorno registrado</div><div class="kpi-value"><?=number_format($totalCompletedRepairs)?></div><div class="text-muted small">Aprobadas y con fecha de retorno</div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Unidades de repuestos registradas</div><div class="kpi-value"><?=number_format($totalPartsUnits,2)?></div><div class="text-muted small"><?=number_format($totalPartLines)?> líneas de repuestos</div></div></div>
 </div>
 <?php if ($isHandheldView): ?>
<div class="row g-3 mb-3">
  <div class="col-xl-8"><div class="card h-100"><div class="card-header d-flex justify-content-between"><h3 class="card-title mb-0">Consumo mensual de puntos</h3><span class="text-muted"><?=$year?></span></div><div class="card-body">
   <div class="d-flex gap-4 mb-2"><div><div class="text-muted small">Comprados</div><strong class="text-success"><?=number_format($totalPurchased,2)?> pts</strong></div><div><div class="text-muted small">Consumidos</div><strong class="text-danger"><?=number_format($totalConsumed,2)?> pts</strong></div><div><div class="text-muted small">Neto anual</div><strong><?=number_format($totalPurchased-$totalConsumed,2)?> pts</strong></div></div>
   <div class="d-flex gap-3 small mb-2"><span class="text-success">■ Compras</span><span class="text-danger">■ Consumo</span></div>
   <div class="chart-bars"><?php $labels=['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic']; foreach($months as $i=>$month): $buyHeight=round(((float)$month['purchased']/$maxPoints)*145); $useHeight=round(((float)$month['consumed']/$maxPoints)*145); ?><div class="chart-col" title="Comprados: <?=number_format((float)$month['purchased'],2)?> | Consumidos: <?=number_format((float)$month['consumed'],2)?> puntos"><div class="chart-pair"><div class="chart-bar purchase" style="height:<?=$buyHeight?>px"></div><div class="chart-bar consumption" style="height:<?=$useHeight?>px"></div></div><div class="chart-month"><?=$labels[$i]?></div></div><?php endforeach; ?></div>
   <div class="table-responsive mt-3"><table class="table table-sm table-striped"><thead><tr><th>Mes</th><th class="text-end">Comprados</th><th class="text-end">Consumidos</th><th class="text-end">Neto</th><th class="text-end">Variación consumo</th></tr></thead><tbody><?php foreach($months as $i=>$month): $previous=(float)($months[$i-1]['consumed'] ?? 0); $current=(float)$month['consumed']; $delta=$current-$previous; $pct=$previous>0?($delta/$previous)*100:null; ?><tr><td><?=$labels[$i]?></td><td class="text-end"><?=number_format((float)$month['purchased'],2)?></td><td class="text-end"><?=number_format($current,2)?></td><td class="text-end"><?=number_format((float)$month['purchased']-$current,2)?></td><td class="text-end"><?php if($i===0 || ($previous==0 && $current==0)): ?>—<?php elseif($previous==0): ?>Nuevo consumo<?php else: ?><span class="<?=$delta>0?'text-danger':($delta<0?'text-success':'text-muted')?>"><?=$delta>0?'▲':($delta<0?'▼':'—')?> <?=number_format(abs((float)$pct),1)?>%</span><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
  </div></div></div>
  <div class="col-xl-4"><div class="card h-100"><div class="card-header"><h3 class="card-title mb-0">Cobertura del inventario</h3></div><div class="card-body">
   <div class="d-flex justify-content-between mb-2"><span>Con reparaciones aprobadas</span><strong><?=number_format($repairedAssets)?></strong></div>
   <div class="progress mb-3" style="height:12px"><div class="progress-bar bg-warning" style="width:<?=$totalAssets>0?min(100,($repairedAssets/$totalAssets)*100):0?>%"></div></div>
   <div class="d-flex justify-content-between mb-2"><span>Sin reparaciones registradas</span><strong><?=number_format(max(0,$totalAssets-$repairedAssets))?></strong></div>
   <div class="progress" style="height:12px"><div class="progress-bar bg-success" style="width:<?=$totalAssets>0?min(100,(($totalAssets-$repairedAssets)/$totalAssets)*100):0?>%"></div></div>
   <p class="text-muted small mt-3 mb-3">La ausencia de reparaciones en HH no implica que el activo nunca haya sido reparado fuera del sistema.</p>
   <div class="border-top pt-3">
    <div class="fw-bold mb-2">Equipos por tipo de contrato</div>
    <?php if ($contractTypeCounts !== []): $contractColorIndex = 0; foreach ($contractTypeCounts as $contractLabel => $contractValue): $contractColorClass = 'contract-fill-' . ($contractColorIndex % 8); ?>
     <div class="metric-row">
      <span><?=hhReportEscape($contractLabel)?></span>
      <div class="metric-track"><div class="metric-fill <?=$contractColorClass?>" style="width:<?=($contractValue/$maxContractTypeCount)*100?>%"></div></div>
      <strong class="text-end"><?=number_format($contractValue)?></strong>
     </div>
    <?php $contractColorIndex++; endforeach; else: ?>
     <p class="text-muted small mb-0">Sin información de contratos para estos filtros.</p>
    <?php endif; ?>
   </div>
  </div></div></div>
 </div>
 
<?php else: ?>
  <div class="row g-3 mb-3">
   <div class="col-xl-4"><section class="analysis-card"><div class="analysis-head">Distribución por tipo de activo</div><div class="analysis-body"><?php foreach($assetTypeCounts as $label=>$value): ?><div class="metric-row"><span><?=hhReportEscape($label)?></span><div class="metric-track"><div class="metric-fill" style="width:<?=($value/$maxAssetTypeCount)*100?>%"></div></div><strong><?=$value?></strong></div><?php endforeach; ?><?php if($assetTypeCounts===[]): ?><p class="text-muted small">Sin activos para estos filtros.</p><?php endif; ?></div></section></div>
   <div class="col-xl-4"><section class="analysis-card"><div class="analysis-head">Modelos con más activos</div><div class="analysis-body"><?php foreach($assetModelCounts as $label=>$value): ?><div class="metric-row"><span><?=hhReportEscape($label)?></span><div class="metric-track"><div class="metric-fill" style="width:<?=($value/$maxAssetModelCount)*100?>%"></div></div><strong><?=$value?></strong></div><?php endforeach; ?><?php if($assetModelCounts===[]): ?><p class="text-muted small">Sin modelos para estos filtros.</p><?php endif; ?></div></section></div>
   <div class="col-xl-4"><section class="analysis-card"><div class="analysis-head">Activos por tipo de contrato</div><div class="analysis-body"><?php foreach($contractTypeCounts as $label=>$value): ?><div class="metric-row"><span><?=hhReportEscape($label)?></span><div class="metric-track"><div class="metric-fill" style="width:<?=($value/$maxContractTypeCount)*100?>%"></div></div><strong><?=$value?></strong></div><?php endforeach; ?><?php if($contractTypeCounts===[]): ?><p class="text-muted small">Sin información para estos filtros.</p><?php endif; ?></div></section></div>
  </div>
<?php endif; ?>
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
   <h3 class="card-title mb-0">Activos por ubicación y estado</h3>
   <span class="text-muted small"><?=number_format(count($locationInventory))?> activos · filtros aplicados</span>
  </div>
  <div class="card-body">
   <div class="location-legend mb-2">
    <span><i class="location-dot operational"></i>Operativos</span>
    <span><i class="location-dot damaged"></i>Dañados</span>
    <span><i class="location-dot repair"></i>En reparación</span>
    <span><i class="location-dot other"></i>Otros / sin estado reconocido</span>
   </div>
   <?php if ($locationSummary === []): ?>
    <p class="text-muted small mb-0">No hay activos para los filtros seleccionados.</p>
   <?php else: foreach ($locationSummary as $i => $location): $total = max(1, (int)$location['total']); ?>
    <div class="location-chart-row"<?= $i >= 5 ? ' hidden data-location-extra="state"' : '' ?>>
     <div class="location-chart-name"><?=hhReportEscape($location['name'])?></div>
     <div class="location-stack" role="img" aria-label="<?=hhReportEscape($location['name'])?>: <?=$location['operational']?> operativos, <?=$location['damaged']?> dañados, <?=$location['repair']?> en reparación, <?=$location['other']?> otros">
      <?php foreach (['operational','damaged','repair','other'] as $segment): ?>
       <?php if ((int)$location[$segment] > 0): ?><span class="location-segment <?=$segment?>" style="width:<?=((int)$location[$segment]/$total)*100?>%" title="<?=number_format((int)$location[$segment])?>"></span><?php endif; ?>
      <?php endforeach; ?>
     </div>
     <div class="location-total"><?=number_format((int)$location['total'])?></div>
     <div class="location-breakdown">
      <span>Operativos: <strong><?=number_format((int)$location['operational'])?></strong></span>
      <span>Dañados: <strong><?=number_format((int)$location['damaged'])?></strong></span>
      <span>Reparación: <strong><?=number_format((int)$location['repair'])?></strong></span>
      <?php if ((int)$location['other'] > 0): ?><span>Otros: <strong><?=number_format((int)$location['other'])?></strong></span><?php endif; ?>
     </div>
    </div>
   <?php endforeach; if (count($locationSummary) > 5): ?>
    <button type="button" class="btn btn-sm btn-outline-secondary mt-3" data-location-toggle="state" aria-expanded="false">Ver todas las ubicaciones (<?=count($locationSummary)?>)</button>
   <?php endif; endif; ?>
   <p class="text-muted small mt-3 mb-0">Solo aparecen ubicaciones con activos que cumplen los filtros seleccionados. Operativos agrupa LIBRE, ASIGNADO, PRÉSTAMO y RESERVADO; reparación agrupa REPARACIÓN Sistemas y REPARACIÓN Proveedor.</p>
  </div>
 </div>
 <div class="row g-3 mb-3">
  <div class="col-xl-6"><section class="analysis-card"><div class="analysis-head">Antigüedad de equipos por ubicación</div><div class="analysis-body">
   <?php if ($locationAgeSummary === []): ?><p class="text-muted small">Sin equipos para los filtros seleccionados.</p><?php else: ?>
    <div class="table-responsive">
     <table class="table table-sm table-striped table-hover align-middle mb-0">
      <thead><tr><th>Ubicación</th><th class="text-center">3 años</th><th class="text-center">4 años</th><th class="text-center">5 años</th><th class="text-center">6 años</th><th class="text-center">7+ años</th></tr></thead>
      <tbody>
       <?php foreach ($locationAgeSummary as $i => $location): ?>
        <tr<?= $i >= 5 ? ' hidden data-location-extra="age"' : '' ?>>
         <th scope="row"><?=hhReportEscape($location['name'])?></th>
         <td class="text-center"><?=number_format($location['buckets']['3'])?></td>
         <td class="text-center"><?=number_format($location['buckets']['4'])?></td>
         <td class="text-center"><?=number_format($location['buckets']['5'])?></td>
         <td class="text-center"><?=number_format($location['buckets']['6'])?></td>
         <td class="text-center"><?=number_format($location['buckets']['7_plus'])?></td>
        </tr>
       <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-bold"><th>Cantidad de equipos</th><td class="text-center"><?=number_format($locationAgeTotals['3'])?></td><td class="text-center"><?=number_format($locationAgeTotals['4'])?></td><td class="text-center"><?=number_format($locationAgeTotals['5'])?></td><td class="text-center"><?=number_format($locationAgeTotals['6'])?></td><td class="text-center"><?=number_format($locationAgeTotals['7_plus'])?></td></tr></tfoot>
     </table>
    </div>
    <?php if (count($locationAgeSummary) > 5): ?><button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-location-toggle="age" aria-expanded="false">Ver todas las ubicaciones (<?=count($locationAgeSummary)?>)</button><?php endif; ?>
   <?php endif; ?>
   <p class="text-muted small mt-2 mb-0">Cada columna cuenta equipos por años completos desde la fecha de compra: 3 años significa desde 3 hasta menos de 4; 7+ incluye 7 años o más. No se incluyen activos sin fecha de compra. Se aplican los filtros seleccionados.</p>
  </div></section></div>
  <div class="col-xl-6"><section class="analysis-card"><div class="analysis-head">Ubicaciones con más reparaciones aprobadas</div><div class="analysis-body">
   <?php if ($locationRepairSummary === []): ?><p class="text-muted small">Sin datos de reparaciones para estos filtros.</p><?php else: $maxLocationRepairs = max(1, ...array_map(static fn(array $item): int => (int)$item['repairs'], $locationRepairSummary)); foreach ($locationRepairSummary as $i => $location): ?>
    <div class="location-ranking-row"<?= $i >= 5 ? ' hidden data-location-extra="repairs"' : '' ?>>
     <div class="d-flex justify-content-between gap-2"><span><?=($i + 1)?>. <strong><?=hhReportEscape($location['name'])?></strong> <span class="text-muted">· <?=$location['assets_repaired']?> equipos de <?=$location['total']?></span></span><strong><?=number_format($location['repairs'])?></strong></div>
     <div class="metric-track mt-1 mb-2"><div class="metric-fill danger" style="width:<?=((int)$location['repairs']/$maxLocationRepairs)*100?>%"></div></div>
    </div>
   <?php endforeach; if (count($locationRepairSummary) > 5): ?>
    <button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-location-toggle="repairs" aria-expanded="false">Ver todas las ubicaciones (<?=count($locationRepairSummary)?>)</button>
   <?php endif; endif; ?>
   <p class="text-muted small mt-2 mb-0">Cuenta cotizaciones aprobadas asociadas a tickets de reparación. Se agrupan por ubicación actual del activo, que puede ser distinta del área donde ocurrió la falla. Solo considera los activos filtrados.</p>
  </div></section></div>
 </div>
<div class="row g-3 mb-3">
  <div class="col-xl-4"><section class="analysis-card"><div class="analysis-head">Antigüedad del inventario</div><div class="analysis-body">
   <?php foreach($ageBuckets as $label=>$value): $width=($value/$maxAgeBucket)*100; ?><div class="metric-row"><span><?=hhReportEscape($label)?></span><div class="metric-track"><div class="metric-fill <?=$label==='7+ años'?'danger':($label==='5–6 años'?'warning':'')?>" style="width:<?=$width?>%"></div></div><strong class="text-end"><?=$value?></strong></div><?php endforeach; ?>
   <p class="text-muted small mt-3 mb-0">Calculado desde la fecha de compra registrada en GLPI.</p>
  </div></section></div>
  <div class="col-xl-4"><section class="analysis-card"><div class="analysis-head">Estado de garantía</div><div class="analysis-body">
   <?php foreach($warrantyBuckets as $label=>$value): $width=($value/$maxWarrantyBucket)*100; ?><div class="metric-row"><span><?=hhReportEscape($label)?></span><div class="metric-track"><div class="metric-fill <?=$label==='Vencida'?'danger':($label==='Vigente'?'success':'')?>" style="width:<?=$width?>%"></div></div><strong class="text-end"><?=$value?></strong></div><?php endforeach; ?>
   <p class="text-muted small mt-3 mb-0">Según fecha final de garantía de la ficha financiera.</p>
  </div></section></div>
  <div class="col-xl-4"><section class="analysis-card"><div class="analysis-head">Modelos con más reparaciones</div><div class="analysis-body">
   <?php if($modelRepairs===[]): ?><p class="text-muted small">Sin datos para este filtro.</p><?php else: foreach($modelRepairs as $i=>$model): ?><div class="rank-row"><span><?=($i+1)?>. <?=hhReportEscape($model['model'])?></span><strong><?=$model['repairs']?></strong></div><?php endforeach; endif; ?>
  </div></section></div>
 </div>
 <div class="row g-3 mb-3">
  <div class="col-xl-7"><section class="analysis-card"><div class="analysis-head">Activos con mayor historial de reparaciones</div><div class="analysis-body">
   <?php if($mostRepairedAssets===[]): ?><p class="text-muted small">No hay activos reparados en el inventario filtrado.</p><?php else: foreach($mostRepairedAssets as $i=>$asset): ?><div class="rank-row"><span><?=($i+1)?>. <strong><?=hhReportEscape($asset['name'])?></strong><span class="text-muted"> · <?=hhReportEscape($asset['model_name'])?></span></span><strong><?=$asset['repair_count']?> repar.</strong></div><?php endforeach; endif; ?>
  </div></section></div>
  <div class="col-xl-5"><section class="analysis-card"><div class="analysis-head">Alertas para evaluación de renovación</div><div class="analysis-body">
   <div class="d-flex justify-content-between mb-2"><span>Antigüedad ≥ 5 años</span><strong><?=$assetsFiveYearsOrOlder?></strong></div>
   <div class="progress mb-3" style="height:12px"><div class="progress-bar bg-warning" style="width:<?=$totalAssets>0?min(100,$assetsFiveYearsOrOlder/$totalAssets*100):0?>%"></div></div>
   <div class="d-flex justify-content-between mb-2"><span>Garantía vencida</span><strong><?=$warrantyBuckets['Vencida']?></strong></div>
   <div class="progress mb-3" style="height:12px"><div class="progress-bar bg-danger" style="width:<?=$totalAssets>0?min(100,$warrantyBuckets['Vencida']/$totalAssets*100):0?>%"></div></div>
   <div class="d-flex justify-content-between mb-2"><span>Dos o más reparaciones</span><strong><?=count(array_filter($inventory,static fn(array $a):bool=>(int)$a['repair_count']>=2))?></strong></div>
   <p class="text-muted small mt-3 mb-0">Indicadores para priorizar revisión técnica; no ordenan reemplazos automáticamente.</p>
  </div></section></div>
 </div>

 <div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center"><h3 class="card-title mb-0">Reparaciones finalizadas por mes</h3><span class="text-muted small"><?=$year?></span></div>
  <div class="card-body">
   <div class="d-flex gap-4 mb-2"><div><div class="text-muted small">Retornos confirmados</div><strong><?=number_format(array_sum($monthlyRepairs))?></strong></div><div><div class="text-muted small">Promedio mensual</div><strong><?=number_format(array_sum($monthlyRepairs)/12,1)?></strong></div></div>
   <div class="repair-month-bars"><?php foreach($monthlyRepairs as $i=>$count): $height=($count/$maxMonthlyRepairs)*112; ?><div class="repair-month-col" title="<?=$count?> reparaciones"><strong class="small"><?=$count?></strong><div class="repair-month-bar" style="height:<?=$height?>px"></div><span class="repair-month-label"><?=$labels[$i]?></span></div><?php endforeach; ?></div>
   <p class="text-muted small mb-0 mt-2">Se cuentan cotizaciones aprobadas con fecha de retorno registrada, agrupadas por mes de retorno.</p>
  </div>
 </div>
 <div class="card mt-3">
  <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><h3 class="card-title mb-0">Inventario completo</h3><span class="text-muted small"><?=number_format($totalAssets)?> activos</span></div>
  <div class="hh-table-toolbar hh-no-print"><span class="hh-table-hint">La tabla se mantiene oculta para facilitar la lectura del dashboard. Ábrela cuando necesites revisar el detalle.</span><button class="btn btn-outline-primary btn-sm hh-section-toggle" type="button" id="hh-toggle-inventory" aria-expanded="false" aria-controls="hh-inventory-content"><span id="hh-toggle-inventory-icon">＋</span><span id="hh-toggle-inventory-label">Visualizar inventario</span></button></div>
  <div id="hh-inventory-content" hidden><div class="hh-scroll-top hh-no-print" id="hh-inventory-scroll-top" aria-label="Desplazamiento horizontal de inventario"><div class="hh-scroll-top-inner" id="hh-inventory-scroll-inner"></div></div>
  <div class="table-responsive hh-touch-scroll" id="hh-inventory-scroll"><table class="table table-hover table-striped mb-0"><thead><tr><th>Tipo elemento GLPI</th><th>Tipo activo</th><th>Modelo</th><th>Activo</th><th>Activo fijo</th><th>Serie</th><th>Fabricante</th><th>Compra</th><th>Antigüedad</th><th>Fin garantía</th><th>Tipo de contrato</th><th>Estado actual</th><th>Guía proveedor</th><th class="text-end">Cotiz. aprobadas</th><th class="text-end">Retornos</th><th class="text-end">Repuestos (unid.)</th><th>Último retorno</th><?php if ($isHandheldView): ?><th class="text-end">Puntos aprobados</th><?php endif; ?></tr></thead><tbody>
  <?php foreach($inventory as $asset): ?><tr><td><?=hhReportEscape($asset['type_name'])?></td><td><?=hhReportEscape($asset['subtype_name'])?></td><td><?=hhReportEscape($asset['model_name'])?></td><td><?=hhReportEscape($asset['name'])?></td><td><?=hhReportEscape($asset['otherserial'])?></td><td><?=hhReportEscape($asset['serial'])?></td><td><?=hhReportEscape($asset['manufacturer'])?></td><td><?=hhReportEscape($asset['purchase_date'])?></td><td><?=hhReportEscape($asset['age_label'])?></td><td><?=hhReportEscape($asset['warranty_end'])?></td><td><?=hhReportEscape((string)($asset['contract_type'] ?? 'Sin contrato'))?></td><td><?=hhReportEscape((string)($asset['status_name'] ?? 'Sin estado'))?></td><td><?=hhReportEscape($asset['active_repair_guide'])?></td><td class="text-end"><?=number_format((int)$asset['approved_quote_count'])?></td><td class="text-end"><?=number_format((int)$asset['completed_repairs'])?></td><td class="text-end"><?=number_format((float)$asset['parts_units'],2)?></td><td><?=hhReportEscape($asset['last_returned_at'])?></td><?php if ($isHandheldView): ?><td class="text-end"><?=number_format((float)$asset['points_consumed'],2)?></td><?php endif; ?></tr><?php endforeach; ?>
  <?php if($inventory===[]): ?><tr><td colspan="18" class="text-center text-muted p-4">No se encontraron activos para los filtros seleccionados.</td></tr><?php endif; ?>
  </tbody></table></div></div>
 </div>
 <?php if ($isHandheldView): ?>
  <div class="card mt-3"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><h3 class="card-title mb-0">Repuestos registrados en reparaciones con retorno confirmado</h3><span class="text-muted small"><?=number_format(count($partHistory))?> líneas</span></div><div class="hh-table-toolbar hh-no-print"><span class="hh-table-hint">Detalle de repuestos instalados según retornos confirmados.</span><button class="btn btn-outline-primary btn-sm hh-section-toggle" type="button" id="hh-toggle-parts" aria-expanded="false" aria-controls="hh-parts-content"><span id="hh-toggle-parts-icon">＋</span><span id="hh-toggle-parts-label">Visualizar repuestos</span></button></div><div id="hh-parts-content" hidden><div class="hh-scroll-top hh-no-print" id="hh-parts-scroll-top" aria-label="Desplazamiento horizontal de repuestos"><div class="hh-scroll-top-inner" id="hh-parts-scroll-inner"></div></div><div class="table-responsive hh-touch-scroll" id="hh-parts-scroll"><table class="table table-hover table-striped mb-0"><thead><tr><th>Activo</th><th>Cotización</th><th>Fecha retorno</th><th>Código</th><th>Repuesto</th><th class="text-end">Cantidad</th><th class="text-end">Puntos</th></tr></thead><tbody><?php foreach($partHistory as $line): $assetLabel=$line['itemtype'].' #'.$line['items_id']; foreach($inventory as $candidate){if($candidate['itemtype']===$line['itemtype']&&(int)$candidate['id']===(int)$line['items_id']){$assetLabel=$candidate['name'];break;}} ?><tr><td><?=hhReportEscape($assetLabel)?></td><td><?=hhReportEscape($line['quote_name'])?></td><td><?=hhReportEscape($line['returned_at'])?></td><td><?=hhReportEscape($line['code'])?></td><td><?=hhReportEscape($line['description'])?></td><td class="text-end"><?=number_format((float)$line['quantity'],2)?></td><td class="text-end"><?=number_format((float)$line['points'],2)?></td></tr><?php endforeach; ?><?php if($partHistory===[]): ?><tr><td colspan="7" class="text-center text-muted p-4">Todavía no hay repuestos asociados a reparaciones aprobadas con fecha de retorno registrada.</td></tr><?php endif; ?></tbody></table></div></div></div>
 
  <?php endif; ?>
  <div class="alert alert-info mt-3 mb-0"><strong>Criterio de ejecución:</strong> una cotización aprobada se considera reparación con retorno confirmado solo cuando tiene fecha de retorno registrada. Los repuestos se contabilizan desde el detalle de esa cotización; los borradores, rechazados y aprobados sin retorno no se presentan como piezas instaladas. El libro Excel incluye hojas separadas de inventario, resumen mensual, repuestos y filtros aplicados. También está disponible la exportación CSV y la impresión del informe en PDF desde el navegador.</div>
<script>
(function(){
 document.querySelectorAll('[data-location-toggle]').forEach(button=>{
  button.addEventListener('click',()=>{
   const key=button.getAttribute('data-location-toggle');
   const rows=document.querySelectorAll('[data-location-extra="'+key+'"]');
   const opening=button.getAttribute('aria-expanded')!=='true';
   rows.forEach(row=>{row.hidden=!opening;});
   button.setAttribute('aria-expanded',opening?'true':'false');
   button.textContent=opening?'Mostrar solo top 5':'Ver todas las ubicaciones ('+(rows.length+5)+')';
  });
 });
 const toggleSection=(buttonId,contentId,labelId,iconId,openText,closeText)=>{
  const button=document.getElementById(buttonId),content=document.getElementById(contentId);if(!button||!content)return;
  button.addEventListener('click',()=>{const opening=content.hidden;content.hidden=!opening;button.setAttribute('aria-expanded',opening?'true':'false');document.getElementById(labelId).textContent=opening?closeText:openText;document.getElementById(iconId).textContent=opening?'−':'＋';if(opening)content.querySelectorAll('.hh-touch-scroll').forEach(el=>el.dispatchEvent(new Event('hh:refresh-scroll')));});
 };
 toggleSection('hh-toggle-inventory','hh-inventory-content','hh-toggle-inventory-label','hh-toggle-inventory-icon','Visualizar inventario','Ocultar inventario');
 toggleSection('hh-toggle-parts','hh-parts-content','hh-toggle-parts-label','hh-toggle-parts-icon','Visualizar repuestos','Ocultar repuestos');
 const connectScroll=(topId,innerId,tableId)=>{
  const top=document.getElementById(topId),inner=document.getElementById(innerId),table=document.getElementById(tableId);
  if(!top||!inner||!table)return;
  let syncing=false,touchX=0,touchY=0,startScroll=0,horizontalTouch=false;
  const refresh=()=>{inner.style.width=Math.max(table.scrollWidth,table.clientWidth)+'px';top.scrollLeft=table.scrollLeft;};
  const sync=(source,target)=>{if(syncing)return;syncing=true;target.scrollLeft=source.scrollLeft;syncing=false;};
  top.addEventListener('scroll',()=>sync(top,table),{passive:true});
  table.addEventListener('scroll',()=>sync(table,top),{passive:true});
  // Trackpads emit horizontal wheel deltas; Shift+wheel is supported as a fallback.
  table.addEventListener('wheel',event=>{
   const horizontal=Math.abs(event.deltaX)>0?event.deltaX:(event.shiftKey?event.deltaY:0);
   if(horizontal!==0&&table.scrollWidth>table.clientWidth){table.scrollLeft+=horizontal;event.preventDefault();}
  },{passive:false});
  // Some touch drivers do not start native horizontal panning on nested tables.
  // Keep vertical page scrolling native, and handle only a clearly horizontal finger gesture.
  table.addEventListener('touchstart',event=>{
   if(!event.touches||event.touches.length!==1)return;
   touchX=event.touches[0].clientX;touchY=event.touches[0].clientY;startScroll=table.scrollLeft;horizontalTouch=false;
  },{passive:true});
  table.addEventListener('touchmove',event=>{
   if(!event.touches||event.touches.length!==1)return;
   const dx=event.touches[0].clientX-touchX,dy=event.touches[0].clientY-touchY;
   if(!horizontalTouch&&Math.abs(dx)>10&&Math.abs(dx)>Math.abs(dy)*1.15)horizontalTouch=true;
   if(horizontalTouch&&table.scrollWidth>table.clientWidth){event.preventDefault();table.scrollLeft=startScroll-dx;}
  },{passive:false});
  table.addEventListener('touchend',()=>{horizontalTouch=false;},{passive:true});
  table.addEventListener('hh:refresh-scroll',refresh);
  window.addEventListener('resize',refresh,{passive:true});
  if(window.ResizeObserver)new ResizeObserver(refresh).observe(table);
  refresh();
 };
 connectScroll('hh-inventory-scroll-top','hh-inventory-scroll-inner','hh-inventory-scroll');
 connectScroll('hh-parts-scroll-top','hh-parts-scroll-inner','hh-parts-scroll');
})();
</script>
</div>
<?php Html::footer(); ?>
