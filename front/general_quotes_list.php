<?php
declare(strict_types=1);

use GlpiPlugin\\Hh\\AssetTypeRegistry;
use GlpiPlugin\\Hh\\Dashboard;
use GlpiPlugin\\Hh\\Rights;

include('../../../inc/includes.php');

Session::checkLoginUser();
Rights::require(Rights::READ);
global $DB;

$view = (string) ($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'history'], true)) {
    $view = 'all';
}
$search = trim((string) ($_GET['q'] ?? ''));
$itemtypeFilter = trim((string) ($_GET['itemtype'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$supplierFilter = max(0, (int) ($_GET['suppliers_id'] ?? 0));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$assetTypes = AssetTypeRegistry::getItemtypes();
$suppliers = [];
foreach ($DB->request([
    'SELECT' => ['id', 'name'],
    'FROM' => 'glpi_suppliers',
    'WHERE' => ['is_deleted' => 0],
    'ORDER' => ['name'],
]) as $supplier) {
    $suppliers[(int) $supplier['id']] = (string) $supplier['name'];
}

$rows = [];
foreach ($DB->request([
    'SELECT' => '*',
    'FROM' => 'glpi_plugin_hh_general_quotes',
    'ORDER' => ['date_creation DESC', 'id DESC'],
]) as $quote) {
    $status = (string) ($quote['status'] ?? '');
    if ($view === 'history' && !in_array($status, ['approved', 'selected', 'rejected', 'cancelled'], true)) {
        continue;
    }
    if ($view === 'all' && in_array($status, ['rejected', 'cancelled'], true)) {
        // Rejected/cancelled records remain accessible from the history view.
        continue;
    }
    $type = (string) ($quote['itemtype'] ?? '');
    if (!in_array($type, $assetTypes, true) || !class_exists($type)) {
        continue;
    }
    if ($itemtypeFilter !== '' && $type !== $itemtypeFilter) {
        continue;
    }
    if ($statusFilter !== '' && $status !== $statusFilter) {
        continue;
    }
    if ($supplierFilter > 0 && (int) ($quote['suppliers_id'] ?? 0) !== $supplierFilter) {
        continue;
    }
    $quoteDate = (string) ($quote['quote_date'] ?? '');
    if ($dateFrom !== '' && $quoteDate < $dateFrom) {
        continue;
    }
    if ($dateTo !== '' && $quoteDate > $dateTo) {
        continue;
    }

    $asset = new $type();
    $assetName = $type . ' #' . (int) $quote['items_id'];
    if ($asset->getFromDB((int) $quote['items_id']) && $asset->can((int) $quote['items_id'], READ)) {
        $assetName = (string) ($asset->fields['name'] ?? $assetName);
        if ($type === 'Phone') {
            $phoneTypeId = (int) ($asset->fields['phonetypes_id'] ?? 0);
            $phoneTypeName = '';
            foreach ($DB->request([
                'SELECT' => ['name'],
                'FROM' => 'glpi_phonetypes',
                'WHERE' => ['id' => $phoneTypeId],
                'LIMIT' => 1,
            ]) as $phoneType) {
                $phoneTypeName = (string) $phoneType['name'];
            }
            if (mb_strtolower((string) preg_replace('/[\\s_-]+/u', '', trim($phoneTypeName))) === 'handheld') {
                continue;
            }
        }
    } else {
        continue;
    }

    $supplierName = (string) ($quote['supplier_name_snapshot'] ?? '');
    $haystack = mb_strtolower(implode(' ', [
        $assetName,
        $type,
        $supplierName,
        (string) ($quote['quote_number'] ?? ''),
        (string) ($quote['description'] ?? ''),
        (string) ($quote['status'] ?? ''),
    ]));
    if ($search !== '' && !str_contains($haystack, mb_strtolower($search))) {
        continue;
    }
    $quote['_asset_name'] = $assetName;
    $quote['_supplier_name'] = $supplierName !== '' ? $supplierName : ($suppliers[(int) ($quote['suppliers_id'] ?? 0)] ?? 'Proveedor no disponible');
    $rows[] = $quote;
}

$stats = ['total' => count($rows), 'draft' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];
foreach ($rows as $row) {
    $key = (string) ($row['status'] ?? '');
    if (isset($stats[$key])) {
        $stats[$key]++;
    } elseif ($key === 'selected') {
        $stats['approved']++;
    }
}

$limit = max(1, (int) ($_SESSION['glpilist_limit'] ?? 20));
$total = count($rows);
$start = max(0, (int) ($_GET['start'] ?? 0));
$start = $total > 0 ? (int) (floor($start / $limit) * $limit) : 0;
$pageRows = array_slice($rows, $start, $limit);
$params = [
    'view' => $view,
    'q' => $search,
    'itemtype' => $itemtypeFilter,
    'status' => $statusFilter,
    'suppliers_id' => $supplierFilter ?: '',
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];
$queryString = http_build_query(array_filter($params, static fn($value) => $value !== ''));
$target = '/plugins/hh/front/general_quotes_list.php?' . $queryString;
$title = $view === 'history' ? 'Historial de cotizaciones generales' : 'Cotizaciones generales';

Html::header($title, $_SERVER['PHP_SELF'], 'plugins', Dashboard::class);
?>
<div class="container-fluid">
 <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div><h2 class="mb-1"><?= $e($title) ?></h2><div class="text-muted">Cotizaciones de activos que no utilizan el flujo especializado Hand Held.</div></div>
  <a class="btn btn-outline-secondary" href="/plugins/hh/front/index.php">Volver a HH</a>
 </div>
 <div class="row g-2 mb-3">
  <div class="col-6 col-lg-3"><div class="card card-body"><div class="text-muted small">Cotizaciones</div><strong class="fs-3"><?= (int) $stats['total'] ?></strong></div></div>
  <div class="col-6 col-lg-3"><div class="card card-body"><div class="text-muted small">Borradores</div><strong class="fs-3"><?= (int) $stats['draft'] ?></strong></div></div>
  <div class="col-6 col-lg-3"><div class="card card-body"><div class="text-muted small">Pendientes</div><strong class="fs-3"><?= (int) $stats['pending'] ?></strong></div></div>
  <div class="col-6 col-lg-3"><div class="card card-body"><div class="text-muted small">Aprobadas</div><strong class="fs-3"><?= (int) $stats['approved'] ?></strong></div></div>
 </div>
 <div class="card mb-3">
  <div class="card-header"><strong>Filtros de búsqueda</strong></div>
  <div class="card-body">
   <form method="get" class="row g-2 align-items-end">
    <input type="hidden" name="view" value="<?= $e($view) ?>">
    <div class="col-md-3"><label class="form-label">Buscar</label><input class="form-control" name="q" value="<?= $e($search) ?>" placeholder="Activo, proveedor, número o descripción"></div>
    <div class="col-md-2"><label class="form-label">Tipo de activo GLPI</label><select class="form-select" name="itemtype"><option value="">Todos</option><?php foreach ($assetTypes as $type): ?><option value="<?= $e($type) ?>" <?= $itemtypeFilter === $type ? 'selected' : '' ?>><?= $e($type::getTypeName(1)) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label">Estado</label><select class="form-select" name="status"><option value="">Todos</option><?php foreach (['draft'=>'Borrador','pending'=>'Pendiente','approved'=>'Aprobada','selected'=>'Seleccionada','rejected'=>'Rechazada','cancelled'=>'Cancelada'] as $key=>$label): ?><option value="<?= $e($key) ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label">Proveedor</label><select class="form-select" name="suppliers_id"><option value="">Todos</option><?php foreach ($suppliers as $id=>$name): ?><option value="<?= (int) $id ?>" <?= $supplierFilter === $id ? 'selected' : '' ?>><?= $e($name) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-1"><label class="form-label">Desde</label><input class="form-control" type="date" name="date_from" value="<?= $e($dateFrom) ?>"></div>
    <div class="col-md-1"><label class="form-label">Hasta</label><input class="form-control" type="date" name="date_to" value="<?= $e($dateTo) ?>"></div>
    <div class="col-md-1"><button class="btn btn-primary w-100" type="submit">Filtrar</button></div>
   </form>
  </div>
 </div>
 <div class="card">
  <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
   <strong><?= $view === 'history' ? 'Cotizaciones finalizadas' : 'Todas las cotizaciones generales' ?></strong>
   <div class="btn-group"><a class="btn btn-sm <?= $view === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>" href="/plugins/hh/front/general_quotes_list.php">Cotizaciones</a><a class="btn btn-sm <?= $view === 'history' ? 'btn-primary' : 'btn-outline-primary' ?>" href="/plugins/hh/front/general_quotes_list.php?view=history">Historial</a></div>
  </div>
  <div class="table-responsive">
   <table class="table table-hover table-striped mb-0">
    <thead><tr><th>Fecha</th><th>Activo</th><th>Tipo</th><th>Proveedor</th><th>N.º cotización</th><th>Descripción</th><th class="text-end">Total</th><th>Estado</th><th>Acción</th></tr></thead>
    <tbody>
    <?php foreach ($pageRows as $quote): $assetUrl = '/plugins/hh/front/general_quotes.php?itemtype=' . rawurlencode((string) $quote['itemtype']) . '&items_id=' . (int) $quote['items_id'] . '&view=' . ($view === 'history' ? 'history' : 'all'); ?>
     <tr><td><?= $e($quote['quote_date']) ?></td><td><?= $e($quote['_asset_name']) ?><div class="text-muted small"><?= $e($quote['itemtype']) ?> #<?= (int) $quote['items_id'] ?></div></td><td><?= $e(call_user_func([$quote['itemtype'], 'getTypeName'], 1)) ?></td><td><?= $e($quote['_supplier_name']) ?></td><td><?= $e($quote['quote_number'] ?: '—') ?></td><td><?= $e($quote['description']) ?></td><td class="text-end"><?= $e($quote['currency']) ?> <?= number_format((float) $quote['total_amount'], 2) ?></td><td><span class="badge bg-secondary"><?= $e(strtoupper((string) $quote['status'])) ?></span></td><td><a class="btn btn-sm btn-primary" href="<?= $e($assetUrl) ?>">Revisar / abrir</a></td></tr>
    <?php endforeach; ?>
    <?php if ($pageRows === []): ?><tr><td colspan="9" class="text-center text-muted p-4">No se encontraron cotizaciones con los filtros seleccionados.</td></tr><?php endif; ?>
    </tbody>
   </table>
  </div>
  <div class="card-footer d-flex justify-content-between align-items-center flex-wrap gap-2"><span class="text-muted small">Mostrando <?= $total > 0 ? $start + 1 : 0 ?>–<?= min($start + $limit, $total) ?> de <?= $total ?> cotizaciones</span><?php Html::printPager($start, $total, $target); ?></div>
 </div>
</div>
<?php Html::footer(); ?>
