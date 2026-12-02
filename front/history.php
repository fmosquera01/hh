<?php
declare(strict_types=1);
use GlpiPlugin\Hh\Dashboard;
use GlpiPlugin\Hh\Rights;
use GlpiPlugin\Hh\Reports;
use GlpiPlugin\Hh\RepairWorkflow;
include('../../../inc/includes.php');
Session::checkLoginUser();
global $DB, $CFG_GLPI;
$embedded = (($_GET['embedded'] ?? '') === '1');
$itemtype = (string)($_GET['itemtype'] ?? '');
$itemsId = (int)($_GET['items_id'] ?? 0);
$allowed = array_fill_keys($CFG_GLPI['asset_types'] ?? ['Computer', 'Phone'], true);
if ($embedded && (!isset($allowed[$itemtype]) || $itemsId < 1)) { $itemtype = ''; $itemsId = 0; }
if ($embedded && isset($allowed[$itemtype]) && $itemsId > 0) {
    $isHandheldContext = false;
    if ($itemtype === 'Phone') {
        $phoneTypeId = 0;
        foreach ($DB->request(['SELECT' => ['phonetypes_id'], 'FROM' => 'glpi_phones', 'WHERE' => ['id' => $itemsId, 'is_deleted' => 0], 'LIMIT' => 1]) as $phoneRow) {
            $phoneTypeId = (int) ($phoneRow['phonetypes_id'] ?? 0);
            break;
        }
        $isHandheldContext = RepairWorkflow::normalize(Reports::dropdownName('glpi_phonetypes', $phoneTypeId)) === 'handheld';
    }
    if (!$isHandheldContext) {
        $_REQUEST['itemtype'] = $itemtype;
        $_REQUEST['items_id'] = $itemsId;
        $_REQUEST['embedded'] = 1;
        $_GET['view'] = 'history';
        require __DIR__ . '/general_quotes.php';
        exit;
    }
}
Rights::require(Rights::READ);

function hhHistoryEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hhHistoryRows(string $table, array $where = [], array $order = []): array {
    global $DB; $params = ['SELECT' => ['*'], 'FROM' => $table];
    if ($where !== []) $params['WHERE'] = $where;
    if ($order !== []) $params['ORDER'] = $order;
    $result = []; foreach ($DB->request($params) as $row) $result[] = $row; return $result;
}
function hhHistoryAsset(string $type, int $id): string {
    global $DB;
    $tables = ['Computer' => 'glpi_computers', 'Phone' => 'glpi_phones'];
    if (!isset($tables[$type]) || $id < 1 || !class_exists($type) || !property_exists($type, 'rightname') || !Session::haveRight($type::$rightname, READ)) return 'Activo no disponible';
    $where = ['id' => $id, 'is_deleted' => 0];
    if ($DB->fieldExists($tables[$type], 'entities_id')) $where['entities_id'] = Session::getActiveEntities();
    foreach (hhHistoryRows($tables[$type], $where) as $a) {
        $v = trim((string)($a['name'] ?? ''));
        if (($a['otherserial'] ?? '') !== '') $v .= ($v !== '' ? ' | ' : '') . 'Activo fijo: ' . $a['otherserial'];
        if (($a['serial'] ?? '') !== '') $v .= ($v !== '' ? ' | ' : '') . 'Serie: ' . $a['serial'];
        return $v !== '' ? $v : $type . ' #' . $id;
    }
    return 'Activo no disponible';
}
function hhHistoryTicketReturnDate(int $ticketId): string {
    if ($ticketId < 1) return '';
    foreach (hhHistoryRows('glpi_plugin_fields_ticketreparacions', [
        'items_id' => $ticketId,
        'itemtype' => 'Ticket',
        'plugin_fields_containers_id' => 1,
    ]) as $fields) {
        $value = trim((string)($fields['fecharecepcionguiafield'] ?? ''));
        if ($value !== '' && !str_starts_with($value, '0000-00-00')) return $value;
    }
    return '';
}
function hhHistoryStatus(string $s): string { return ['draft'=>'Borrador','approved'=>'Aprobada','rejected'=>'Rechazada'][$s] ?? $s; }
function hhHistoryDate($v): string { $s = trim((string)$v); if ($s === '' || str_starts_with($s, '0000-00-00')) return '—'; try { return (new DateTimeImmutable($s))->format('d/m/Y H:i'); } catch (Throwable $e) { return $s; } }

$statuses = ['approved'=>'Aprobada','rejected'=>'Rechazada'];
$status = (string)($_GET['status'] ?? '');
$search = trim((string)($_GET['q'] ?? ''));
$viewId = filter_var($_GET['view'] ?? 0, FILTER_VALIDATE_INT);
$view = null; $lines = []; $events = [];
if ($viewId !== false && $viewId > 0) {
    foreach (hhHistoryRows('glpi_plugin_hh_quotes', ['id'=>(int)$viewId]) as $r) { $view = $r; break; }
    if ($view && hhHistoryAsset((string)$view['itemtype'], (int)$view['items_id']) !== 'Activo no disponible'
        && (!$embedded || ((string)$view['itemtype'] === $itemtype && (int)$view['items_id'] === $itemsId))) {
        $ticketReturnDate = hhHistoryTicketReturnDate((int)($view['tickets_id'] ?? 0));
        if ($ticketReturnDate !== '') $view['returned_at'] = $ticketReturnDate;
        $lines = hhHistoryRows('glpi_plugin_hh_quotedetails', ['plugin_hh_quotes_id'=>(int)$viewId], ['id ASC']);
        $events = hhHistoryRows('glpi_plugin_hh_quotehistory', ['plugin_hh_quotes_id'=>(int)$viewId], ['date_creation ASC','id ASC']);
    } else { $view = null; }
}
$where = $embedded ? ['itemtype' => $itemtype, 'items_id' => $itemsId] : []; 
$where['status'] = ['approved', 'rejected'];
if ($status !== '' && in_array($status, ['approved', 'rejected'], true)) $where['status'] = $status;
$quotes = hhHistoryRows('glpi_plugin_hh_quotes', $where, ['date_mod DESC','id DESC']);
$quotes = array_values(array_filter($quotes, static fn(array $quote): bool =>
    hhHistoryAsset((string)($quote['itemtype'] ?? ''), (int)($quote['items_id'] ?? 0)) !== 'Activo no disponible'
));
if ($search !== '' && !$embedded) {
    $needle = mb_strtolower($search);
    $quotes = array_values(array_filter($quotes, static fn($q) =>
        str_contains(mb_strtolower((string)$q['name']), $needle)
        || str_contains(mb_strtolower((string)($q['supplier_name_snapshot'] ?? '')), $needle)
        || str_contains(mb_strtolower((string)($q['supplier_quote_number'] ?? '')), $needle)
    ));
}
// Cotizaciones aprobadas/rechazadas de activos que usan el flujo general.
$generalHistoryQuotes = [];
if (!$embedded) {
 foreach ($DB->request(['SELECT'=>'*','FROM'=>'glpi_plugin_hh_general_quotes','ORDER'=>['date_mod DESC','id DESC']]) as $generalQuote) {
  $quoteStatus=strtolower(trim((string)($generalQuote['status']??'')));
  if(!in_array($quoteStatus,['approved','rejected'],true)) continue;
  $generalQuote['status']=$quoteStatus;
  $type=(string)($generalQuote['itemtype']??''); $assetId=(int)($generalQuote['items_id']??0);
  if($assetId<1||!class_exists($type)) continue; $assetObject=new $type();
  if(!$assetObject->getFromDB($assetId)||!$assetObject->can($assetId,READ)) continue;
  if($type==='Phone'){ $phoneTypeId=(int)($assetObject->fields['phonetypes_id']??0); if(RepairWorkflow::normalize(Reports::dropdownName('glpi_phonetypes',$phoneTypeId))==='handheld') continue; }
  $assetName=trim((string)($assetObject->fields['name']??'')); $generalQuote['_asset_label']=($assetName!==''?$assetName:$type).' (#'.$assetId.')';
  if($search!==''){ $needle=mb_strtolower($search); $haystack=mb_strtolower(implode(' ',[(string)($generalQuote['quote_number']??''),(string)($generalQuote['supplier_name_snapshot']??''),(string)($generalQuote['description']??''),(string)$assetId,$generalQuote['_asset_label']])); if(!str_contains($haystack,$needle)) continue; }
  if($status!==''&&in_array($status,['approved','rejected'],true)&&$quoteStatus!==$status) continue;
  $generalHistoryQuotes[]=$generalQuote;
 }
}

if (!$embedded) Html::header(__('Historial de reparaciones', 'hh'), $_SERVER['PHP_SELF'], 'plugins', Dashboard::class);
$base = '/plugins/hh/front/history.php' . ($embedded ? '?embedded=1&itemtype=' . rawurlencode($itemtype) . '&items_id=' . $itemsId : '');
?>
<style>
.hh-history{font-size:12px;line-height:1.35}.hh-history .card{border-radius:8px;margin-bottom:9px}.hh-history .card-header{padding:.55rem .8rem}.hh-history .card-body{padding:.65rem .8rem}.hh-history h2{font-size:16px;margin:0}.hh-history h3{font-size:13px;margin:6px 0 8px}.hh-history .form-label{font-size:11px;margin-bottom:3px}.hh-history .form-control,.hh-history .form-select{font-size:12px;min-height:29px;padding:4px 7px}.hh-history .table{font-size:11.5px;margin-bottom:0}.hh-history .table th,.hh-history .table td{padding:5px 7px;vertical-align:middle}.hh-history .badge{font-size:10px}.hh-history .meta{display:flex;flex-wrap:wrap;align-items:baseline;gap:3px 14px;margin-bottom:10px!important}.hh-history .meta>div{display:inline-flex;align-items:baseline;gap:4px;border:0;border-bottom:1px solid var(--tblr-border-color,#e5e7eb);border-radius:0;padding:2px 0;overflow-wrap:anywhere;max-width:100%}.hh-history .meta small{display:inline;color:var(--tblr-muted,#667085);font-size:10px;white-space:nowrap}.hh-history .meta strong{font-size:11.5px;font-weight:600}.hh-history .meta>div:first-child{flex-basis:100%}
</style>
<div class="container-fluid hh-history">
 <div class="card">
  <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><h2><?= $embedded ? 'Historial del activo' : 'Historial de reparaciones' ?></h2><?php if ($view): ?><a class="btn btn-sm btn-outline-secondary" href="<?=hhHistoryEscape($base)?>">Volver</a><?php endif; ?></div>
  <div class="card-body">
  <?php if ($view): ?>
   <h3><?=hhHistoryEscape((string)$view['name'])?> · <?=hhHistoryEscape(hhHistoryStatus((string)$view['status']))?></h3>
   <div class="meta mb-3">
    <div><small>Activo</small><strong><?=hhHistoryEscape(hhHistoryAsset((string)$view['itemtype'],(int)$view['items_id']))?></strong></div>
    <div><small>Fecha</small><strong><?=hhHistoryEscape(hhHistoryDate($view['quote_date'] ?? ''))?></strong></div>
    <div><small>Proveedor</small><strong><?=hhHistoryEscape((string)($view['supplier_name_snapshot'] ?: 'No especificado'))?></strong></div>
    <div><small>N.º cotización proveedor</small><strong><?=hhHistoryEscape((string)($view['supplier_quote_number'] ?: '—'))?></strong></div>
    <div><small>Ticket GLPI</small><strong><?=!empty($view['tickets_id']) ? '#'.(int)$view['tickets_id'] : '—'?></strong></div>
    <div><small>Número de guía</small><strong><?=hhHistoryEscape((string)($view['guide_number'] ?: '—'))?></strong></div>
    <div><small>Envío a proveedor</small><strong><?=hhHistoryEscape(hhHistoryDate($view['sent_to_supplier_at'] ?? ''))?></strong></div>
    <div><small>Recepción proveedor</small><strong><?=hhHistoryEscape(hhHistoryDate($view['supplier_received_at'] ?? ''))?></strong></div>
    <div><small>Retorno a Songa</small><strong><?=hhHistoryEscape(hhHistoryDate($view['returned_at'] ?? ''))?></strong></div>
    <div><small>Tipo / prioridad</small><strong><?=hhHistoryEscape(['corrective'=>'Correctiva','preventive'=>'Preventiva','diagnostic'=>'Diagnóstico'][$view['repair_type']] ?? (string)$view['repair_type'])?> / <?=hhHistoryEscape(['low'=>'Baja','normal'=>'Normal','high'=>'Alta','urgent'=>'Urgente'][$view['priority']] ?? (string)$view['priority'])?></strong></div>
    <div><small>Total</small><strong><?=number_format((float)$view['total_points'],2)?> puntos · $<?=number_format((float)$view['total_amount_snapshot'],2)?></strong></div>
   </div>
   <?php if (trim((string)($view['observations'] ?? '')) !== ''): ?><p><strong>Diagnóstico / observaciones / decisión:</strong> <?=nl2br(hhHistoryEscape((string)$view['observations']))?></p><?php endif; ?>
   <h3>Repuestos y servicios</h3><div class="table-responsive mb-3"><table class="table table-sm table-striped table-bordered"><thead><tr><th>Código</th><th>Artículo</th><th>Cant.</th><th>Puntos/u.</th><th>Total puntos</th><th>Total USD</th><th>Garantía</th><th>Origen de pieza reutilizada</th></tr></thead><tbody>
   <?php if (!$lines): ?><tr><td colspan="8" class="text-center text-muted">Sin líneas de detalle.</td></tr><?php endif; ?>
   <?php foreach ($lines as $line): ?><tr><td><?=hhHistoryEscape((string)($line['code_snapshot'] ?? '—'))?></td><td><?=hhHistoryEscape((string)$line['description_snapshot'])?></td><td><?=number_format((float)$line['quantity'],2)?></td><td><?=number_format((float)$line['points_each'],2)?></td><td><?=number_format((float)$line['points_total'],2)?></td><td>$<?=number_format((float)$line['amount_snapshot'],2)?></td><td><?=!empty($line['is_warranty']) ? 'Sí' : 'No'?></td><td><?=!empty($line['source_itemtype']) && (int)($line['source_items_id'] ?? 0)>0 ? hhHistoryEscape(hhHistoryAsset((string)$line['source_itemtype'],(int)$line['source_items_id'])) : '—'?></td></tr><?php endforeach; ?>
   </tbody><tfoot><tr><th colspan="4" class="text-end">Total</th><th><?=number_format((float)$view['total_points'],2)?></th><th>$<?=number_format((float)$view['total_amount_snapshot'],2)?></th><th></th><th></th></tr></tfoot></table></div>
   <h3>Historial de estados</h3><div class="table-responsive"><table class="table table-sm table-striped table-bordered"><thead><tr><th>Fecha</th><th>Estado anterior</th><th>Estado nuevo</th><th>Usuario</th><th>Comentario</th></tr></thead><tbody>
   <?php if (!$events): ?><tr><td colspan="5" class="text-center text-muted">No hay eventos registrados.</td></tr><?php endif; ?>
   <?php foreach ($events as $event): $username=''; foreach (hhHistoryRows('glpi_users',['id'=>(int)$event['users_id']]) as $u) {$username=trim((string)($u['firstname'] ?? '').' '.(string)($u['realname'] ?? '')); if($username==='')$username=(string)($u['name'] ?? ''); break;} ?><tr><td><?=hhHistoryEscape(hhHistoryDate($event['date_creation']))?></td><td><?=hhHistoryEscape($event['old_status'] ? hhHistoryStatus((string)$event['old_status']) : '—')?></td><td><?=hhHistoryEscape(hhHistoryStatus((string)$event['new_status']))?></td><td><?=hhHistoryEscape($username !== '' ? $username : 'Usuario #'.(int)$event['users_id'])?></td><td><?=nl2br(hhHistoryEscape((string)($event['comment'] ?? '')))?></td></tr><?php endforeach; ?>
   </tbody></table></div>
  <?php else: ?>
   <?php if (!$embedded): ?><form method="get" class="row g-2 align-items-end mb-3"><div class="col-md-6"><label class="form-label">Buscar</label><input class="form-control" name="q" value="<?=hhHistoryEscape($search)?>" placeholder="Cotización, proveedor o diagnóstico"></div><div class="col-md-3"><label class="form-label">Estado</label><select class="form-select" name="status"><option value="">Todos</option><?php foreach($statuses as $k=>$v): ?><option value="<?=hhHistoryEscape($k)?>" <?=$status===$k?'selected':''?>><?=hhHistoryEscape($v)?></option><?php endforeach; ?></select></div><div class="col-md-3"><button class="btn btn-primary" type="submit">Filtrar</button> <a class="btn btn-outline-secondary" href="/plugins/hh/front/history.php">Limpiar</a></div></form><?php endif; ?>
   <div class="table-responsive"><table class="table table-sm table-striped table-hover"><thead><tr><th>Cotización</th><th>Fecha</th><th>Activo</th><th>Proveedor</th><th>Guía</th><th>Estado</th><th>Puntos</th><th>Total USD</th><th></th></tr></thead><tbody>
   <?php if (!$quotes): ?><tr><td colspan="9" class="text-center text-muted py-3">No hay cotizaciones que coincidan con los filtros.</td></tr><?php endif; ?>
   <?php foreach ($quotes as $quote): $s=(string)$quote['status']; $badge=$s==='approved'?'bg-success':($s==='rejected'?'bg-danger':'bg-secondary'); ?><tr><td><strong><?=hhHistoryEscape((string)$quote['name'])?></strong><br><small class="text-muted"><?=hhHistoryEscape(['corrective'=>'Correctiva','preventive'=>'Preventiva','diagnostic'=>'Diagnóstico'][$quote['repair_type']] ?? (string)$quote['repair_type'])?></small></td><td><?=hhHistoryEscape(hhHistoryDate($quote['quote_date'] ?? ''))?></td><td><?=hhHistoryEscape(hhHistoryAsset((string)$quote['itemtype'],(int)$quote['items_id']))?></td><td><?=hhHistoryEscape((string)($quote['supplier_name_snapshot'] ?: 'No especificado'))?></td><td><?=hhHistoryEscape((string)($quote['guide_number'] ?: '—'))?></td><td><span class="badge <?=$badge?>"><?=hhHistoryEscape(hhHistoryStatus($s))?></span></td><td><?=number_format((float)$quote['total_points'],2)?></td><td>$<?=number_format((float)$quote['total_amount_snapshot'],2)?></td><td><a class="btn btn-sm btn-outline-primary" href="<?=hhHistoryEscape($base . ($embedded ? '&' : '?') . 'view=' . (int)$quote['id'])?>">Ver detalle</a></td></tr><?php endforeach; ?>
   </tbody></table></div>
   <?php if (!$embedded): ?>
   <h3 class="mt-3">Historial · Otros activos</h3>
   <div class="table-responsive"><table class="table table-sm table-striped table-hover"><thead><tr><th>N.º cotización</th><th>Fecha</th><th>Activo</th><th>Proveedor</th><th>Descripción</th><th>Estado</th><th>Total</th><th></th></tr></thead><tbody>
   <?php if (!$generalHistoryQuotes): ?><tr><td colspan="8" class="text-center text-muted py-3">No hay cotizaciones aprobadas o rechazadas de otros activos.</td></tr><?php endif; ?>
   <?php foreach ($generalHistoryQuotes as $gq): ?><tr><td><strong><?=hhHistoryEscape((string)($gq['quote_number'] ?: ('COT-' . (int)$gq['id'])))?></strong></td><td><?=hhHistoryEscape(hhHistoryDate($gq['quote_date']??''))?></td><td><?=hhHistoryEscape((string)$gq['_asset_label'])?></td><td><?=hhHistoryEscape((string)($gq['supplier_name_snapshot']??'—'))?></td><td><?=hhHistoryEscape((string)($gq['description']??'—'))?></td><td><span class="badge <?=$gq['status']==='approved'?'bg-success':'bg-danger'?>"><?=hhHistoryEscape(hhHistoryStatus((string)$gq['status']))?></span></td><td><?=hhHistoryEscape((string)($gq['currency']??'USD'))?> <?=number_format((float)($gq['total_amount']??0),2)?></td><td><a class="btn btn-sm btn-outline-primary" href="/plugins/hh/front/general_quotes.php?itemtype=<?=rawurlencode((string)$gq['itemtype'])?>&items_id=<?=(int)$gq['items_id']?>&view=history&detail=<?=(int)$gq['id']?>&return_to=history">Ver detalle</a></td></tr><?php endforeach; ?>
   </tbody></table></div>
   <?php endif; ?>
  <?php endif; ?>
  </div>
 </div>
</div>
<?php if ($embedded): ?><script>
(()=>{const root=document.querySelector('.hh-history');if(!root||window.parent===window)return;let last=0,queued=false;const send=()=>{if(queued)return;queued=true;requestAnimationFrame(()=>{queued=false;const h=Math.ceil(root.getBoundingClientRect().bottom+window.scrollY+8);if(h>0&&Math.abs(h-last)>2){last=h;window.parent.postMessage({type:'hh-gq-resize',height:h},window.location.origin);}});};send();window.addEventListener('load',send);window.addEventListener('resize',send);if('ResizeObserver'in window)new ResizeObserver(send).observe(root);if('MutationObserver'in window)new MutationObserver(send).observe(root,{childList:true,subtree:true,attributes:true,characterData:true});})();
</script><?php endif; ?>
<?php if (!$embedded) Html::footer(); ?>
